<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Policy;

use BackedEnum;
use Override;
use Packman\Attributes\Api;
use Proxyma\Filament\ProxymaPlugin;
use Throwable;
use UnitEnum;

#[Api(since: '1.0')]
class PolicyInspector extends BindingsPage
{
    #[Override]
    protected static bool $readOnly = true;

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.policy_inspector.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.policy_inspector.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.policy_inspector.description');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        try {
            $group = ProxymaPlugin::get()->getOperationsNavigationGroup();
            if ($group !== null) {
                return $group;
            }
        } catch (Throwable) {
            // Standalone Livewire test without registered panel plugin.
        }

        return __('proxyma-filament::proxyma.navigation.operations_group');
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return 'heroicon-o-magnifying-glass-circle';
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return 50;
    }
}
