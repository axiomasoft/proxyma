<?php

declare(strict_types=1);

namespace Proxyma\Egress\Guards;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Tls\GostMtlsProfileRegistry;
use RuntimeException;
use Throwable;

/**
 * Hard outbound egress guard for banking OpenAPI profiles operating in `draft_only = true` mode.
 *
 * Enforces two non-bypassable invariants before bytes leave the socket:
 * 1. Blocks outbound requests targeting auto-signing or direct payment execution URI patterns
 *    (`/sign`, `/confirm`, `/execute`, `/execute-payment`, `/submit-signed`) with HTTP 403
 *    and error code `PXM_SIGNING_FORBIDDEN`.
 * 2. Recursively strips cryptographic signature and OTP container fields (`digestSignatures`,
 *    `cmsSignature`, `detachedSignature`, `otpCode` and snake_case equivalents) from outbound
 *    JSON draft request bodies (`for-sign`, `payment-drafts`, etc.) without mutating clean
 *    payloads, empty JSON objects (`{}`), or arbitrary-precision JSON numbers.
 */
#[Api(since: '1.0')]
final readonly class DraftOnlyPayloadGuard
{
    public const int HTTP_STATUS_FORBIDDEN = 403;

    public const string ERROR_CODE_SIGNING_FORBIDDEN = 'PXM_SIGNING_FORBIDDEN';

    public const string ERROR_CODE_INVALID_JSON = 'PXM_INVALID_JSON_PAYLOAD';

    /** @var list<string> */
    private array $draftOnlyProfiles;

    /**
     * @param  list<string>  $draftOnlyProfiles  Profile/route/egress/host keys or wildcard patterns enforced in `draft_only` mode.
     */
    public function __construct(
        array $draftOnlyProfiles = [],
        private ?GostMtlsProfileRegistry $gostProfiles = null,
    ) {
        $normalized = [];
        foreach ($draftOnlyProfiles as $entry) {
            $trimmed = strtolower(trim($entry));
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }
        $this->draftOnlyProfiles = array_values(array_unique($normalized));
    }

    /**
     * Construct a guard from an `egress` configuration array (`['draft_only_profiles' => [...]]`).
     *
     * @param  array<string, mixed>  $egressConfig
     */
    public static function fromConfig(array $egressConfig, ?GostMtlsProfileRegistry $gostProfiles = null): self
    {
        $raw = $egressConfig['draft_only_profiles'] ?? [];
        $profiles = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $profiles[] = $entry;
                }
            }
        }

        return new self($profiles, $gostProfiles);
    }

    /**
     * @return list<string>
     */
    public function draftOnlyProfiles(): array
    {
        return $this->draftOnlyProfiles;
    }

    /**
     * Determine whether an outbound call belongs to a `draft_only` banking profile by checking
     * the explicit flag, `profileKey`, `routeKey`, `egressKey`, `host`, and any registered GOST
     * mTLS profile for the tenant.
     */
    public function isDraftOnlyProfile(
        ?string $profileKey = null,
        ?string $routeKey = null,
        ?string $egressKey = null,
        ?string $host = null,
        ?string $tenantId = null,
        ?bool $explicitDraftOnly = null,
    ): bool {
        if ($explicitDraftOnly === true) {
            return true;
        }

        $candidates = array_values(array_filter(
            [$profileKey, $routeKey, $egressKey, $host],
            static fn (?string $v): bool => $v !== null && trim($v) !== '',
        ));

        foreach ($candidates as $candidate) {
            $needle = strtolower(trim($candidate));
            foreach ($this->draftOnlyProfiles as $pattern) {
                if ($needle === $pattern) {
                    return true;
                }
                if (str_ends_with($pattern, '*') && str_starts_with($needle, substr($pattern, 0, -1))) {
                    return true;
                }
            }
        }

        if ($this->gostProfiles !== null && $tenantId !== null && trim($tenantId) !== '') {
            foreach ([$profileKey, $routeKey, $egressKey] as $gatewayCandidate) {
                if ($gatewayCandidate !== null && trim($gatewayCandidate) !== ''
                    && $this->gostProfiles->isDraftOnly($tenantId, $gatewayCandidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Evaluate an outbound request bound to a catalog `RouteProfile`, matching `profileKey`
     * (in addition to route/egress/host keys and GOST mTLS registry) against `draft_only_profiles`.
     *
     * @param  string|array<array-key, mixed>|null  $body
     * @return array{
     *     allowed: bool,
     *     status: int,
     *     error_code: ?string,
     *     matched_pattern: ?string,
     *     body: string|array<array-key, mixed>|null,
     *     stripped_fields: list<string>
     * }
     */
    public function guardRouteProfile(
        RouteProfile $profile,
        string $method,
        string $uri,
        string|array|null $body = null,
        ?string $routeKey = null,
        ?string $egressKey = null,
        ?string $host = null,
        ?string $contentType = null,
        ?bool $explicitDraftOnly = null,
    ): array {
        $parsedHost = $host ?? (is_string($h = parse_url($uri, PHP_URL_HOST)) ? $h : null);
        $draftOnly = $this->isDraftOnlyProfile(
            profileKey: $profile->profileKey,
            routeKey: $routeKey,
            egressKey: $egressKey,
            host: $parsedHost,
            tenantId: $profile->tenantKey->value,
            explicitDraftOnly: $explicitDraftOnly,
        );

        return $this->guard($method, $uri, $body, $draftOnly, $contentType);
    }

    /**
     * Evaluate an outbound request for a named profile/route/egress/host tuple.
     *
     * @param  string|array<array-key, mixed>|null  $body
     * @return array{
     *     allowed: bool,
     *     status: int,
     *     error_code: ?string,
     *     matched_pattern: ?string,
     *     body: string|array<array-key, mixed>|null,
     *     stripped_fields: list<string>
     * }
     */
    public function guardForProfile(
        string $method,
        string $uri,
        string|array|null $body = null,
        ?string $profileKey = null,
        ?string $routeKey = null,
        ?string $egressKey = null,
        ?string $host = null,
        ?string $tenantId = null,
        ?bool $explicitDraftOnly = null,
        ?string $contentType = null,
    ): array {
        $parsedHost = $host ?? (is_string($h = parse_url($uri, PHP_URL_HOST)) ? $h : null);
        $draftOnly = $this->isDraftOnlyProfile(
            profileKey: $profileKey,
            routeKey: $routeKey,
            egressKey: $egressKey,
            host: $parsedHost,
            tenantId: $tenantId,
            explicitDraftOnly: $explicitDraftOnly,
        );

        return $this->guard($method, $uri, $body, $draftOnly, $contentType);
    }

    /** @var list<string> */
    public const array BLOCKED_URI_PATTERNS = [
        '/sign',
        '/confirm',
        '/execute',
        '/execute-payment',
        '/submit-signed',
    ];

    /** @var list<string> */
    public const array STRIPPED_CRYPTO_FIELDS = [
        'digestSignatures',
        'cmsSignature',
        'detachedSignature',
        'otpCode',
        'digest_signatures',
        'cms_signature',
        'detached_signature',
        'otp_code',
    ];

    /**
     * Evaluate URI blocking and strip forbidden signature/OTP fields from outbound draft payloads.
     *
     * @param  string|array<array-key, mixed>|null  $body
     * @return array{
     *     allowed: bool,
     *     status: int,
     *     error_code: ?string,
     *     matched_pattern: ?string,
     *     body: string|array<array-key, mixed>|null,
     *     stripped_fields: list<string>
     * }
     */
    public function guard(
        string $method,
        string $uri,
        string|array|null $body = null,
        bool $draftOnly = true,
        ?string $contentType = null,
    ): array {
        if (trim($method) === '') {
            throw new InvalidArgumentException('HTTP method must be non-empty.');
        }

        if (! $draftOnly) {
            return [
                'allowed' => true,
                'status' => 200,
                'error_code' => null,
                'matched_pattern' => null,
                'body' => $body,
                'stripped_fields' => [],
            ];
        }

        $matchedPattern = $this->matchBlockedPattern($uri);
        if ($matchedPattern !== null) {
            return [
                'allowed' => false,
                'status' => self::HTTP_STATUS_FORBIDDEN,
                'error_code' => self::ERROR_CODE_SIGNING_FORBIDDEN,
                'matched_pattern' => $matchedPattern,
                'body' => null,
                'stripped_fields' => [],
            ];
        }

        $stripped = [];
        $sanitizedBody = $body;

        if (is_array($body)) {
            $sanitizedBody = $this->stripRecursive($body, '', $stripped);
        } elseif (is_string($body) && trim($body) !== '') {
            $mustTreatAsJson = $contentType === null
                || self::isJsonContentType($contentType)
                || self::looksLikeJson($body);

            if ($mustTreatAsJson) {
                // Fail CLOSED whenever JSON validation fails (including malformed JSON or
                // valid JSON nested deeper than PHP's json_validate depth limit) so an
                // uninspected draft payload with signature/OTP fields can NEVER leave the socket.
                if (! json_validate($body)) {
                    return [
                        'allowed' => false,
                        'status' => self::HTTP_STATUS_FORBIDDEN,
                        'error_code' => self::ERROR_CODE_INVALID_JSON,
                        'matched_pattern' => 'invalid_or_unverifiable_json',
                        'body' => null,
                        'stripped_fields' => [],
                    ];
                }

                try {
                    $sanitizedBody = $this->stripJsonString($body, $stripped);
                } catch (Throwable) {
                    return [
                        'allowed' => false,
                        'status' => self::HTTP_STATUS_FORBIDDEN,
                        'error_code' => self::ERROR_CODE_INVALID_JSON,
                        'matched_pattern' => 'invalid_or_unverifiable_json',
                        'body' => null,
                        'stripped_fields' => [],
                    ];
                }
            } elseif ($this->containsForbiddenNonJsonField($body)) {
                return [
                    'allowed' => false,
                    'status' => self::HTTP_STATUS_FORBIDDEN,
                    'error_code' => self::ERROR_CODE_SIGNING_FORBIDDEN,
                    'matched_pattern' => 'forbidden_crypto_field',
                    'body' => null,
                    'stripped_fields' => [],
                ];
            }
        }

        return [
            'allowed' => true,
            'status' => 200,
            'error_code' => null,
            'matched_pattern' => null,
            'body' => $sanitizedBody,
            'stripped_fields' => $stripped,
        ];
    }

    /**
     * Assert that the outbound request is permitted under `draft_only` policy and return
     * the sanitized body + stripped field paths, throwing HTTP 403 on violation.
     *
     * @param  string|array<array-key, mixed>|null  $body
     * @return array{
     *     body: string|array<array-key, mixed>|null,
     *     stripped_fields: list<string>
     * }
     */
    public function assertAllowedAndSanitize(
        string $method,
        string $uri,
        string|array|null $body = null,
        bool $draftOnly = true,
        ?string $contentType = null,
    ): array {
        $result = $this->guard($method, $uri, $body, $draftOnly, $contentType);
        if (! $result['allowed']) {
            throw new RuntimeException(
                sprintf(
                    '%s: outbound request [%s %s] blocked by draft-only guard [%s].',
                    $result['error_code'] ?? self::ERROR_CODE_SIGNING_FORBIDDEN,
                    strtoupper(trim($method)),
                    $uri,
                    $result['matched_pattern'] ?? 'unknown',
                ),
                $result['status'],
            );
        }

        return [
            'body' => $result['body'],
            'stripped_fields' => $result['stripped_fields'],
        ];
    }

    /**
     * Normalize path (decoding percent-encoding and collapsing duplicate/dot segments)
     * and check whether it matches any forbidden signing/execution route pattern.
     */
    public function matchBlockedPattern(string $uri): ?string
    {
        $parsedPath = parse_url($uri, PHP_URL_PATH);
        $rawPath = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : $uri;
        $decoded = strtolower(rawurldecode($rawPath));
        $normalized = $this->normalizePath($decoded);

        foreach (self::BLOCKED_URI_PATTERNS as $pattern) {
            $segment = ltrim($pattern, '/');
            if (preg_match('#/(?:'.preg_quote($segment, '#').')(?:/|\z)#', $normalized) === 1) {
                return $pattern;
            }
        }

        return null;
    }

    /**
     * Span-preserving RFC 8259 JSON rewriter.
     *
     * When no forbidden keys are encountered anywhere in the document, returns `$json`
     * byte-for-byte untouched. When forbidden keys are stripped, preserves empty JSON objects
     * (`{}`), empty arrays (`[]`), exact number lexemes (including >53-bit / >64-bit integers),
     * and untouched sub-structures verbatim.
     *
     * @param  list<string>  $stripped
     */
    private function stripJsonString(string $json, array &$stripped): string
    {
        $length = strlen($json);
        $pos = 0;
        $this->skipWhitespace($json, $pos, $length);
        [$rebuilt, $changed] = $this->rewriteJsonValue($json, $pos, $length, '', $stripped);

        if (! $changed) {
            return $json;
        }

        return $rebuilt;
    }

    /**
     * @param  list<string>  $stripped
     * @return array{0: string, 1: bool}
     */
    private function rewriteJsonValue(string $json, int &$pos, int $length, string $prefix, array &$stripped): array
    {
        $this->skipWhitespace($json, $pos, $length);
        $char = $json[$pos];

        if ($char === '{') {
            return $this->rewriteJsonObject($json, $pos, $length, $prefix, $stripped);
        }

        if ($char === '[') {
            return $this->rewriteJsonArray($json, $pos, $length, $prefix, $stripped);
        }

        $start = $pos;
        if ($char === '"') {
            $this->scanJsonString($json, $pos, $length);
        } else {
            $this->scanJsonPrimitive($json, $pos, $length);
        }

        return [substr($json, $start, $pos - $start), false];
    }

    /**
     * @param  list<string>  $stripped
     * @return array{0: string, 1: bool}
     */
    private function rewriteJsonObject(string $json, int &$pos, int $length, string $prefix, array &$stripped): array
    {
        $start = $pos;
        $pos++; // skip '{'
        $this->skipWhitespace($json, $pos, $length);

        if ($pos < $length && $json[$pos] === '}') {
            $pos++;

            return [substr($json, $start, $pos - $start), false];
        }

        $members = [];
        $changed = false;

        while ($pos < $length) {
            $this->skipWhitespace($json, $pos, $length);
            $keyStart = $pos;
            $this->scanJsonString($json, $pos, $length);
            $rawKey = substr($json, $keyStart, $pos - $keyStart);

            /** @var string $decodedKey */
            $decodedKey = json_decode($rawKey, false, 2, JSON_THROW_ON_ERROR);
            $memberPath = $prefix === '' ? $decodedKey : $prefix.'.'.$decodedKey;

            $this->skipWhitespace($json, $pos, $length);
            $pos++; // skip ':'

            if ($this->isForbiddenField($decodedKey)) {
                $this->skipWhitespace($json, $pos, $length);
                $ignored = [];
                $this->rewriteJsonValue($json, $pos, $length, $memberPath, $ignored);
                $stripped[] = $memberPath;
                $changed = true;
            } else {
                [$valueRaw, $valueChanged] = $this->rewriteJsonValue($json, $pos, $length, $memberPath, $stripped);
                if ($valueChanged) {
                    $changed = true;
                }
                $members[] = $rawKey.':'.$valueRaw;
            }

            $this->skipWhitespace($json, $pos, $length);
            if ($pos < $length && $json[$pos] === ',') {
                $pos++;

                continue;
            }

            if ($pos < $length && $json[$pos] === '}') {
                $pos++;
            }
            break;
        }

        if (! $changed) {
            return [substr($json, $start, $pos - $start), false];
        }

        return ['{'.implode(',', $members).'}', true];
    }

    /**
     * @param  list<string>  $stripped
     * @return array{0: string, 1: bool}
     */
    private function rewriteJsonArray(string $json, int &$pos, int $length, string $prefix, array &$stripped): array
    {
        $start = $pos;
        $pos++; // skip '['
        $this->skipWhitespace($json, $pos, $length);

        if ($pos < $length && $json[$pos] === ']') {
            $pos++;

            return [substr($json, $start, $pos - $start), false];
        }

        $elements = [];
        $changed = false;
        $index = 0;

        while ($pos < $length) {
            $elementPath = $prefix === '' ? (string) $index : $prefix.'.'.$index;
            [$elementRaw, $elementChanged] = $this->rewriteJsonValue($json, $pos, $length, $elementPath, $stripped);
            if ($elementChanged) {
                $changed = true;
            }
            $elements[] = $elementRaw;
            $index++;

            $this->skipWhitespace($json, $pos, $length);
            if ($pos < $length && $json[$pos] === ',') {
                $pos++;

                continue;
            }

            if ($pos < $length && $json[$pos] === ']') {
                $pos++;
            }
            break;
        }

        if (! $changed) {
            return [substr($json, $start, $pos - $start), false];
        }

        return ['['.implode(',', $elements).']', true];
    }

    private function skipWhitespace(string $json, int &$pos, int $length): void
    {
        while ($pos < $length) {
            $ch = $json[$pos];
            if ($ch !== ' ' && $ch !== "\t" && $ch !== "\n" && $ch !== "\r") {
                break;
            }
            $pos++;
        }
    }

    private function scanJsonString(string $json, int &$pos, int $length): void
    {
        $pos++; // skip opening '"'
        while ($pos < $length) {
            $ch = $json[$pos];
            if ($ch === '\\') {
                $pos += 2;

                continue;
            }
            if ($ch === '"') {
                $pos++;

                return;
            }
            $pos++;
        }
    }

    private function scanJsonPrimitive(string $json, int &$pos, int $length): void
    {
        while ($pos < $length) {
            $ch = $json[$pos];
            if ($ch === ',' || $ch === '}' || $ch === ']' || $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                break;
            }
            $pos++;
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $stripped
     * @return array<array-key, mixed>
     */
    private function stripRecursive(array $data, string $prefix, array &$stripped): array
    {
        $isList = array_is_list($data);
        $clean = [];

        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_string($key) && $this->isForbiddenField($key)) {
                $stripped[] = $path;

                continue;
            }

            $sanitizedValue = is_array($value)
                ? $this->stripRecursive($value, $path, $stripped)
                : $value;

            if ($isList) {
                $clean[] = $sanitizedValue;
            } else {
                $clean[$key] = $sanitizedValue;
            }
        }

        return $clean;
    }

    private function isForbiddenField(string $fieldName): bool
    {
        $lower = strtolower($fieldName);
        foreach (self::STRIPPED_CRYPTO_FIELDS as $forbidden) {
            if ($lower === strtolower($forbidden)) {
                return true;
            }
        }

        return false;
    }

    private static function isJsonContentType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/json'
            || $mediaType === 'text/json'
            || str_ends_with($mediaType, '+json');
    }

    private static function looksLikeJson(string $body): bool
    {
        $trimmed = ltrim($body);
        if ($trimmed === '') {
            return false;
        }

        return $trimmed[0] === '{' || $trimmed[0] === '[';
    }

    private function containsForbiddenNonJsonField(string $body): bool
    {
        $lower = strtolower($body);
        foreach (self::STRIPPED_CRYPTO_FIELDS as $field) {
            if (str_contains($lower, strtolower($field))) {
                return true;
            }
        }

        return false;
    }

    private function normalizePath(string $path): string
    {
        $segments = explode('/', $path);
        $resolved = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($resolved);

                continue;
            }
            $resolved[] = $seg;
        }

        return '/'.implode('/', $resolved);
    }
}
