<?php

declare(strict_types=1);

namespace Proxyma\Webhooks;

use Packman\Attributes\Api;

/**
 * Cross-process persistent replay store for webhook `jti` identifiers.
 */
#[Api(since: '1.0')]
interface WebhookReplayStore
{
    /**
     * Atomically check whether `$jtiKey` is unseen (or expired at `$nowEpoch`) and, if so,
     * record it until `$expiresAtEpoch`.
     *
     * Returns `true` when the token is newly claimed (first delivery) and `false` when it
     * was already claimed and has not expired (replay detected).
     */
    public function claimIfUnseen(string $jtiKey, int $nowEpoch, int $expiresAtEpoch): bool;

    /**
     * Check whether `$jtiKey` is currently recorded and unexpired at `$nowEpoch`.
     */
    public function has(string $jtiKey, int $nowEpoch): bool;
}
