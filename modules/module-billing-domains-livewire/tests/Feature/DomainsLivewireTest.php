<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Domains\Contracts\RegistrarClient;
use Liberu\Billing\Domains\Livewire\Components\DomainList;
use Liberu\Billing\Domains\Livewire\Components\DomainSearch;
use Liberu\Billing\Domains\Livewire\Components\DomainSupport;
use Liberu\Billing\Domains\Livewire\Components\DomainTldList;
use Liberu\Billing\Domains\Models\DnsRecord;
use Liberu\Billing\Domains\Models\Domain;
use Liberu\Billing\Domains\Models\DomainContact;
use Liberu\Billing\Domains\Models\DomainTld;
use Liberu\Billing\Domains\Models\EppOperation;
use Liberu\Billing\Domains\Services\RegistrarManager;
use Livewire\Livewire;

function registerLivewireTestRegistrar(): void
{
    app(RegistrarManager::class)->register('lw-reg', new class() implements RegistrarClient
    {
        public function registerDomain(string $domainName, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'LW-REG'];
        }

        public function renewDomain(string $domainName, int $period): ?array
        {
            return ['new_expiration_date' => now()->addYears($period), 'epp_code' => 'LW-REN'];
        }

        public function transferDomain(string $domainName, string $authCode, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'LW-TRF'];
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
            return 11.50;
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

it('manages domains, search, support records, and TLDs via Livewire components', function (): void {
    registerLivewireTestRegistrar();

    $livewireMap = [
        'module-billing-domains::domain-list' => DomainList::class,
        'module-billing-domains::search' => DomainSearch::class,
        'module-billing-domains::support' => DomainSupport::class,
        'module-billing-domains::tld-list' => DomainTldList::class,
    ];
    Livewire::resolveMissingComponent(static fn (string $name): ?string => $livewireMap[$name] ?? null);

    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    $this->actingAs($user, 'web');
    Sanctum::actingAs($user, ['billing.domains.read', 'billing.domains.write']);

    $customerId = DB::table('customers')->insertGetId([
        'team_id' => $user->current_team_id,
        'name' => 'Livewire Customer',
        'email' => 'lw-customer@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $list = Livewire::test(DomainList::class)
        ->set('showCreate', true)
        ->set('name', 'lw-domain.com')
        ->set('registrar', 'lw-reg')
        ->call('createDomain')
        ->assertHasNoErrors()
        ->assertSet('showCreate', false);

    $domain = Domain::query()->where('name', 'lw-domain.com')->sole();

    $list->set('selectedDomainId', $domain->id)
        ->set('domainStatus', 'active')
        ->set('domainRegistrar', 'lw-reg')
        ->call('updateDomain')
        ->assertHasNoErrors();

    $list->set('customerId', (string) $customerId)
        ->call('register', $domain->id)
        ->assertHasNoErrors();

    expect($domain->fresh()->status)->toBe('registered');

    $list->set('renewalPeriod', 2)
        ->call('renew', $domain->id)
        ->assertHasNoErrors();

    $list->set('authCode', 'EPP-LW-1')
        ->set('customerId', (string) $customerId)
        ->call('transfer', $domain->id)
        ->assertHasNoErrors();

    expect($domain->fresh()->status)->toBe('transfer_pending');

    $list->call('redeem', $domain->id)
        ->assertHasNoErrors();

    expect($domain->fresh()->status)->toBe('redemption_pending');

    Livewire::test(DomainSearch::class)
        ->set('domain', 'lw-search.com')
        ->set('registrar', 'lw-reg')
        ->call('search')
        ->assertHasNoErrors()
        ->assertSet('result.domain', 'lw-search.com')
        ->assertSet('result.available', true);

    Livewire::test(DomainSupport::class)
        ->set('handle', 'lw-c1')
        ->set('contactName', 'Livewire Contact')
        ->set('email', 'lw-contact@example.com')
        ->call('createContact')
        ->assertHasNoErrors()
        ->set('domainId', (string) $domain->id)
        ->set('dnsType', 'A')
        ->set('dnsHost', 'www')
        ->set('dnsValue', '192.0.2.20')
        ->set('dnsTtl', 600)
        ->call('saveDnsRecord')
        ->assertHasNoErrors()
        ->set('eppOperation', 'check')
        ->set('eppStatus', 'completed')
        ->set('eppCode', '1000')
        ->set('eppPayload', '{"note":"ok"}')
        ->call('recordEppOperation')
        ->assertHasNoErrors();

    expect(DomainContact::query()->where('handle', 'LW-C1')->exists())->toBeTrue()
        ->and(DnsRecord::query()->where('domain_id', $domain->id)->where('host', 'www')->exists())->toBeTrue()
        ->and(EppOperation::query()->where('domain_id', $domain->id)->where('operation', 'check')->exists())->toBeTrue();

    Livewire::test(DomainTldList::class)
        ->set('showCreate', true)
        ->set('name', '.app')
        ->set('basePrice', '18')
        ->set('markupType', 'percentage')
        ->set('markupValue', '10')
        ->call('saveTld')
        ->assertHasNoErrors()
        ->assertSet('showCreate', false);

    expect(DomainTld::query()->where('name', '.app')->exists())->toBeTrue();
});
