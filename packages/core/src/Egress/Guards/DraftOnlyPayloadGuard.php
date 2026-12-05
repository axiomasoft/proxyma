<?php

declare(strict_types=1);

namespace Proxyma\Egress\Guards;

use InvalidArgumentException;
use Packman\Attributes\Api;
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
 *    JSON draft request bodies (`for-sign`, `payment-drafts`, etc.) without mutating clean
 *    payloads, empty JSON objects (`{}`), or arbitrary-precision JSON numbers.
 */
#[Api(since: '1.0')]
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
        } elseif (is_string($body) && trim($body) !== '' && json_validate($body)) {
            $sanitizedBody = $this->stripJsonString($body, $stripped);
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
