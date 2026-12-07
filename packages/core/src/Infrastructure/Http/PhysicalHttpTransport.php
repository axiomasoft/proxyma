<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use Closure;
use CurlHandle;
use CurlMultiHandle;
use LengthException;
use LogicException;
use Packman\Attributes\Api;
use Proxyma\Application\Execution\ResponseDecoder;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\HttpResponseHead;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TlsTrustConfiguration;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\TransportMetrics;
use Proxyma\Egress\Guards\DraftOnlyPayloadGuard;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Tls\GostMtlsProfileRegistry;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

#[Api(since: '1.0')]
final readonly class PhysicalHttpTransport implements PhysicalTransport
{
    // ext-curl не экспортирует часть кодов во всех поддержанных сборках; ABI коды стабильны.
    private const int CurlPeerFailedVerification = 51;

    private const int CurlLoginDenied = 67;

    private const int CurlSslIssuerError = 83;

    private const int CurlSslInvalidCertStatus = 91;

    private const int MAX_CLIENT_PEM_BYTES = 4 * 1024 * 1024;

    private const int BINARY_LOW_SPEED_LIMIT_BYTES_PER_SEC = 16_384;

    private const int BINARY_LOW_SPEED_TIME_SECONDS = 30;

    private CurlConnectionPool $connections;

    /**
     * @param  (Closure(): bool)|null  $cancelled
     * @param  list<string>  $draftOnlyProfiles
     * @param  (Closure(string, array<string, mixed>): void)|null  $onTransportWarning
     */
    public function __construct(
        private ConnectionScope $scope,
        private WireSealer $sealer,
        private int $maxResponseBytes = 67_108_864,
        private ?Closure $cancelled = null,
        private bool $directOnly = false,
        private ?string $tempDir = null,
        private ?LoggerInterface $logger = null,
        private ?Closure $onTransportWarning = null,
        private DraftOnlyPayloadGuard $draftOnlyGuard = new DraftOnlyPayloadGuard,
        private array $draftOnlyProfiles = [],
        private ?GostMtlsProfileRegistry $gostProfiles = null,
    ) {
        if ($maxResponseBytes < 1 || $maxResponseBytes > 256 * 1024 * 1024) {
            throw new LogicException('Physical response limit must be between 1 byte and 256 MiB.');
        }
        if ($tempDir !== null && ($tempDir === '' || preg_match('/[\x00-\x1f\x7f]/', $tempDir) === 1)) {
            throw new LogicException('Physical transport temp directory must be a valid non-empty path.');
        }
        $this->connections = new CurlConnectionPool;
    }

    public function sendOnce(AuthorizedWireRequest $request): AttemptResult
    {
        $this->scope->assertOutsideTransaction();
        $wire = $request->prepared ?? throw new LogicException('Physical transport requires a sealed wire.');
        $this->sealer->verify($wire);
        if ($request->wire !== $wire->request || ! $request->snapshot->fullFingerprint->equals($wire->request->fingerprint())) {
            throw new LogicException('Capability does not match its prepared wire.');
        }
        if ($this->directOnly && $wire->route->kind !== RouteKind::Direct) {
            $request->consume();

            return AttemptResult::failed(TransportFailure::Cancelled);
        }

        $sanitizedBody = null;
        if ($this->isDraftOnly($wire)) {
            $contentType = null;
            foreach ($wire->request->headers->reveal() as $name => $value) {
                if (strtolower($name) === 'content-type') {
                    $contentType = $value;
                    break;
                }
            }
            $decision = $this->draftOnlyGuard->guard(
                method: $wire->request->method,
                uri: $wire->request->url->reveal(),
                body: $wire->request->body?->bytes(),
                draftOnly: true,
                contentType: $contentType,
            );
            if (! $decision['allowed']) {
                $this->scope->assertOutsideTransaction();
                $request->consume();
                $errorCode = $decision['error_code'] ?? DraftOnlyPayloadGuard::ERROR_CODE_SIGNING_FORBIDDEN;
                $payload = json_encode([
                    'error' => $errorCode,
                    'error_code' => $errorCode,
                    'status' => DraftOnlyPayloadGuard::HTTP_STATUS_FORBIDDEN,
                    'matched_pattern' => $decision['matched_pattern'],
                ], JSON_THROW_ON_ERROR);
                $responseBody = $wire->request->responseProfile->kind === 'text'
                    ? new DecodedTextBody($payload)
                    : new RawResponseBody($payload);

                return AttemptResult::delivered(
                    new ResponseDescriptor(
                        statusCode: DraftOnlyPayloadGuard::HTTP_STATUS_FORBIDDEN,
                        headers: [
                            'content-type' => ['application/json'],
                            'x-proxyma-error-code' => [$errorCode],
                        ],
                        body: $responseBody,
                        wireBytes: 0,
                        decodedBytes: strlen($payload),
                    ),
                    new TransportMetrics,
                );
            }
            if (is_string($decision['body'])) {
                $sanitizedBody = $decision['body'];
            }
        }

        $originCaPem = $this->verifyTrust($wire->tls, $wire->destination->url->origin->scheme === 'https');
        $proxyCaPem = $wire->proxyTls !== null
            ? $this->verifyTrust($wire->proxyTls, $wire->route->kind === RouteKind::Proxy && $wire->proxy?->endpoint->protocol === ProxyProtocol::Https)
            : null;
        $options = $this->options($wire, $originCaPem, $proxyCaPem, bodyOverride: $sanitizedBody);
        $curl = curl_init();
        if ($curl === false) {
            throw new LogicException('Unable to initialize physical cURL handle.');
        }
        $state = new CurlTransferState($wire->request->responseProfile, $this->scope, $this->maxResponseBytes, $this->tempDir);
        $options[CURLOPT_WRITEFUNCTION] = static fn (CurlHandle $handle, string $chunk): int => $state->writeChunk($chunk);
        $options[CURLOPT_HEADERFUNCTION] = static fn (CurlHandle $handle, string $line): int => $state->writeHeader($line);
        $options[CURLOPT_XFERINFOFUNCTION] = static fn (CurlHandle $handle, int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded): int => $state->recordProgress($downloaded, $uploaded);
        if (self::supportsPrereqGuard()) {
            $options[CURLOPT_PREREQFUNCTION] = static fn (
                CurlHandle $handle,
                string $primaryIp,
                string $localIp,
                int $primaryPort,
                int $localPort,
            ): int => $state->allowSinglePrereq();
        }
        $allowReuse = $this->allowsConnectionReuse($wire);
        $poolKey = $this->poolKey($wire);
        $scopeKey = $this->poolScopeKey($wire);
        $multi = null;
        $added = false;
        $keepAlive = false;
        try {
            if (! curl_setopt_array($curl, $options)) {
                throw new LogicException('Unable to bind sealed cURL options.');
            }
            $this->bindClientIdentity($curl, $wire->tls, false);
            if ($wire->proxyTls !== null) {
                $this->bindClientIdentity($curl, $wire->proxyTls, true);
            }
            $cancelled = $this->cancelled !== null && ($this->cancelled)();
            $this->scope->assertOutsideTransaction();
            $request->consume();
            if ($cancelled) {
                return AttemptResult::failed(TransportFailure::Cancelled);
            }
            if ($allowReuse) {
                $multi = $this->connections->acquire($poolKey, $scopeKey);
            } else {
                $this->connections->recordScope($poolKey, $scopeKey);
                $multi = curl_multi_init();
            }
            curl_multi_add_handle($multi, $curl);
            $added = true;
            $this->runMultiLoop($multi, $curl, $wire, $state);
            $result = $this->buildResponse($multi, $curl, $wire, $state);
            $keepAlive = $allowReuse && $result->wasDelivered() && $state->status !== 407;

            return $result;
        } finally {
            $state->reader?->close();
            if ($multi !== null) {
                if ($added) {
                    curl_multi_remove_handle($multi, $curl);
                }
                if ($allowReuse) {
                    $this->connections->release($poolKey, $multi, $keepAlive, $scopeKey);
                } else {
                    curl_multi_close($multi);
                }
            }
        }
    }

    private function runMultiLoop(CurlMultiHandle $multi, CurlHandle $curl, SealedWire $wire, CurlTransferState $state): void
    {
        $isHttps = $wire->destination->url->origin->scheme === 'https';
        $readPhaseStarted = false;
        do {
            $code = curl_multi_exec($multi, $running);
            if ($code !== CURLM_OK) {
                $state->failure = TransportFailure::Protocol;
                break;
            }
            if ($running === 0) {
                break;
            }
            if ($this->cancelled !== null && ($this->cancelled)()) {
                $state->failure = TransportFailure::Cancelled;
                break;
            }
            $connected = curl_getinfo($curl, CURLINFO_PRETRANSFER_TIME) > 0
                || ($isHttps
                    ? curl_getinfo($curl, CURLINFO_APPCONNECT_TIME) > 0
                    : curl_getinfo($curl, CURLINFO_CONNECT_TIME) > 0);
            if ($connected && ! $readPhaseStarted) {
                $readPhaseStarted = true;
                $state->lastActivity = hrtime(true);
            }
            if ($readPhaseStarted
                && hrtime(true) - $state->lastActivity > $wire->request->timeouts->readTimeoutMs * 1_000_000) {
                $state->failure = TransportFailure::Timeout;
                break;
            }
            if (curl_multi_select($multi, 0.01) === -1) {
                usleep(1000);
            }
        } while ($running > 0);
    }

    private function buildResponse(CurlMultiHandle $multi, CurlHandle $curl, SealedWire $wire, CurlTransferState $state): AttemptResult
    {
        $info = curl_multi_info_read($multi);
        $error = is_array($info) && is_int($info['result'] ?? null) ? $info['result'] : curl_errno($curl);
        $stats = curl_getinfo($curl);
        $metricValues = array_map(
            static fn (string $key): int => max(0, (int) round(($stats[$key] ?? 0) * 1000)),
            ['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'total_time'],
        );
        $metrics = new TransportMetrics(...$metricValues);
        $head = $state->status >= 100 && $state->status <= 599 ? new HttpResponseHead($state->status, $state->headers) : null;
        $proxyStatus = curl_getinfo($curl, CURLINFO_HTTP_CONNECTCODE);
        $verifyResult = curl_getinfo($curl, CURLINFO_SSL_VERIFYRESULT);
        $failure = $this->classifyFailure($state, $wire, $head, $error, $proxyStatus, $verifyResult);
        $bytes = max($state->wireBytes(), (int) $stats['size_download']);
        if ($failure !== null) {
            if ($failure === TransportFailure::Tls || $failure === TransportFailure::Timeout || $error === CURLE_SSL_CONNECT_ERROR) {
                $detail = curl_error($curl);
                $opensslCode = preg_match('/error:([0-9a-f]{8}):/i', $detail, $match) === 1 ? $match[1] : null;
                $proxyError = defined('CURLINFO_PROXY_ERROR') ? curl_getinfo($curl, CURLINFO_PROXY_ERROR) : 0;
                $this->emitWarning('Outbound handshake or transfer failed', [
                    'physical_attempt_id' => $wire->request->physicalAttemptId->value,
                    'route_id' => $wire->route->id->value,
                    'failure' => $failure->value,
                    'curl_errno' => $error,
                    'proxy_error' => $proxyError,
                    'openssl_error_code' => $opensslCode,
                    'openssl_unexpected_eof' => str_contains($detail, '0A000126') || stripos($detail, 'unexpected eof while reading') !== false,
                    'peer_reset' => stripos($detail, 'connection reset') !== false,
                    'tls_syscall_error' => str_contains($detail, 'SSL_ERROR_SYSCALL'),
                    'low_speed_abort' => stripos($detail, 'too slow') !== false || stripos($detail, 'low speed') !== false,
                    'verify_result' => $verifyResult,
                    'connect_ms' => $metrics->connectMs,
                    'tls_ms' => $metrics->tlsHandshakeMs,
                    'first_byte_ms' => $metrics->firstByteMs,
                    'total_ms' => $metrics->totalMs,
                ]);
            }

            return AttemptResult::failed($failure, $bytes, $state->reader?->decodedBytes() ?? 0, $error, $head, $metrics);
        }

        try {
            $allowEmptyEncoded = $state->reader === null
                && ($wire->request->method === 'HEAD' || in_array($state->status, [204, 304], true));
            $reader = $state->ensureReader($allowEmptyEncoded);
            $body = $reader->finish();
            if ($wire->request->responseProfile->kind === 'text' && $body instanceof RawResponseBody) {
                $body = (new ResponseDecoder)->decode($body->bytes(), $state->headers['content-type'][0] ?? null, $wire->request->responseProfile);
            }

            return AttemptResult::delivered(new ResponseDescriptor($state->status, $state->headers, $body, $bytes, $reader->decodedBytes()), $metrics);
        } catch (LengthException) {
            return AttemptResult::failed(TransportFailure::ByteLimit, $bytes, $state->reader?->decodedBytes() ?? 0, $error, $head, $metrics);
        } catch (Throwable $decodeFailure) {
            $this->emitWarning('Outbound response finish or decode failed', [
                'physical_attempt_id' => $wire->request->physicalAttemptId->value,
                'route_id' => $wire->route->id->value,
                'http_status' => $state->status,
                'exception_class' => $decodeFailure::class,
            ]);

            return AttemptResult::failed(TransportFailure::Protocol, $bytes, $state->reader?->decodedBytes() ?? 0, $error, $head, $metrics);
        }
    }

    private function classifyFailure(
        CurlTransferState $state,
        SealedWire $wire,
        ?HttpResponseHead $head,
        int $error,
        int $proxyStatus,
        int $sslVerifyResult = 0,
    ): ?TransportFailure {
        return $state->failure ?? match (true) {
            $state->limit => TransportFailure::ByteLimit,
            $state->readerError !== null => TransportFailure::Protocol,
            $wire->proxy !== null && ($state->status === 407 || $proxyStatus === 407 || $error === self::CurlLoginDenied) => TransportFailure::ProxyAuth,
            in_array($error, [
                self::CurlPeerFailedVerification,
                CURLE_SSL_CACERT,
                CURLE_SSL_CACERT_BADFILE,
                CURLE_SSL_PINNEDPUBKEYNOTMATCH,
                CURLE_SSL_CERTPROBLEM,
                CURLE_SSL_CIPHER,
                self::CurlSslIssuerError,
                self::CurlSslInvalidCertStatus,
            ], true) || ($error === CURLE_SSL_CONNECT_ERROR && $sslVerifyResult !== 0) => TransportFailure::Tls,
            $error === CURLE_OPERATION_TIMEDOUT => TransportFailure::Timeout,
            $error === CURLE_PARTIAL_FILE || ($error !== 0 && $state->status > 0) => TransportFailure::Truncated,
            $error !== 0 && $wire->proxy !== null && $proxyStatus === 200 => TransportFailure::Connect,
            $error !== 0 && $wire->proxy !== null => TransportFailure::ProxyConnect,
            $error !== 0 => TransportFailure::Connect,
            $head === null => TransportFailure::Protocol,
            default => null,
        };
    }

    /** @param array<string, mixed> $context */
    private function emitWarning(string $message, array $context): void
    {
        try {
            $this->logger?->warning($message, $context);
        } catch (Throwable) {
            // Diagnostic hooks must never alter or suppress a classified transport outcome.
        }
        try {
            if ($this->onTransportWarning !== null) {
                ($this->onTransportWarning)($message, $context);
            }
        } catch (Throwable) {
            // Diagnostic hooks must never alter or suppress a classified transport outcome.
        }
    }

    private function allowsConnectionReuse(SealedWire $wire, ?bool $prereqSupported = null): bool
    {
        if (! $wire->request->idempotency->allowsAutomaticRetry()) {
            return false;
        }
        if ($wire->request->body !== null && ! $wire->request->body->isReplayable()) {
            return false;
        }

        return $prereqSupported ?? self::supportsPrereqGuard();
    }

    private static function supportsPrereqGuard(): bool
    {
        return defined('CURLOPT_PREREQFUNCTION')
            && defined('CURL_PREREQFUNC_OK')
            && defined('CURL_PREREQFUNC_ABORT');
    }

    private function poolKey(SealedWire $wire): string
    {
        $parts = [
            $wire->connectionReuseKey(),
            $wire->request->headers->digest->hex,
        ];
        if ($wire->credential !== null) {
            $parts[] = hash('sha256', ($wire->credential->username ?? '')."\0".$wire->credential->revealSecret());
        }

        return hash('sha256', implode("\0", $parts));
    }

    private function poolScopeKey(SealedWire $wire): string
    {
        return hash('sha256', json_encode([
            $wire->route->tenantKey->value,
            $wire->route->id->value,
            $wire->destination->url->origin->value(),
        ], JSON_THROW_ON_ERROR));
    }

    private function verifyTrust(TlsTrustConfiguration $trust, bool $usesTls): ?string
    {
        if ($trust->pinnedCertificateSha256 !== null) {
            throw new LogicException('Certificate pins require a handshake verifier; unsupported pins fail closed.');
        }
        if (! $usesTls && ($trust->pinnedPublicKeySha256 !== null || $trust->clientCertPath !== null)) {
            throw new LogicException('Public key pinning and client certificates require a TLS connection.');
        }
        if ($trust->caBundlePath === null) {
            return null;
        }
        if ($trust->caBundleSha256 === null) {
            throw new LogicException('Sealed TLS CA bundle changed or is unavailable.');
        }
        $entry = CaBundleHashCache::shared()->verifiedBytes($trust->caBundlePath);
        if ($entry === null || ! hash_equals($trust->caBundleSha256->hex, $entry['sha256'])) {
            throw new LogicException('Sealed TLS CA bundle changed or is unavailable.');
        }

        return $entry['bytes'];
    }

    /** @return array{int, string} */
    private function resolveCaBundleOption(
        TlsTrustConfiguration $trust,
        ?string $verifiedPem,
        bool $forProxy,
        ?string $blobOptionName = null,
    ): array {
        $optionName = $blobOptionName ?? ($forProxy ? 'CURLOPT_PROXY_CAINFO_BLOB' : 'CURLOPT_CAINFO_BLOB');
        if (! defined($optionName) || ! is_int($option = constant($optionName))) {
            throw new LogicException('This cURL installation cannot bind in-memory TLS CA bundles.');
        }
        $pem = $verifiedPem ?? $this->verifyTrust($trust, true);
        if ($pem === null) {
            throw new LogicException('Sealed TLS CA bundle changed or is unavailable.');
        }

        return [$option, $pem];
    }

    private function bindClientIdentity(CurlHandle $curl, TlsTrustConfiguration $trust, bool $forProxy): void
    {
        if ($trust->clientCertPath === null && $trust->clientKeyPath === null) {
            return;
        }

        $this->bindClientFile($curl, $forProxy ? 'CURLOPT_PROXY_SSLCERT_BLOB' : 'CURLOPT_SSLCERT_BLOB',
            $trust->clientCertPath, $trust->clientCertSha256, 'certificate');
        $this->bindClientFile($curl, $forProxy ? 'CURLOPT_PROXY_SSLKEY_BLOB' : 'CURLOPT_SSLKEY_BLOB',
            $trust->clientKeyPath, $trust->clientKeySha256, 'private key');
    }

    private function bindClientFile(CurlHandle $curl, string $optionName, ?string $path, ?ContentHash $digest, string $label): void
    {
        if (! defined($optionName) || ! is_int($option = constant($optionName))) {
            throw new LogicException('This cURL installation cannot bind in-memory client TLS credentials.');
        }

        if ($digest !== null && $path !== null && is_file($path)) {
            $bytes = @file_get_contents($path, length: self::MAX_CLIENT_PEM_BYTES + 1);
            if ($bytes !== false && $bytes !== '' && strlen($bytes) <= self::MAX_CLIENT_PEM_BYTES
                && hash_equals($digest->hex, hash('sha256', $bytes))) {
                $this->setClientBlob($curl, $option, $bytes);

                return;
            }
        }

        throw new LogicException("Sealed client mTLS {$label} changed or is unavailable.");
    }

    private function setClientBlob(CurlHandle $curl, int $option, #[SensitiveParameter] string $bytes): void
    {
        try {
            $bound = @curl_setopt($curl, $option, $bytes);
        } catch (Throwable) {
            $bound = false;
        }
        if (! $bound) {
            throw new LogicException('Unable to bind in-memory client TLS credentials.');
        }
    }

    private static function pinnedPublicKeyOption(string $sha256Hex): string
    {
        $binary = hex2bin($sha256Hex);

        if ($binary === false || strlen($binary) !== 32) {
            throw new LogicException('Pinned SPKI digest must be a valid 32-byte SHA-256 hash.');
        }

        return 'sha256//'.base64_encode($binary);
    }

    private static function host(string $host): string
    {
        return str_contains($host, ':') ? '['.$host.']' : $host;
    }

    private function isDraftOnly(SealedWire $wire): bool
    {
        if ($wire->request->draftOnly) {
            return true;
        }

        $tenantId = $wire->route->tenantKey->value;
        if ($this->draftOnlyGuard->isDraftOnlyProfile(
            profileKey: $wire->request->profileKey,
            routeKey: $wire->route->routeKey,
            egressKey: $wire->route->egress->key,
            host: $wire->destination->originalHost,
            tenantId: $tenantId,
            explicitDraftOnly: $wire->request->draftOnly,
        )) {
            return true;
        }

        $candidates = array_values(array_filter([
            $wire->request->profileKey,
            $wire->route->routeKey,
            $wire->route->egress->key,
            $wire->destination->originalHost,
            $wire->request->trafficClass,
            $wire->destination->destinationPolicyKey,
        ], static fn (?string $v): bool => $v !== null && trim($v) !== ''));

        if ($this->draftOnlyGuard->draftOnlyProfiles() !== []) {
            foreach ([$wire->request->trafficClass, $wire->destination->destinationPolicyKey] as $extra) {
                if ($extra !== null && $this->draftOnlyGuard->isDraftOnlyProfile(profileKey: $extra, tenantId: $tenantId)) {
                    return true;
                }
            }
        }

        if ($this->draftOnlyProfiles !== []) {
            $normalizedProfiles = array_map(static fn (string $profile): string => strtolower(trim($profile)), $this->draftOnlyProfiles);
            foreach ($candidates as $candidate) {
                $needle = strtolower(trim($candidate));
                foreach ($normalizedProfiles as $pattern) {
                    if ($needle === $pattern) {
                        return true;
                    }
                    if (str_ends_with($pattern, '*') && str_starts_with($needle, substr($pattern, 0, -1))) {
                        return true;
                    }
                }
            }
        }

        if ($this->gostProfiles !== null) {
            foreach ($candidates as $candidate) {
                if ($this->gostProfiles->isDraftOnly($tenantId, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, mixed> */
    private function options(
        SealedWire $wire,
        ?string $originCaPem = null,
        ?string $proxyCaPem = null,
        ?bool $prereqSupported = null,
        ?string $bodyOverride = null,
    ): array {
        $origin = $wire->destination;
        $host = self::host($origin->originalHost);
        $ip = self::host($origin->address);
        $port = $origin->port;
        $originalBody = $wire->request->body?->bytes();
        $bodyBytes = $bodyOverride ?? $originalBody;
        $bodyModified = $bodyBytes !== $originalBody;
        $headers = ['Host: '.$host.(in_array([$origin->url->origin->scheme, $port], [['http', 80], ['https', 443]], true) ? '' : ':'.$port), 'Expect:', 'Accept:', 'Content-Type:'];
        foreach ($wire->request->headers->reveal() as $name => $value) {
            if ($bodyModified && strtolower($name) === 'content-length') {
                continue;
            }
            $headers[] = $name.($value === '' ? ';' : ': '.$value);
        }
        if ($bodyModified && $bodyBytes !== null) {
            $headers[] = 'Content-Length: '.strlen($bodyBytes);
        }
        $allowReuse = $this->allowsConnectionReuse($wire, $prereqSupported);
        $resolve = ["{$host}:{$port}:{$ip}"];
        $options = [
            CURLOPT_URL => $wire->request->url->reveal(),
            CURLOPT_CUSTOMREQUEST => $wire->request->method,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_FAILONERROR => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '',
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            // Non-idempotent (AmbiguousWrite) or non-replayable requests stay fresh because
            // libcurl silently retries requests that receive 0-byte EOF on a reused socket.
            CURLOPT_FRESH_CONNECT => ! $allowReuse,
            CURLOPT_FORBID_REUSE => ! $allowReuse,
            CURLOPT_DNS_CACHE_TIMEOUT => 0,
            CURLOPT_CONNECTTIMEOUT_MS => $wire->request->timeouts->connectTimeoutMs,
            CURLOPT_TIMEOUT_MS => $wire->request->timeouts->totalTimeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            CURLOPT_HTTP_CONTENT_DECODING => false,
        ];
        if ($wire->request->responseProfile->kind === 'binary') {
            $options[CURLOPT_LOW_SPEED_LIMIT] = self::BINARY_LOW_SPEED_LIMIT_BYTES_PER_SEC;
            $options[CURLOPT_LOW_SPEED_TIME] = self::BINARY_LOW_SPEED_TIME_SECONDS;
        }
        if ($wire->request->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($bodyBytes !== null) {
            $options[CURLOPT_POSTFIELDS] = $bodyBytes;
        }
        if ($wire->tls->caBundlePath !== null) {
            [$caOption, $caValue] = $this->resolveCaBundleOption($wire->tls, $originCaPem, false);
            $options[$caOption] = $caValue;
        }
        if ($wire->tls->pinnedPublicKeySha256 !== null) {
            $options[CURLOPT_PINNEDPUBLICKEY] = self::pinnedPublicKeyOption($wire->tls->pinnedPublicKeySha256->hex);
        }
        if ($wire->route->kind === RouteKind::Direct) {
            $options[CURLOPT_CONNECT_TO] = ["{$host}:{$port}:{$ip}:{$port}"];
        } elseif ($wire->route->kind === RouteKind::Proxy) {
            $proxy = $wire->proxy ?? throw new LogicException('Proxy dispatch requires a sealed locally resolved endpoint.');
            $endpoint = $proxy->endpoint;
            TransportDoctor::assertProtocol($endpoint->protocol);
            $proxyHost = self::host($endpoint->host);
            $proxyIp = self::host($proxy->address);
            $options[CURLOPT_PROXYTYPE] = match ($endpoint->protocol) {
                ProxyProtocol::Http => CURLPROXY_HTTP,
                ProxyProtocol::Https => CURLPROXY_HTTPS,
                ProxyProtocol::Socks5 => CURLPROXY_SOCKS5,
                ProxyProtocol::Socks5h => throw new LogicException('Remote DNS is forbidden.'),
            };
            if ($endpoint->protocol === ProxyProtocol::Https) {
                if (strcasecmp($proxyHost, $host) === 0 && $endpoint->port === $port && strcasecmp($proxyIp, $ip) !== 0) {
                    throw new LogicException('Conflicting sealed origin and HTTPS proxy host:port mappings.');
                }
                $options[CURLOPT_PROXY] = $endpoint->protocol->value.'://'.$proxyHost.':'.$endpoint->port;
                if (strcasecmp($proxyHost, $host) !== 0 || $endpoint->port !== $port) {
                    $resolve[] = $proxyHost.':'.$endpoint->port.':'.$proxyIp;
                }
            } else {
                // Bind SOCKS5 and plain HTTP proxies directly to their sealed numeric IP so they
                // never collide with the origin hostname:port inside CURLOPT_RESOLVE.
                $options[CURLOPT_PROXY] = $endpoint->protocol->value.'://'.$proxyIp.':'.$endpoint->port;
            }
            $options[CURLOPT_HTTPPROXYTUNNEL] = $origin->url->origin->scheme === 'https';
            if ($origin->url->origin->scheme === 'https' && $endpoint->protocol !== ProxyProtocol::Socks5) {
                // libcurl requires CURLOPT_CONNECT_TO to pin HTTP CONNECT targets to the locally resolved IP
                // while preserving origin TLS SNI and hostname verification. Non-tunnel proxy forwarding and
                // SOCKS5 omit CURLOPT_CONNECT_TO.
                $options[CURLOPT_CONNECT_TO] = ["{$host}:{$port}:{$ip}:{$port}"];
            }
            $options[CURLOPT_PROXY_SSL_VERIFYPEER] = true;
            $options[CURLOPT_PROXY_SSL_VERIFYHOST] = 2;
            if ($wire->proxyTls !== null) {
                if ($wire->proxyTls->caBundlePath !== null) {
                    [$proxyCaOption, $proxyCaValue] = $this->resolveCaBundleOption($wire->proxyTls, $proxyCaPem, true);
                    $options[$proxyCaOption] = $proxyCaValue;
                }
                if ($wire->proxyTls->pinnedPublicKeySha256 !== null) {
                    $options[CURLOPT_PROXY_PINNEDPUBLICKEY] = self::pinnedPublicKeyOption($wire->proxyTls->pinnedPublicKeySha256->hex);
                }
            }
            if ($wire->credential !== null) {
                $options[CURLOPT_PROXYAUTH] = CURLAUTH_BASIC;
                $options[CURLOPT_PROXYUSERNAME] = $wire->credential->username ?? '';
                $options[CURLOPT_PROXYPASSWORD] = $wire->credential->revealSecret();
            }
            if ($origin->url->origin->scheme === 'http' && $endpoint->protocol !== ProxyProtocol::Socks5) {
                // Forwarding с исходным hostname позволил бы proxy повторить DNS мимо policy.
                $parts = parse_url($wire->request->url->reveal());
                $options[CURLOPT_URL] = 'http://'.$ip.':'.$port.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
            }
        }
        $options[CURLOPT_RESOLVE] = $resolve;

        return $options;
    }
}
