<?php

declare(strict_types=1);

use Liberu\Billing\Core\Policies\BillingAccountPolicy;

it('authorizes billing account access via write and wildcard token abilities', function (): void {
    $policy = new BillingAccountPolicy();

    $writeTokenUser = new class()
    {
        public function tokenCan(string $ability): bool
        {
            return $ability === 'billing.billing-core.write';
        }
    };

    $wildcardTokenUser = new class()
    {
        public function tokenCan(string $ability): bool
        {
            return $ability === '*';
        }
    };

    $unauthorizedUser = new class()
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
