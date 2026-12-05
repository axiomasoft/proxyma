<?php

declare(strict_types=1);

namespace Proxyma\Egress\Guards;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Hard outbound egress guard for banking OpenAPI profiles operating in `draft_only = true` mode.
 *
 * Enforces two non-bypassable invariants before bytes leave the socket:
 * 1. Blocks outbound requests targeting auto-signing or direct payment execution URI patterns
 *    (`/sign`, `/confirm`, `/execute`, `/execute-payment`, `/submit-signed`) with HTTP 403
 *    and error code `PXM_SIGNING_FORBIDDEN`.
 * 2. Recursively strips cryptographic signature and OTP container fields (`digestSignatures`,
 *    `cmsSignature`, `detachedSignature`, `otpCode` and snake_case equivalents) from outbound
 *    JSON draft request bodies (`for-sign`, `payment-drafts`, etc.).
 */
#[Internal]
final readonly class DraftOnlyPayloadGuard
{
    public const int HTTP_STATUS_FORBIDDEN = 403;

    public const string ERROR_CODE_SIGNING_FORBIDDEN = 'PXM_SIGNING_FORBIDDEN';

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
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $cleanDecoded = $this->stripRecursive($decoded, '', $stripped);
                $sanitizedBody = json_encode($cleanDecoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
     * the sanitized body + stripped field paths, throwing HTTP 403 `PXM_SIGNING_FORBIDDEN` on violation.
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
    ): array {
        $result = $this->guard($method, $uri, $body, $draftOnly);
        if (! $result['allowed']) {
            throw new RuntimeException(
                sprintf(
                    '%s: outbound request [%s %s] matches forbidden signing/execution endpoint pattern [%s].',
                    self::ERROR_CODE_SIGNING_FORBIDDEN,
                    strtoupper(trim($method)),
                    $uri,
                    $result['matched_pattern'] ?? 'unknown',
                ),
                self::HTTP_STATUS_FORBIDDEN,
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
