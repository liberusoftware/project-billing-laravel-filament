<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Orders\Actions\CreateOrder as CreateOrderAction;
use Liberu\Billing\Orders\Enums\FraudReviewStatus;
use Liberu\Billing\Orders\Enums\OrderStatus;
use Liberu\Billing\Orders\Filament\OrdersFilamentPlugin;
use Liberu\Billing\Orders\Filament\Resources\CartResource;
use Liberu\Billing\Orders\Filament\Resources\CartResource\Pages\CreateCart;
use Liberu\Billing\Orders\Filament\Resources\CartResource\Pages\ListCarts;
use Liberu\Billing\Orders\Filament\Resources\OrderResource;
use Liberu\Billing\Orders\Filament\Resources\OrderResource\Pages\CreateOrder;
use Liberu\Billing\Orders\Filament\Resources\OrderResource\Pages\ListOrders;
use Liberu\Billing\Orders\Filament\Resources\QuoteResource;
use Liberu\Billing\Orders\Filament\Resources\QuoteResource\Pages\CreateQuote;
use Liberu\Billing\Orders\Filament\Resources\QuoteResource\Pages\ListQuotes;
use Liberu\Billing\Orders\Models\Cart;
use Liberu\Billing\Orders\Models\Order;
use Liberu\Billing\Orders\Models\Quote;
use Livewire\Livewire;

it('manages orders, quotes, and carts through Filament resources', function (): void {
    $actor = User::factory()->withPersonalTeam()->create();
    $actor->switchTeam($actor->ownedTeams()->sole());
    $this->actingAs($actor, 'web');
    Sanctum::actingAs($actor, ['billing.orders.read', 'billing.orders.write']);

    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    $panel->boot();
    Filament::setTenant(null);
    URL::defaults(['tenant' => $actor->currentTeam->getKey()]);

    $plugin = OrdersFilamentPlugin::make();
    expect($plugin->getId())->toBe('module-billing-orders-filament');
    $plugin->register($panel);
    $plugin->boot($panel);

    Livewire::test(CreateOrder::class)->fillForm([
        'currency' => 'USD',
        'subtotal_minor' => 2500,
        'discount_minor' => 500,
        'tax_minor' => 100,
    ])->call('create')->assertHasNoFormErrors();

    $order = Order::query()->where('team_id', $actor->current_team_id)->sole();

    Livewire::test(ListOrders::class)
        ->assertCanSeeTableRecords([$order])
        ->callTableAction('review_fraud', $order, data: ['fraud_status' => 'cleared'])
        ->callTableAction('change_order', $order, data: ['reason' => 'Upgrade', 'amount_minor' => 300])
        ->callTableAction('transition', $order, data: ['status' => 'completed']);

    expect($order->fresh()->fraud_status)->toBe(FraudReviewStatus::Cleared)
        ->and($order->fresh()->change_orders)->toHaveCount(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed);

    expect(fn () => Livewire::test(CreateQuote::class)->fillForm([
        'currency' => 'USD',
        'total_minor' => 1500,
        'items' => '"not-an-array"',
    ])->call('create'))->toThrow(InvalidArgumentException::class, 'Quote items must be a JSON array.');

    Livewire::test(CreateQuote::class)->fillForm([
        'currency' => 'USD',
        'total_minor' => 1500,
        'items' => json_encode([['sku' => 'Q-1', 'qty' => 1]]),
    ])->call('create')->assertHasNoFormErrors();

    $quote = Quote::query()->where('team_id', $actor->current_team_id)->sole();

    Livewire::test(ListQuotes::class)
        ->assertCanSeeTableRecords([$quote])
        ->callTableAction('transition', $quote, data: ['status' => 'accepted'])
        ->callTableAction('convert', $quote);

    expect($quote->fresh()->status)->toBe('accepted')
        ->and(Order::query()->where('quote_id', $quote->id)->exists())->toBeTrue();

    expect(fn () => Livewire::test(CreateCart::class)->fillForm([
        'currency' => 'EUR',
        'items' => '"not-an-array"',
    ])->call('create'))->toThrow(InvalidArgumentException::class, 'Cart items must be a JSON array.');

    Livewire::test(CreateCart::class)->fillForm([
        'currency' => 'EUR',
        'items' => json_encode([['sku' => 'C-1', 'qty' => 1]]),
    ])->call('create')->assertHasNoFormErrors();

    $cart = Cart::query()->where('team_id', $actor->current_team_id)->sole();

    Gate::before(fn () => true);

    Livewire::test(ListCarts::class)
        ->assertCanSeeTableRecords([$cart])
        ->callTableAction('checkout', $cart, data: ['subtotal_minor' => 1200]);

    expect($cart->fresh()->status)->toBe('checked_out');
    expect(OrderResource::getPages())->toHaveKeys(['index', 'create'])
        ->and(QuoteResource::getPages())->toHaveKeys(['index', 'create'])
        ->and(CartResource::getPages())->toHaveKeys(['index', 'create']);
});

it('scopes Filament order queries to shared records when no current team is active', function (): void {
    $shared = app(CreateOrderAction::class)->execute([
        'currency' => 'USD',
        'subtotal_minor' => 500,
    ]);
    app(CreateOrderAction::class)->execute([
        'team_id' => 999,
        'currency' => 'USD',
        'subtotal_minor' => 500,
    ]);

    $this->actingAs(User::factory()->create(), 'web');

    expect(OrderResource::getEloquentQuery()->pluck('id')->all())->toBe([$shared->id]);
});
