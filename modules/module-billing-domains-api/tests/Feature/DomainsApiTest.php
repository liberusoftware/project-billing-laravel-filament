<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Domains\Api\Http\Controllers\DomainController;
use Liberu\Billing\Domains\Contracts\RegistrarClient;
use Liberu\Billing\Domains\Services\RegistrarManager;

function registerApiTestRegistrar(): void
{
    app(RegistrarManager::class)->register('api-reg', new class() implements RegistrarClient
    {
        public function registerDomain(string $domainName, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'REG-1'];
        }

        public function renewDomain(string $domainName, int $period): ?array
        {
            return ['new_expiration_date' => now()->addYears($period), 'epp_code' => 'REN-1'];
        }

        public function transferDomain(string $domainName, string $authCode, mixed $customerId): ?array
        {
            return ['expiration_date' => now()->addYear(), 'epp_code' => 'TRF-1'];
        }

        public function checkAvailability(string $domainName): bool
        {
            return true;
        }

        public function getAvailableTlds(): array
        {
            return ['.com', '.net'];
        }

        public function getDomainPrice(string $tld): float
        {
            return 12.00;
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

it('manages domains, lifecycle operations, TLDs, contacts, DNS, and EPP operations through the domains API', function (): void {
    registerApiTestRegistrar();

    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    Sanctum::actingAs($user, ['billing.domains.read', 'billing.domains.write']);

    $customerId = DB::table('customers')->insertGetId([
        'team_id' => $user->current_team_id,
        'name' => 'API Customer',
        'email' => 'api-customer@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $domainId = $this->postJson('/api/v1/billing/domains', [
        'name' => 'api-example.com',
        'registrar' => 'api-reg',
        'metadata' => ['env' => 'test'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'domain')
        ->assertJsonPath('data.attributes.name', 'api-example.com')
        ->json('data.id');

    $this->getJson('/api/v1/billing/domains?per_page=10')
        ->assertOk()
        ->assertJsonPath('data.0.id', $domainId)
        ->assertJsonPath('meta.last_page', 1);

    $this->getJson("/api/v1/billing/domains/{$domainId}")
        ->assertOk()
        ->assertJsonPath('data.id', $domainId);

    $this->patchJson("/api/v1/billing/domains/{$domainId}", [
        'status' => 'active',
        'registrar' => 'api-reg',
    ])->assertOk()
        ->assertJsonPath('data.attributes.status', 'active');

    $this->getJson('/api/v1/billing/domains/search?domain=available-brand.com&registrar=api-reg')
        ->assertOk()
        ->assertJsonPath('domain', 'available-brand.com')
        ->assertJsonPath('available', true);

    $this->postJson('/api/v1/billing/domains/tlds', [
        'name' => '.io',
        'registrar_cost' => 25,
        'base_price' => 30,
        'markup_type' => 'fixed',
        'markup_value' => 5,
        'enabled' => true,
    ])->assertCreated()
        ->assertJsonPath('data.type', 'domain-tld');

    $this->postJson('/api/v1/billing/domains/tlds/sync', [
        'registrar' => 'api-reg',
        'markup_value' => 15,
    ])->assertOk()
        ->assertJsonPath('synchronized', 2);

    $this->getJson('/api/v1/billing/domains/tlds')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $this->postJson("/api/v1/billing/domains/{$domainId}/register", [
        'customer_id' => $customerId,
    ])->assertOk()
        ->assertJsonPath('data.attributes.status', 'registered');

    $this->postJson("/api/v1/billing/domains/{$domainId}/renew", [
        'period' => 2,
    ])->assertOk()
        ->assertJsonPath('data.attributes.status', 'registered');

    $this->postJson("/api/v1/billing/domains/{$domainId}/transfer", [
        'auth_code' => 'EPP-AUTH-99',
        'customer_id' => $customerId,
        'registrar' => 'api-reg',
    ])->assertOk()
        ->assertJsonPath('data.attributes.status', 'transfer_pending');

    $this->postJson("/api/v1/billing/domains/{$domainId}/redeem")
        ->assertOk()
        ->assertJsonPath('data.attributes.status', 'redemption_pending');

    $this->postJson('/api/v1/billing/domains/contacts', [
        'handle' => 'admin-1',
        'name' => 'Admin Contact',
        'email' => 'admin@example.com',
        'details' => ['country' => 'GB'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'domain-contact');

    $this->getJson('/api/v1/billing/domains/contacts')
        ->assertOk()
        ->assertJsonPath('data.0.attributes.handle', 'ADMIN-1');

    $this->postJson("/api/v1/billing/domains/{$domainId}/dns", [
        'type' => 'A',
        'host' => '@',
        'value' => '192.0.2.10',
        'ttl' => 300,
    ])->assertCreated()
        ->assertJsonPath('data.type', 'dns-record');

    $this->getJson("/api/v1/billing/domains/{$domainId}/dns")
        ->assertOk()
        ->assertJsonPath('data.0.attributes.value', '192.0.2.10');

    Model::preventAccessingMissingAttributes(false);
    try {
        $this->getJson('/api/v1/billing/domains/epp-operations')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'epp-operation');
    } finally {
        Model::preventAccessingMissingAttributes(true);
    }

    $this->deleteJson("/api/v1/billing/domains/{$domainId}")
        ->assertNoContent();

    $controller = app(DomainController::class);
    $fallback = (fn (User $model): array => $this->resource($model))->call($controller, $user);
    expect($fallback['attributes'])->toBe([]);
});
