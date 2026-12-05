<?php

declare(strict_types=1);

namespace Proxyma\Webhooks;

use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Cross-process file-backed replay store using per-token `flock(LOCK_EX)` locking.
 *
 * Ensures that duplicate webhook deliveries arriving at separate PHP processes within
 * the replay retention window are atomically detected and rejected.
 */
#[Api(since: '1.0')]
final readonly class FileWebhookReplayStore implements WebhookReplayStore
{
    private string $directory;

    public function __construct(?string $directory = null)
    {
        $resolved = $directory !== null ? trim($directory) : sys_get_temp_dir().'/proxyma-webhook-replay';
        if ($resolved === '') {
            throw new InvalidArgumentException('Webhook replay store directory must be non-empty.');
        }

        $this->directory = rtrim($resolved, '/\\');
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function claimIfUnseen(string $jtiKey, int $nowEpoch, int $expiresAtEpoch): bool
    {
        $this->ensureDirectory();
        $path = $this->tokenPath($jtiKey);
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Unable to open webhook replay store file [%s].', $path));
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException(sprintf('Unable to acquire exclusive replay lock for [%s].', $path));
            }

            rewind($handle);
            $raw = stream_get_contents($handle);
            $existingExpiry = is_string($raw) ? $this->parseExpiry($raw) : null;

            if ($existingExpiry !== null && $existingExpiry > $nowEpoch) {
                return false;
            }

            rewind($handle);
            ftruncate($handle, 0);
            $written = fwrite($handle, (string) $expiresAtEpoch);
            if ($written === false) {
                throw new RuntimeException(sprintf('Unable to persist webhook replay token to [%s].', $path));
            }
            fflush($handle);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function has(string $jtiKey, int $nowEpoch): bool
    {
        $path = $this->tokenPath($jtiKey);
        if (! is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            if (! flock($handle, LOCK_SH)) {
                return false;
            }

            $raw = stream_get_contents($handle);
            $existingExpiry = is_string($raw) ? $this->parseExpiry($raw) : null;

            return $existingExpiry !== null && $existingExpiry > $nowEpoch;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Remove expired token files from the replay store directory.
     */
    public function pruneExpired(int $nowEpoch): int
    {
        if (! is_dir($this->directory)) {
            return 0;
        }

        $files = glob($this->directory.'/*.jti');
        if (! is_array($files)) {
            return 0;
        }

        $removed = 0;
        foreach ($files as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }

            $expired = false;
            try {
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    $raw = stream_get_contents($handle);
                    $expiry = is_string($raw) ? $this->parseExpiry($raw) : null;
                    $expired = $expiry === null || $expiry <= $nowEpoch;
                    flock($handle, LOCK_UN);
                }
            } finally {
                fclose($handle);
            }

            if ($expired && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Unable to create webhook replay store directory [%s].', $this->directory));
        }
    }

    private function tokenPath(string $jtiKey): string
    {
        return $this->directory.'/'.hash('sha256', $jtiKey).'.jti';
    }

    private function parseExpiry(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        return (int) $trimmed;
    }
}
