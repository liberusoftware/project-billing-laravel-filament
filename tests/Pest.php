<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ModulePackageTestCase;
use Tests\ModuleTestCases\IdentityFilamentFeatureTestCase;
use Tests\ModuleTestCases\LocalizationFeatureTestCase;
use Tests\ModuleTestCases\LocalizationLivewireFeatureTestCase;
use Tests\ModuleTestCases\ModuleManagerUnitTestCase;
use Tests\ModuleTestCases\SearchFeatureTestCase;
use Tests\ModuleTestCases\SettingsFeatureTestCase;
use Tests\ModuleTestCases\SettingsFilamentFeatureTestCase;
use Tests\ModuleTestCases\SocialstreamFeatureTestCase;
use Tests\TestCase;

require_once __DIR__.'/../modules/theme-support/tests/Fixtures/ComposerAvailability.php';
require_once __DIR__.'/../modules/theme-support/tests/Helpers.php';

$modulesDir = dirname(__DIR__).'/modules';
$moduleTestPrefixes = [];

foreach (glob($modulesDir.'/*/composer.json') ?: [] as $composerFile) {
    $data = json_decode((string) file_get_contents($composerFile), true);
    if (! is_array($data)) {
        continue;
    }

    $modRoot = dirname($composerFile);
    foreach ($data['autoload-dev']['psr-4'] ?? [] as $prefix => $paths) {
        foreach ((array) $paths as $relPath) {
            $moduleTestPrefixes[$prefix][] = $modRoot.'/'.trim((string) $relPath, '/').'/';
        }
    }
}

spl_autoload_register(static function (string $class) use ($moduleTestPrefixes): void {
    foreach ($moduleTestPrefixes as $prefix => $dirs) {
        if (! str_starts_with($class, $prefix)) {
            continue;
        }

        $relative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        foreach ($dirs as $dir) {
            $file = $dir.$relative;
            if (is_file($file)) {
                require_once $file;

                return;
            }
        }
    }
});

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('../modules/billing-*/tests/Feature');

pest()->extend(TestCase::class)->in('../modules/billing-*/tests/Unit');

// The runtime-selection rule reads config('modules.*'), which needs a booted container.
pest()->extend(TestCase::class)->in('../modules/billing-application/tests/Architecture');

pest()->extend(ModulePackageTestCase::class)->in(
    '../modules/activity-comments/tests/Feature/MigrationsTest.php',
    '../modules/activity-comments/tests/Unit',
    '../modules/analytics-core/tests',
    '../modules/analytics-google/tests',
    '../modules/analytics-meta/tests',
    '../modules/api-access/tests',
    '../modules/application/tests',
    '../modules/audit/tests/AuditTest.php',
    '../modules/currency-context/tests/Feature/CurrencyPreferencesTest.php',
    '../modules/currency-context/tests/Feature/OpenExchangeRateApiProviderTest.php',
    '../modules/currency-context/tests/Unit',
    '../modules/developer-experience/tests/Feature/EnvironmentDiagnosticsTest.php',
    '../modules/feature-flags/tests',
    '../modules/identity-core/tests/IdentityCoreTest.php',
    '../modules/jetstream-bridge/tests/JetstreamBridgeTest.php',
    '../modules/localization-core/tests/Unit',
    '../modules/localization-mymemory/tests',
    '../modules/module-manager-filament/tests',
    '../modules/notifications/tests',
    '../modules/observability/tests',
    '../modules/organizations-teams/tests/Unit',
    '../modules/sessions-devices/tests/Unit',
    '../modules/tenancy/tests/RuntimeContractsTest.php',
    '../modules/tenancy/tests/TenantContextTest.php',
    '../modules/theme-support/tests',
    '../modules/theme-support-livewire/tests/Feature/RedirectBoundaryTest.php',
    '../modules/theme-support-livewire/tests/Feature/ThemeSwitcherTest.php',
    '../modules/two-factor-authentication/tests/Unit',
    '../modules/users-roles/tests/UserRoleLookupTest.php',
    '../modules/users-roles/tests/UsersRolesCoverageTest.php',
    '../modules/webhooks/tests',
);

pest()->extend(ModuleManagerUnitTestCase::class)->in('../modules/module-manager/tests');

pest()->extend(LocalizationFeatureTestCase::class)->in('../modules/localization-core/tests/Feature');
pest()->extend(LocalizationLivewireFeatureTestCase::class)->in('../modules/localization-core-livewire/tests/Feature');
pest()->extend(SearchFeatureTestCase::class)->in(
    '../modules/search/tests/Feature/SearchServiceTest.php',
    '../modules/search/tests/Feature/SearcherRegistryTest.php',
);
pest()->extend(SettingsFeatureTestCase::class)->in('../modules/settings/tests/Feature');
pest()->extend(SocialstreamFeatureTestCase::class)->in('../modules/identity-socialstream/tests/Feature');
pest()->extend(IdentityFilamentFeatureTestCase::class)->in('../modules/identity-core-filament/tests/Feature/UserResourceTest.php');
pest()->extend(SettingsFilamentFeatureTestCase::class)->in('../modules/settings-filament/tests/Feature');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in(
        '../modules/activity-comments/tests/Feature/ModuleCoverageTest.php',
        '../modules/affiliate-core/tests',
        '../modules/audit/tests/Feature/ModuleCoverageTest.php',
        '../modules/currency-context/tests/Feature/ModuleCoverageTest.php',
        '../modules/developer-experience/tests/Feature/ModuleCoverageTest.php',
        '../modules/files-media/tests/Feature/ModuleCoverageTest.php',
        '../modules/identity-core/tests/Feature/ModuleCoverageTest.php',
        '../modules/identity-core-filament/tests/Feature/ModuleCoverageTest.php',
        '../modules/import-export/tests/Feature/ModuleCoverageTest.php',
        '../modules/integrations/tests',
        '../modules/jetstream-bridge/tests/Feature/ModuleCoverageTest.php',
        '../modules/module-billing-*/tests',
        '../modules/module-liberu-*/tests',
        '../modules/liberu-*/tests',
        '../modules/organizations-teams/tests/Feature',
        '../modules/organizations-teams-filament/tests/Feature',
        '../modules/payment-core/tests',
        '../modules/profiles/tests/Feature/ModuleCoverageTest.php',
        '../modules/roles-permissions-filament/tests',
        '../modules/scheduler-queues/tests',
        '../modules/search/tests/Feature/ModuleCoverageTest.php',
        '../modules/search-api/tests/Feature/ModuleCoverageTest.php',
        '../modules/sessions-devices/tests/Feature/ModuleCoverageTest.php',
        '../modules/sessions-devices-filament/tests',
        '../modules/tenancy/tests/Feature/ModuleCoverageTest.php',
        '../modules/theme-support-livewire/tests/Feature/ModuleCoverageTest.php',
        '../modules/two-factor-authentication/tests/Feature/ModuleCoverageTest.php',
        '../modules/users-roles/tests/Feature/ModuleCoverageTest.php',
    );
