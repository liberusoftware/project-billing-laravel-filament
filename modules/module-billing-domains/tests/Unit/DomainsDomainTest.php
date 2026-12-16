<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Domains\Actions\CreateDomain;
use Liberu\Billing\Domains\Actions\CreateDomainContact;
use Liberu\Billing\Domains\Actions\DeleteDomain;
use Liberu\Billing\Domains\Actions\RecordEppOperation;
use Liberu\Billing\Domains\Actions\RedeemDomain;
use Liberu\Billing\Domains\Actions\RegisterDomain;
use Liberu\Billing\Domains\Actions\RenewDomain;
use Liberu\Billing\Domains\Actions\TransferDomain;
use Liberu\Billing\Domains\Actions\UpdateDomain;
use Liberu\Billing\Domains\Actions\UpsertDnsRecord;
use Liberu\Billing\Domains\Actions\UpsertDomainTld;
use Liberu\Billing\Domains\Contracts\RegistrarClient;
use Liberu\Billing\Domains\Events\DnsRecordUpserted;
use Liberu\Billing\Domains\Events\DomainContactCreated;
use Liberu\Billing\Domains\Events\DomainCreated;
use Liberu\Billing\Domains\Events\DomainDeleted;
use Liberu\Billing\Domains\Events\DomainRedeemed;
use Liberu\Billing\Domains\Events\DomainRegistered;
use Liberu\Billing\Domains\Events\DomainRenewed;
use Liberu\Billing\Domains\Events\DomainTldUpserted;
use Liberu\Billing\Domains\Events\DomainTransferred;
use Liberu\Billing\Domains\Events\DomainUpdated;
use Liberu\Billing\Domains\Models\Domain;
use Liberu\Billing\Domains\Models\DomainContact;
use Liberu\Billing\Domains\Models\EppOperation;
use Liberu\Billing\Domains\Queries\ListDomainsRecords;
use Liberu\Billing\Domains\Queries\SearchDomains;
use Liberu\Billing\Domains\Services\DomainPricingService;
use Liberu\Billing\Domains\Services\RegistrarManager;
use Liberu\Billing\Domains\Support\AbstractRegistrarClient;
use Liberu\Billing\Domains\Support\CustomerReference;

