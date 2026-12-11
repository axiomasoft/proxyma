<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use Closure;
use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Api;
use Proxyma\Infrastructure\Database\ConnectionScope;
use RuntimeException;

#[Api(since: '1.0')]
final readonly class DnsResolver
{
    private const float CACHE_TTL_SECONDS = 30.0;

    private const int CACHE_MAX_ENTRIES = 128;

    private const int MAX_ADDRESSES = 16;

    private const int MAX_OUTPUT_BYTES = 1024;

    /** @param (Closure(string, int): list<string>)|null $fixture */
    public function __construct(private ConnectionScope $scope, private ?Closure $fixture = null) {}

    /** @return list<string> */
    public function resolve(string $host, int $timeoutMs): array
    {
        if ($timeoutMs < 1) {
            throw new InvalidArgumentException('DNS timeout must be positive.');
        }
        self::assertLookupHost($host);
        $this->scope->assertOutsideTransaction();
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if ($this->fixture !== null) {
            return ($this->fixture)($host, $timeoutMs);
        }

        /** @var array<string, array{addresses: list<string>, expires_at: float}> $cache */
        static $cache = [];
        $now = hrtime(true) / 1_000_000_000;
        $cached = $cache[$host] ?? null;
        if ($cached !== null && $cached['expires_at'] > $now) {
            return $cached['addresses'];
        }

        $script = <<<'PHP'
$records = dns_get_record($argv[1], DNS_A | DNS_AAAA);
if ($records === false) { exit(1); }
$addresses = [];
foreach ($records as $record) {
    $address = $record['ip'] ?? $record['ipv6'] ?? null;
    if ($address === null) { continue; }
    if (count($addresses) >= (int) $argv[2]) { exit(1); }
    $addresses[] = $address;
}
echo json_encode($addresses, JSON_THROW_ON_ERROR);
PHP;
        $output = self::runLookup($script, rtrim($host, '.').'.', $timeoutMs);
        try {
            $result = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid DNS response.');
        }
        if (! is_array($result) || ! array_is_list($result) || count($result) > self::MAX_ADDRESSES) {
            throw new RuntimeException('Invalid DNS response.');
        }
        $addresses = [];
        foreach ($result as $address) {
            if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('Invalid DNS response.');
            }
            $addresses[] = $address;
        }
        if ($addresses === []) {
            throw new RuntimeException('DNS resolution returned no addresses.');
        }

        if (count($cache) >= self::CACHE_MAX_ENTRIES) {
            $cache = array_filter($cache, static fn (array $entry): bool => $entry['expires_at'] > $now);
            if (count($cache) >= self::CACHE_MAX_ENTRIES) {
                $cache = [];
            }
        }
        $cache[$host] = ['addresses' => $addresses, 'expires_at' => $now + self::CACHE_TTL_SECONDS];

        return $addresses;
    }

    private static function assertLookupHost(string $host): void
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return;
        }
        $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
        if (strlen($host) > 253 || preg_match('/^[0-9.]+$/D', $host) === 1
            || preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.|$)/i', $host) === 1
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/Di', $host) !== 1) {
            throw new InvalidArgumentException('DNS host is invalid.');
        }
    }

    private static function runLookup(string $script, string $host, int $timeoutMs): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $script, '--', $host, (string) self::MAX_ADDRESSES],
            $descriptors,
            $pipes,
            null,
            [],
        );
        if (! is_resource($process)) {
            throw new RuntimeException('DNS resolution failed.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $stdout = $pipes[1] ?? null;
        $stderr = $pipes[2] ?? null;
        if (! is_resource($stdout) || ! is_resource($stderr)) {
            proc_terminate($process, 9);
            proc_close($process);
            throw new RuntimeException('DNS resolution failed.');
        }

        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        $deadlineNs = hrtime(true) + ($timeoutMs * 1_000_000);
        $output = '';
        $open = ['stdout' => $stdout, 'stderr' => $stderr];

        try {
            while ($open !== []) {
                $remainingNs = $deadlineNs - hrtime(true);
                if ($remainingNs <= 0) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('DNS resolution timed out.');
                }

                $read = array_values($open);
                $write = null;
                $except = null;
                $remainingUs = (int) ceil($remainingNs / 1000);
                $selected = @stream_select($read, $write, $except, intdiv($remainingUs, 1_000_000), $remainingUs % 1_000_000);
                if ($selected === false) {
                    continue;
                }

                foreach ($open as $key => $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk !== false && $chunk !== '' && $key === 'stdout') {
                        $output .= $chunk;
                        if (strlen($output) > self::MAX_OUTPUT_BYTES) {
                            proc_terminate($process, 9);
                            throw new RuntimeException('Invalid DNS response.');
                        }
                    }
                    if ($chunk === false || feof($stream)) {
                        unset($open[$key]);
                    }
                }
            }
        } finally {
            fclose($stdout);
            fclose($stderr);
            $exitCode = proc_close($process);
        }

        if ($exitCode !== 0) {
            throw new RuntimeException('DNS resolution failed.');
        }

        return $output;
    }
}
