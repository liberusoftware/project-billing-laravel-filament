<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Liberu\Billing\Core\Enums\BillingAccountStatus;
use Liberu\Billing\Core\Policies\BillingAccountPolicy;
use Liberu\Billing\Core\ValueObjects\BillingAmount;
use Liberu\Billing\Core\ValueObjects\BillingPeriod;

it('calculates a monthly period inclusively', function (): void {
    $period = BillingPeriod::monthly(CarbonImmutable::parse('2026-08-01 00:00:00'));

    expect($period->endsAt->toDateTimeString())->toBe('2026-08-31 23:59:59')
        ->and($period->contains(CarbonImmutable::parse('2026-08-31 23:59:59')))->toBeTrue();
});

it('adds amounts without floating point arithmetic', function (): void {
    $total = (new BillingAmount(1999, 'USD'))->add(new BillingAmount(1, 'USD'));

    expect($total->minorUnits)->toBe(2000);
});

it('rejects mixed currencies', function (): void {
    expect(fn () => (new BillingAmount(100, 'USD'))->add(new BillingAmount(100, 'EUR')))
        ->toThrow(InvalidArgumentException::class);
});

it('defines explicit account lifecycle states', function (): void {
    expect(BillingAccountStatus::cases())->toHaveCount(3)
        ->and(BillingAccountStatus::Active->value)->toBe('active');
});

it('subtracts amounts in integer minor units', function (): void {
    expect((new BillingAmount(2000, 'USD'))->subtract(new BillingAmount(1999, 'USD'))->minorUnits)->toBe(1);
});

it('rejects invalid or unnormalized currency codes', function (string $code, string $message): void {
    expect(fn () => new BillingAmount(1, $code))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['US', 'Currency must be a three-letter ISO code.'],
    ['usd', 'Currency must be normalized to uppercase.'],
]);

it('rejects a billing period that ends before it starts', function (): void {
    $start = CarbonImmutable::parse('2026-08-01');

    expect(fn () => new BillingPeriod($start, $start->subSecond()))->toThrow(InvalidArgumentException::class);
});

it('authorizes billing account access via write and wildcard token abilities', function (): void {
    $policy = new BillingAccountPolicy;

    $writeTokenUser = new class
    {
        public function tokenCan(string $ability): bool
        {
            return $ability === 'billing.billing-core.write';
        }
    };

    $wildcardTokenUser = new class
    {
        public function tokenCan(string $ability): bool
        {
            return $ability === '*';
        }
    };

    $unauthorizedUser = new class
    {
        public function tokenCan(string $ability): bool
        {
            return false;
        }
    };

    expect($policy->viewAny($writeTokenUser))->toBeTrue()
        ->and($policy->viewAny($wildcardTokenUser))->toBeTrue()
        ->and($policy->viewAny($unauthorizedUser))->toBeFalse();
});