function fakeRegistrarClient(bool $succeeds = true): RegistrarClient
{
    return new class($succeeds) implements RegistrarClient
    {
        public function __construct(private readonly bool $succeeds) {}

        public function registerDomain(string $domainName, mixed $customerId): ?array
        {
            return $this->succeeds ? ['expiration_date' => now()->addYear(), 'epp_code' => 'EPP-REG'] : null;
        }

        public function renewDomain(string $domainName, int $period): ?array
        {
            return $this->succeeds ? ['new_expiration_date' => now()->addYears($period), 'epp_code' => 'EPP-REN'] : null;
        }

        public function transferDomain(string $domainName, string $authCode, mixed $customerId): ?array
        {
            return $this->succeeds ? ['expiration_date' => now()->addYear(), 'epp_code' => 'EPP-TRF'] : null;
        }

        public function checkAvailability(string $domainName): bool
        {
            return ! str_ends_with($domainName, '.org');
        }

        public function getAvailableTlds(): array
        {
            return ['.com', 'net', '', '.'];
        }

        public function getDomainPrice(string $tld): float
        {
            return match ($tld) {
                '.com' => 12.50,
                '.net' => 14.00,
                default => 10.00,
            };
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
    };
}

it('creates, updates, lists, redeems, and deletes domains while dispatching events', function (): void {
    Event::fake([
        DomainCreated::class,
        DomainUpdated::class,
        DomainRedeemed::class,
        DomainDeleted::class,
    ]);

    $domain = app(CreateDomain::class)->handle(10, [
        'name' => '  Example.COM. ',
        'registrar' => 'sandbox',
        'metadata' => ['source' => 'test'],
    ]);

    expect($domain->name)->toBe('example.com')
        ->and($domain->status)->toBe('active')
        ->and($domain->metadata)->toBe(['source' => 'test']);

    $updated = app(UpdateDomain::class)->handle($domain, [
        'name' => 'Updated.COM.',
        'status' => 'expired',
        'registrar' => 'sandbox',
        'transfer_status' => 'none',
        'metadata' => ['source' => 'updated'],
    ]);

    expect($updated->name)->toBe('updated.com')
        ->and($updated->status)->toBe('expired');

    $listed = app(ListDomainsRecords::class)->handle(10);
    expect($listed->pluck('id')->all())->toBe([$updated->id]);

    $redeemed = app(RedeemDomain::class)->execute($updated);
    expect($redeemed->status)->toBe('redemption_pending')
        ->and($redeemed->metadata)->toHaveKey('redemption_requested_at');

    app(DeleteDomain::class)->execute($redeemed);
    expect(Domain::query()->find($redeemed->id))->toBeNull();

    Event::assertDispatched(DomainCreated::class);
    Event::assertDispatched(DomainUpdated::class);
    Event::assertDispatched(DomainRedeemed::class);
    Event::assertDispatched(DomainDeleted::class);
});

it('registers, renews, and transfers domains through the registrar manager and handles errors', function (): void {
    Event::fake([
        DomainRegistered::class,
        DomainRenewed::class,
        DomainTransferred::class,
    ]);

    $teamOwner = User::factory()->withPersonalTeam()->create();
    $teamId = $teamOwner->ownedTeams()->sole()->id;

    $customerId = DB::table('customers')->insertGetId([
        'team_id' => $teamId,
        'name' => 'Domain Customer',
        'email' => 'domain-customer@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $registrars = app(RegistrarManager::class);
    $registrars->register('sandbox', fakeRegistrarClient(true));
    $registrars->register('failing', fakeRegistrarClient(false));

    expect(fn () => $registrars->register('   ', fakeRegistrarClient(true)))
        ->toThrow(InvalidArgumentException::class, 'Registrar name cannot be empty.');
    expect(fn () => $registrars->client('missing'))
        ->toThrow(InvalidArgumentException::class, 'Registrar [missing] is not registered.');

    $domain = app(CreateDomain::class)->handle($teamId, [
        'name' => 'lifecycle.com',
        'registrar' => 'sandbox',
    ]);

    $registered = app(RegisterDomain::class)->execute($domain, $customerId);
    expect($registered->status)->toBe('registered')
        ->and($registered->registered_at)->not->toBeNull()
        ->and($registered->expires_at)->not->toBeNull();

    expect(fn () => app(RenewDomain::class)->execute($registered, 0))
        ->toThrow(InvalidArgumentException::class);

    $renewed = app(RenewDomain::class)->execute($registered, 2);
    expect($renewed->status)->toBe('registered');

    expect(fn () => app(TransferDomain::class)->execute($renewed, '   ', $customerId))
        ->toThrow(InvalidArgumentException::class);

    $transferred = app(TransferDomain::class)->execute($renewed, 'AUTH-123', $customerId, 'sandbox');
    expect($transferred->status)->toBe('transfer_pending')
        ->and($transferred->transfer_status)->toBe('pending');

    $failingDomain = app(CreateDomain::class)->handle($teamId, [
        'name' => 'fail.com',
        'registrar' => 'failing',
    ]);

    expect(fn () => app(RegisterDomain::class)->execute($failingDomain, $customerId))
        ->toThrow(RuntimeException::class)
        ->and(fn () => app(RenewDomain::class)->execute($failingDomain, 1))
        ->toThrow(RuntimeException::class)
        ->and(fn () => app(TransferDomain::class)->execute($failingDomain, 'AUTH-123', $customerId))
        ->toThrow(RuntimeException::class);

    $ops = EppOperation::query()->where('domain_id', $domain->id)->get();
    expect($ops)->toHaveCount(3)
        ->and($ops->first()->payload)->toBeArray();

    Event::assertDispatched(DomainRegistered::class);
    Event::assertDispatched(DomainRenewed::class);
    Event::assertDispatched(DomainTransferred::class);
});

it('manages domain contacts, DNS records, TLD pricing, and domain search', function (): void {
    Event::fake([
        DomainContactCreated::class,
        DnsRecordUpserted::class,
        DomainTldUpserted::class,
    ]);

    expect(fn () => app(CreateDomainContact::class)->execute(0, []))
        ->toThrow(InvalidArgumentException::class);

    $contact = app(CreateDomainContact::class)->execute(10, [
        'handle' => 'tech-1',
        'name' => 'Jane Doe',
        'email' => 'JANE@EXAMPLE.COM',
        'details' => ['org' => 'Acme'],
    ]);

    expect($contact->handle)->toBe('TECH-1')
        ->and($contact->email)->toBe('jane@example.com')
        ->and($contact->details)->toBe(['org' => 'Acme']);

    $domain = app(CreateDomain::class)->handle(10, ['name' => 'dns-test.com']);

    expect(fn () => app(UpsertDnsRecord::class)->execute(10, ['domain_id' => $domain->id, 'type' => 'INVALID', 'host' => '@', 'value' => '1.1.1.1']))
        ->toThrow(InvalidArgumentException::class);

    $dns = app(UpsertDnsRecord::class)->execute(10, [
        'domain_id' => $domain->id,
        'type' => 'a',
        'host' => '@',
        'value' => '192.0.2.1',
        'ttl' => 300,
    ]);

    expect($dns->type)->toBe('A')
        ->and($dns->ttl)->toBe(300);

    expect(fn () => app(UpsertDomainTld::class)->execute(['name' => '!', 'base_price' => -1]))
        ->toThrow(InvalidArgumentException::class);

    $tldPct = app(UpsertDomainTld::class)->execute([
        'name' => 'com',
        'registrar_cost' => 10,
        'base_price' => 10,
        'markup_type' => 'percentage',
        'markup_value' => 25,
    ]);
    $tldFixed = app(UpsertDomainTld::class)->execute([
        'name' => '.net',
        'base_price' => 10,
        'markup_type' => 'fixed',
        'markup_value' => 3.5,
    ]);
    $tldNone = app(UpsertDomainTld::class)->execute([
        'name' => '.org',
        'base_price' => 9.99,
        'markup_type' => 'none',
        'markup_value' => 0,
    ]);

    expect($tldPct->calculatePrice())->toBe(12.5)
        ->and($tldFixed->calculatePrice())->toBe(13.5)
        ->and($tldNone->calculatePrice())->toBe(9.99)
        ->and($tldPct->enabled)->toBeTrue();

    $registrars = app(RegistrarManager::class);
    $registrars->register('search-reg', fakeRegistrarClient(true));

    $pricing = app(DomainPricingService::class);
    expect($pricing->priceForDomain(15.5, true))->toBe(0.0)
        ->and($pricing->priceForDomain(15.555, false))->toBe(15.56)
        ->and($pricing->calculateDomainPrice('my-site.com'))->toBe(12.5)
        ->and(fn () => $pricing->calculateDomainPrice('invalid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $pricing->calculateDomainPrice('site.unknown'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $pricing->syncTlds('search-reg', -5))
        ->toThrow(InvalidArgumentException::class)
        ->and($pricing->syncTlds('search-reg', 10))->toBe(2);

    $search = app(SearchDomains::class);
    expect(fn () => $search->execute('not a domain!', 'search-reg'))
        ->toThrow(InvalidArgumentException::class);

    $result = $search->execute('mybrand.com', 'search-reg', ['com', 'net', 'org']);
    expect($result['domain'])->toBe('mybrand.com')
        ->and($result['available'])->toBeTrue()
        ->and($result['price'])->toBe(12.5)
        ->and($result['suggestions'])->toHaveCount(2)
        ->and($result['suggestions'][1]['available'])->toBeFalse()
        ->and($result['suggestions'][1]['price'])->toBeNull();

    $epp = app(RecordEppOperation::class)->execute($domain, 'info', 'completed', ['ok' => true], '1000');
    expect($epp->epp_code)->toBe('1000');

    Event::assertDispatched(DomainContactCreated::class);
    Event::assertDispatched(DnsRecordUpserted::class);
    Event::assertDispatched(DomainTldUpserted::class, 3);
});

it('validates customer references and abstract registrar client helpers', function (): void {
    $db = app(DatabaseManager::class);

    $ownTeamId = User::factory()->withPersonalTeam()->create()->ownedTeams()->sole()->id;
    $foreignTeamId = User::factory()->withPersonalTeam()->create()->ownedTeams()->sole()->id;

    expect(CustomerReference::assertBelongsToTeam($db, null, $ownTeamId))->toBeNull();

    $ownCustomerId = DB::table('customers')->insertGetId([
        'team_id' => $ownTeamId,
        'name' => 'Own Customer',
        'email' => 'own@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $foreignCustomerId = DB::table('customers')->insertGetId([
        'team_id' => $foreignTeamId,
        'name' => 'Foreign Customer',
        'email' => 'foreign@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(CustomerReference::assertBelongsToTeam($db, $ownCustomerId, $ownTeamId))->toBe($ownCustomerId)
        ->and(fn () => CustomerReference::assertBelongsToTeam($db, $foreignCustomerId, $ownTeamId))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => CustomerReference::assertBelongsToTeam($db, 999999, $ownTeamId))
        ->toThrow(InvalidArgumentException::class);

    Schema::shouldReceive('hasTable')->with('customers')->once()->andReturn(false);
    expect(fn () => CustomerReference::assertBelongsToTeam($db, $ownCustomerId, $ownTeamId))
        ->toThrow(InvalidArgumentException::class);

    $client = new class(app(HttpFactory::class)) extends AbstractRegistrarClient
    {
        public function callDomainParts(string $domain): array
        {
            return $this->domainParts($domain);
        }

        public function callGet(string $url, array $query = []): array
        {
            return $this->get($url, $query);
        }

        public function callPost(string $url, array $payload = []): array
        {
            return $this->post($url, $payload);
        }

        public function callConfigValue(string $key, ?string $default = null): string
        {
            return $this->configValue($key, $default);
        }

        public function callDateValue(mixed $value): ?Carbon
        {
            return $this->dateValue($value);
        }
    };

    expect($client->callDomainParts('Example.COM.'))->toBe(['example', 'com'])
        ->and(fn () => $client->callDomainParts('localhost'))
        ->toThrow(InvalidArgumentException::class);

    config()->set('domains_test.key', '  secret-val  ');
    expect($client->callConfigValue('domains_test.key'))->toBe('secret-val')
        ->and(fn () => $client->callConfigValue('domains_test.missing'))
        ->toThrow(InvalidArgumentException::class);

    expect($client->callDateValue(null))->toBeNull()
        ->and($client->callDateValue(''))->toBeNull()
        ->and($client->callDateValue('not-a-valid-date-xyz'))->toBeNull()
        ->and($client->callDateValue('2026-01-15'))->toBeInstanceOf(Carbon::class);

    Http::fake([
        'https://registrar.test/json' => Http::response(['status' => 'ok'], 200),
        'https://registrar.test/post' => Http::response(['created' => true], 200),
        'https://registrar.test/fail' => Http::response('error', 500),
        'https://registrar.test/xml-ok' => Http::response('<interface-response><Command>CHECK</Command></interface-response>', 200),
        'https://registrar.test/xml-xxe' => Http::response('<!DOCTYPE foo><interface-response/>', 200),
        'https://registrar.test/xml-bad' => Http::response('<other-root><ok>1</ok></other-root>', 200),
        'https://registrar.test/kv' => Http::response('status=ok&code=200', 200),
        'https://registrar.test/invalid' => Http::response('plain-text-without-equals', 200),
    ]);

    expect($client->callGet('https://registrar.test/json'))->toBe(['status' => 'ok'])
        ->and($client->callPost('https://registrar.test/post', ['a' => 1]))->toBe(['created' => true])
        ->and($client->callGet('https://registrar.test/xml-ok'))->toBe(['Command' => 'CHECK'])
        ->and($client->callGet('https://registrar.test/kv'))->toBe(['status' => 'ok', 'code' => '200'])
        ->and(fn () => $client->callGet('https://registrar.test/fail'))->toThrow(RuntimeException::class)
        ->and(fn () => $client->callGet('https://registrar.test/xml-xxe'))->toThrow(RuntimeException::class)
        ->and(fn () => $client->callGet('https://registrar.test/xml-bad'))->toThrow(RuntimeException::class)
        ->and(fn () => $client->callGet('https://registrar.test/invalid'))->toThrow(RuntimeException::class);
});

it('enforces read and write policies for domains and support records', function (): void {
    $actor = new User();
    $actor->forceFill(['current_team_id' => 10]);

    $ownDomain = new Domain(['team_id' => 10]);
    $foreignDomain = new Domain(['team_id' => 20]);
    $ownContact = new DomainContact(['team_id' => 10]);
    $foreignContact = new DomainContact(['team_id' => 20]);

    Sanctum::actingAs($actor, ['billing.domains.read']);
    expect(Gate::forUser($actor)->allows('viewAny', Domain::class))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('view', $ownDomain))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('view', $foreignDomain))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('create', Domain::class))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('update', $ownDomain))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('delete', $ownDomain))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('viewAny', DomainContact::class))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('view', $ownContact))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('view', $foreignContact))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('create', DomainContact::class))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('update', $ownContact))->toBeFalse();

    Sanctum::actingAs($actor, ['billing.domains.write']);
    expect(Gate::forUser($actor)->allows('create', Domain::class))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('update', $ownDomain))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('delete', $ownDomain))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('update', $foreignDomain))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('delete', $foreignDomain))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('create', DomainContact::class))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('update', $ownContact))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('update', $foreignContact))->toBeFalse();
});
