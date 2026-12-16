<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;

it('manages orders, quotes, carts, fraud reviews, and change orders through the orders API', function (): void {
    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    Sanctum::actingAs($user, ['billing.orders.read', 'billing.orders.write']);

    $orderId = $this->postJson(route('billing.orders.orders.store'), [
        'currency' => 'USD',
        'subtotal_minor' => 2500,
        'discount_minor' => 500,
        'tax_minor' => 200,
        'fraud_review_required' => true,
        'agreement' => ['accepted' => true],
        'metadata' => ['channel' => 'api'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-orders')
        ->assertJsonPath('data.attributes.total_minor', 2200)
        ->json('data.id');

    $this->getJson(route('billing.orders.orders.index', ['per_page' => 10]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $orderId)
        ->assertJsonPath('meta.last_page', 1);

    $this->postJson(route('billing.orders.fraud-review', $orderId), [
        'fraud_status' => 'cleared',
    ])->assertOk()
        ->assertJsonPath('data.attributes.fraud_status', 'cleared');

    $this->postJson(route('billing.orders.change-orders.store', $orderId), [
        'reason' => 'Added support package',
        'amount_minor' => 500,
    ])->assertOk()
        ->assertJsonPath('data.attributes.change_orders.0.reason', 'Added support package');

    $quoteId = $this->postJson(route('billing.orders.quotes.store'), [
        'currency' => 'USD',
        'total_minor' => 4000,
        'items' => [['sku' => 'PLAN-PRO', 'qty' => 1]],
        'valid_until' => now()->addWeek()->toIso8601String(),
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-order-quotes')
        ->json('data.id');

    $this->patchJson(route('billing.orders.quotes.lifecycle', ['quote' => $quoteId]), [
        'status' => 'accepted',
    ])->assertOk()
        ->assertJsonPath('data.attributes.status', 'accepted');

    $this->postJson(route('billing.orders.quotes.convert', ['quote' => $quoteId]))
        ->assertCreated()
        ->assertJsonPath('data.type', 'billing-orders');

    $expirableQuoteId = $this->postJson(route('billing.orders.quotes.store'), [
        'currency' => 'USD',
        'total_minor' => 1000,
        'items' => [['sku' => 'PLAN-BASIC', 'qty' => 1]],
        'valid_until' => now()->subDay()->toIso8601String(),
    ])->assertCreated()->json('data.id');

    $this->patchJson(route('billing.orders.quotes.lifecycle', ['quote' => $expirableQuoteId]), [
        'status' => 'sent',
    ])->assertOk();

    Gate::before(fn () => true);

    $this->postJson(route('billing.orders.quotes.expire'))
        ->assertOk()
        ->assertJsonPath('expired', 1);

    $cartId = $this->postJson(route('billing.orders.carts.store'), [
        'currency' => 'EUR',
        'items' => [['sku' => 'ADDON-1', 'qty' => 2]],
        'expires_at' => now()->addHour()->toIso8601String(),
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-order-carts')
        ->json('data.id');

    $this->postJson(route('billing.orders.carts.checkout', $cartId), [
        'subtotal_minor' => 1800,
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-orders')
        ->assertJsonPath('data.attributes.currency', 'EUR');
});
