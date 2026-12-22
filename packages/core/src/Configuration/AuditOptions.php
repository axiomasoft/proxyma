<?php

declare(strict_types=1);

namespace Proxyma\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Audit event recording configuration.
 *
 * Disabling `record_reads` suppresses `event_kind = 'read'` rows in
 * `pxm_audit_events`; mutation audits remain mandatory.
 */
#[Api(since: '1.0')]
final readonly class AuditOptions implements OptionsFactory
{
    public function __construct(
        public bool $recordReads = true,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'proxyma.audit'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['record_reads'], $path);

        $recordReads = $config['record_reads'] ?? true;

        if (! is_bool($recordReads)) {
            $validator->add($path.'.record_reads', 'must be a boolean');
            $recordReads = true;
        }

        $validator->failIfAny();

        return new self($recordReads);
    }
}
