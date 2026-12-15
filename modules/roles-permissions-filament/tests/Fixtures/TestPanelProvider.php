<?php

declare(strict_types=1);

namespace Liberu\Foundation\RolesPermissionsFilament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Liberu\Foundation\RolesPermissionsFilament\RolesPermissionsFilamentPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugins([RolesPermissionsFilamentPlugin::make()]);
    }
}
