<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Domains\Actions\CreateDomain;
use Liberu\Billing\Domains\Actions\CreateDomainContact;
use Liberu\Billing\Domains\Actions\RecordEppOperation;
use Liberu\Billing\Domains\Actions\UpsertDnsRecord;
use Liberu\Billing\Domains\Contracts\RegistrarClient;
use Liberu\Billing\Domains\Filament\DomainsFilamentPlugin;
use Liberu\Billing\Domains\Filament\Resources\DnsRecordResource;
use Liberu\Billing\Domains\Filament\Resources\DomainContactResource;
use Liberu\Billing\Domains\Filament\Resources\DomainResource;
use Liberu\Billing\Domains\Filament\Resources\DomainResource\Pages\CreateDomain as CreateDomainPage;
use Liberu\Billing\Domains\Filament\Resources\DomainResource\Pages\ListDomains;
use Liberu\Billing\Domains\Filament\Resources\DomainTldResource\Pages\CreateDomainTld;
use Liberu\Billing\Domains\Filament\Resources\DomainTldResource\Pages\ListDomainTlds;
use Liberu\Billing\Domains\Filament\Resources\EppOperationResource;
use Liberu\Billing\Domains\Models\Domain;
use Liberu\Billing\Domains\Models\DomainTld;
use Liberu\Billing\Domains\Services\RegistrarManager;
use Livewire\Livewire;

function registerFilamentTestRegistrar(): void
{
    app(RegistrarManager::class)->register('filament-reg', new class() implements RegistrarClient
    {
        public function registerDomain(string $domainName, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'FIL-REG'];
        }

        public function renewDomain(string $domainName, int $period): ?array
        {
            return ['new_expiration_date' => now()->addYears($period), 'epp_code' => 'FIL-REN'];
        }

        public function transferDomain(string $domainName, string $authCode, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'FIL-TRF'];
        }

        public function checkAvailability(string $domainName): bool
        {
            return true;
        }

        public function getAvailableTlds(): array
        {
            return ['.com'];
        }

        public function getDomainPrice(string $tld): float
        {
            return 10.00;
        }

        public function getDnsRecords(string $domainName): array
        {
            return [];
        }

        public function addDnsRecord(string $domainName, array $record): bool
        {
            return true;
        }

        public function deleteDnsRecord(string $domainName, string $recordId): bool
        {
            return true;
        }

        public function getWhoisContacts(string $domainName): array
        {
            return [];
        }

        public function updateWhoisContacts(string $domainName, array $contacts): bool
        {
            return true;
        }
    });
}

it('manages domains, TLDs, and support resources through Filament', function (): void {
    registerFilamentTestRegistrar();

    $actor = User::factory()->withPersonalTeam()->create();
    $actor->switchTeam($actor->ownedTeams()->sole());
    $this->actingAs($actor, 'web');
    Sanctum::actingAs($actor, ['billing.domains.read', 'billing.domains.write']);

    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    $panel->boot();
    URL::defaults(['tenant' => $actor->currentTeam->getKey()]);

    $plugin = DomainsFilamentPlugin::make();
    expect($plugin->getId())->toBe('module-billing-domains-filament');
    $plugin->register($panel);
    $plugin->boot($panel);

    $customerId = DB::table('customers')->insertGetId([
        'team_id' => $actor->current_team_id,
        'name' => 'Filament Customer',
        'email' => 'filament-customer@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(CreateDomainPage::class)->fillForm([
        'name' => 'filament-domain.com',
        'status' => 'active',
        'registrar' => 'filament-reg',
    ])->call('create')->assertHasNoFormErrors();

    $domain = Domain::query()->where('name', 'filament-domain.com')->sole();

    Livewire::test(ListDomains::class)
        ->assertCanSeeTableRecords([$domain])
        ->callTableAction('register', $domain, data: ['customer_id' => (string) $customerId]);

    expect($domain->fresh()->status)->toBe('registered');

    Livewire::test(ListDomains::class)
        ->callTableAction('renew', $domain->fresh(), data: ['period' => 2]);

    expect($domain->fresh()->status)->toBe('registered');

    Livewire::test(ListDomains::class)
        ->callTableAction('transfer', $domain->fresh(), data: [
            'auth_code' => 'EPP-FIL-1',
            'customer_id' => (string) $customerId,
            'registrar' => 'filament-reg',
        ]);

    expect($domain->fresh()->status)->toBe('transfer_pending');

    $expiredDomain = app(CreateDomain::class)->handle($actor->current_team_id, [
        'name' => 'expired-filament.com',
        'status' => 'expired',
        'registrar' => 'filament-reg',
    ]);

    Livewire::test(ListDomains::class)
        ->callTableAction('redeem', $expiredDomain);

    expect($expiredDomain->fresh()->status)->toBe('redemption_pending');

    Livewire::test(CreateDomainTld::class)->fillForm([
        'name' => '.dev',
        'registrar_cost' => 12,
        'base_price' => 15,
        'markup_type' => 'fixed',
        'markup_value' => 2,
    ])->call('create')->assertHasNoFormErrors();

    $tld = DomainTld::query()->where('name', '.dev')->sole();

    Livewire::test(ListDomainTlds::class)
        ->assertCanSeeTableRecords([$tld]);

    $contact = app(CreateDomainContact::class)->execute($actor->current_team_id, [
        'handle' => 'FIL-1',
        'name' => 'Fil Contact',
        'email' => 'fil-contact@example.com',
    ]);
    $dns = app(UpsertDnsRecord::class)->execute($actor->current_team_id, [
        'domain_id' => $domain->id,
        'type' => 'A',
        'host' => '@',
        'value' => '192.0.2.5',
    ]);
    $epp = app(RecordEppOperation::class)->execute($domain, 'check', 'completed');

    $mockTableHost = Mockery::mock(HasTable::class);
    $mockSchemaHost = Mockery::mock(HasSchemas::class);

    expect(DnsRecordResource::table(Table::make($mockTableHost))->getColumns())->not->toBeEmpty()
        ->and(DnsRecordResource::getEloquentQuery()->pluck('id')->all())->toBe([$dns->id])
        ->and(DomainContactResource::form(Schema::make($mockSchemaHost))->getComponents())->not->toBeEmpty()
        ->and(DomainContactResource::table(Table::make($mockTableHost))->getColumns())->not->toBeEmpty()
        ->and(DomainContactResource::getEloquentQuery()->pluck('id')->all())->toBe([$contact->id])
        ->and(EppOperationResource::table(Table::make($mockTableHost))->getColumns())->not->toBeEmpty()
        ->and(EppOperationResource::getEloquentQuery()->pluck('id')->all())->toContain($epp->id);
});

it('scopes Filament domain queries to null team when no current team is active', function (): void {
    $teamUser = User::factory()->withPersonalTeam()->create();
    $teamId = $teamUser->ownedTeams()->sole()->id;

    app(CreateDomain::class)->handle($teamId, ['name' => 'private-domain.com']);

    $userWithoutTeam = User::factory()->create();
    $this->actingAs($userWithoutTeam, 'web');

    expect(DomainResource::getEloquentQuery()->count())->toBe(0);
});
