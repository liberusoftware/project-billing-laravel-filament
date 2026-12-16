<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Orders\Enums\FraudReviewStatus;
use Liberu\Billing\Orders\Enums\OrderStatus;
use Liberu\Billing\Orders\Livewire\Components\OrderList;
use Liberu\Billing\Orders\Livewire\Components\OrderSupport;
use Liberu\Billing\Orders\Livewire\Components\QuoteList;
use Liberu\Billing\Orders\Models\Cart;
use Liberu\Billing\Orders\Models\Order;
use Liberu\Billing\Orders\Models\Quote;
use Livewire\Livewire;

it('manages orders, quotes, and carts through Livewire components', function (): void {
    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    $this->actingAs($user, 'web');
    Sanctum::actingAs($user, ['billing.orders.read', 'billing.orders.write']);

    Livewire::resolveMissingComponent(static fn (string $name): ?string => match ($name) {
        'module-billing-orders::order-list' => OrderList::class,
        'module-billing-orders::order-support' => OrderSupport::class,
        'module-billing-orders::quote-list' => QuoteList::class,
        default => null,
    });

    $orderList = Livewire::test(OrderList::class)
        ->set('showCheckout', true)
        ->set('currency', 'USD')
        ->set('subtotalMinor', 2000)
        ->call('checkout')
        ->assertHasNoErrors()
        ->assertSet('showCheckout', false);

    $order = Order::query()->where('team_id', $user->current_team_id)->sole();

    $orderList->set('fraudStatus', 'cleared')
        ->call('reviewFraud', $order->id)
        ->assertHasNoErrors();

    $orderList->set('selectedOrderId', $order->id)
        ->set('changeReason', 'Extra bandwidth')
        ->set('changeAmountMinor', 400)
        ->call('addChangeOrder', $order->id)
        ->assertHasNoErrors();

    expect($order->fresh()->fraud_status)->toBe(FraudReviewStatus::Cleared)
        ->and($order->fresh()->change_orders)->toHaveCount(1);

    Gate::before(fn () => true);

    expect(fn () => Livewire::test(OrderSupport::class)
        ->set('currency', 'USD')
        ->set('quoteTotalMinor', 1500)
        ->set('quoteItems', '"not-an-array"')
        ->call('createQuote'))->toThrow(InvalidArgumentException::class, 'Order items must be a JSON array.');

    $support = Livewire::test(OrderSupport::class)
        ->set('currency', 'USD')
        ->set('quoteTotalMinor', 1500)
        ->set('quoteItems', json_encode([['sku' => 'LW-Q', 'qty' => 1]]))
        ->call('createQuote')
        ->assertHasNoErrors();

    $quote = Quote::query()->where('team_id', $user->current_team_id)->sole();

    $support->set('currency', 'EUR')
        ->set('cartItems', json_encode([['sku' => 'LW-C', 'qty' => 1]]))
        ->call('createCart')
        ->assertHasNoErrors();

    $cart = Cart::query()->where('team_id', $user->current_team_id)->sole();

    $support->set('selectedCartId', $cart->id)
        ->set('cartSubtotalMinor', 1200)
        ->call('checkoutCart')
        ->assertHasNoErrors();

    expect($cart->fresh()->status)->toBe('checked_out');

    $support->set('selectedOrderId', $order->id)
        ->set('orderStatus', 'completed')
        ->call('transitionOrder')
        ->assertHasNoErrors();

    expect($order->fresh()->status)->toBe(OrderStatus::Completed);

    Livewire::test(QuoteList::class)
        ->set('selectedQuoteId', $quote->id)
        ->set('status', 'accepted')
        ->call('transitionQuote')
        ->assertHasNoErrors()
        ->call('convert')
        ->assertHasNoErrors();

    expect($quote->fresh()->status)->toBe('accepted')
        ->and(Order::query()->where('quote_id', $quote->id)->exists())->toBeTrue();
});
