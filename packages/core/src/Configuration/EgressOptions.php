<?php

declare(strict_types=1);

namespace Proxyma\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Outbound egress guard profile configuration (such as `draft_only` banking profile bindings).
 */
#[Api(since: '1.0')]
final readonly class EgressOptions implements OptionsFactory
{
    /**
     * @param  list<string>  $draftOnlyProfiles
     */
    public function __construct(
        public array $draftOnlyProfiles = [],
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'proxyma.egress'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['draft_only_profiles'], $path);

        $draftOnlyProfiles = self::readProfileList($validator, $path.'.draft_only_profiles', $config['draft_only_profiles'] ?? []);

        $validator->failIfAny();

        return new self($draftOnlyProfiles);
    }

    /** @return array{draft_only_profiles: list<string>} */
    public function toArray(): array
    {
        return [
            'draft_only_profiles' => $this->draftOnlyProfiles,
        ];
    }

    /** @return list<string> */
    private static function readProfileList(ConfigurationValidator $validator, string $path, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $validator->add($path, 'must be a list of non-empty profile, route, egress, or origin host identifiers');

            return [];
        }

        $profiles = [];
        foreach ($value as $index => $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                $validator->add($path.'.'.$index, 'must be a non-empty string identifier');

                continue;
            }
            $profiles[] = trim($entry);
        }

        return array_values(array_unique($profiles));
    }
}
