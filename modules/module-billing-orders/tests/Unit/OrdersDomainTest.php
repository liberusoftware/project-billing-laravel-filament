<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Orders\Actions\AddChangeOrder;
use Liberu\Billing\Orders\Actions\CheckoutCart;
use Liberu\Billing\Orders\Actions\ConvertQuoteToOrder;
use Liberu\Billing\Orders\Actions\CreateCart;
use Liberu\Billing\Orders\Actions\CreateOrder;
use Liberu\Billing\Orders\Actions\CreateQuote;
use Liberu\Billing\Orders\Actions\ExpireQuotes;
use Liberu\Billing\Orders\Actions\ReviewFraud;
use Liberu\Billing\Orders\Actions\TransitionOrder;
use Liberu\Billing\Orders\Actions\TransitionQuote;
use Liberu\Billing\Orders\Enums\FraudReviewStatus;
use Liberu\Billing\Orders\Enums\OrderStatus;
use Liberu\Billing\Orders\Events\CartCheckedOut;
use Liberu\Billing\Orders\Events\CartCreated;
use Liberu\Billing\Orders\Events\OrderChangeAdded;
use Liberu\Billing\Orders\Events\OrderCreated;
use Liberu\Billing\Orders\Events\OrderFraudReviewed;
use Liberu\Billing\Orders\Events\OrderStatusChanged;
use Liberu\Billing\Orders\Events\QuoteCreated;
use Liberu\Billing\Orders\Events\QuoteExpired;
use Liberu\Billing\Orders\Events\QuoteStatusChanged;
use Liberu\Billing\Orders\Models\Cart;
use Liberu\Billing\Orders\Models\Order;
use Liberu\Billing\Orders\Models\Quote;
use Liberu\Billing\Orders\Queries\ListOrders;
use Liberu\Billing\Orders\Support\CustomerReference;

it('creates orders, validates amounts and references, reviews fraud, adds change orders, and transitions statuses', function (): void {
    Event::fake([
        OrderCreated::class,
        OrderFraudReviewed::class,
        OrderChangeAdded::class,
        OrderStatusChanged::class,
    ]);

    expect(fn () => app(CreateOrder::class)->execute([
        'currency' => 'USD',
        'subtotal_minor' => 1000,
        'discount_minor' => 1500,
    ]))->toThrow(InvalidArgumentException::class, 'Order amounts are invalid.');

    expect(fn () => app(CreateOrder::class)->execute([
        'team_id' => 10,
        'currency' => 'USD',
        'subtotal_minor' => 1000,
        'quote_id' => 999999,
    ]))->toThrow(InvalidArgumentException::class, 'Order quote reference is invalid.');

    $quote = app(CreateQuote::class)->execute([
        'team_id' => 10,
        'currency' => 'usd',
        'total_minor' => 2500,
        'items' => [['sku' => 'PRO', 'qty' => 1]],
    ]);

    $order = app(CreateOrder::class)->execute([
        'team_id' => 10,
        'quote_id' => $quote->id,
        'currency' => 'usd',
        'subtotal_minor' => 2500,
        'discount_minor' => 500,
        'tax_minor' => 200,
        'fraud_review_required' => true,
        'agreement' => ['version' => 'v1'],
        'metadata' => ['source' => 'web'],
    ]);

    expect($order->total_minor)->toBe(2200)
        ->and($order->status)->toBe(OrderStatus::PendingReview)
        ->and($order->fraud_status)->toBe(FraudReviewStatus::Pending);

    $reviewed = app(ReviewFraud::class)->execute($order, FraudReviewStatus::Blocked);
    expect($reviewed->fraud_status)->toBe(FraudReviewStatus::Blocked);

    expect(fn () => app(TransitionOrder::class)->execute($reviewed, OrderStatus::Approved))
        ->toThrow(LogicException::class, 'Blocked orders cannot be approved.');

    // Exercise post-lock blocked check with a stale in-memory model.
    $staleBlocked = $reviewed->replicate();
    $staleBlocked->id = $reviewed->id;
    $staleBlocked->exists = true;
    $staleBlocked->fraud_status = FraudReviewStatus::Pending;
    expect(fn () => app(TransitionOrder::class)->execute($staleBlocked, OrderStatus::Approved))
        ->toThrow(LogicException::class, 'Blocked orders cannot be approved.');

    $cleared = app(ReviewFraud::class)->execute($reviewed, FraudReviewStatus::Cleared);
    $approved = app(TransitionOrder::class)->execute($cleared, OrderStatus::Approved);
    expect($approved->status)->toBe(OrderStatus::Approved);

    expect(fn () => app(AddChangeOrder::class)->execute($approved, ['reason' => '   ']))
        ->toThrow(InvalidArgumentException::class, 'A change order reason is required.');

    $changed = app(AddChangeOrder::class)->execute($approved, ['reason' => 'Add seats', 'amount_minor' => 500]);
    expect($changed->change_orders)->toHaveCount(1);

    $completed = app(TransitionOrder::class)->execute($changed, OrderStatus::Completed, FraudReviewStatus::Cleared);
    expect($completed->status)->toBe(OrderStatus::Completed);

    expect(fn () => app(TransitionOrder::class)->execute($completed, OrderStatus::Cancelled))
        ->toThrow(LogicException::class, 'Terminal orders cannot transition.');

    // Exercise post-lock terminal check with a stale in-memory model.
    $staleCompleted = $completed->replicate();
    $staleCompleted->id = $completed->id;
    $staleCompleted->exists = true;
    $staleCompleted->status = OrderStatus::Approved;
    expect(fn () => app(TransitionOrder::class)->execute($staleCompleted, OrderStatus::Cancelled))
        ->toThrow(LogicException::class, 'Terminal orders cannot transition.');

    expect(fn () => app(ReviewFraud::class)->execute($completed, FraudReviewStatus::Blocked))
        ->toThrow(LogicException::class, 'Terminal orders cannot receive fraud reviews.');

    Event::assertDispatched(OrderCreated::class);
    Event::assertDispatched(OrderFraudReviewed::class, 2);
    Event::assertDispatched(OrderChangeAdded::class);
    Event::assertDispatched(OrderStatusChanged::class, 2);
});

it('manages carts and quotes through creation, checkout, lifecycle transitions, conversion, and expiration', function (): void {
    Event::fake([
        CartCreated::class,
        CartCheckedOut::class,
        QuoteCreated::class,
        QuoteStatusChanged::class,
        QuoteExpired::class,
        OrderCreated::class,
    ]);

    expect(fn () => app(CreateCart::class)->execute(['currency' => 'USD', 'items' => []]))
        ->toThrow(InvalidArgumentException::class, 'A cart must contain items.');

    $cart = app(CreateCart::class)->execute([
        'team_id' => 10,
        'currency' => 'eur',
        'items' => [['sku' => 'HOST-1', 'qty' => 1]],
        'expires_at' => now()->addHour(),
    ]);
    expect($cart->currency)->toBe('EUR')->and($cart->status)->toBe('open');

    $staleCart = $cart->replicate();
    $staleCart->id = $cart->id;
    $staleCart->exists = true;

    $cartOrder = app(CheckoutCart::class)->execute($cart, ['subtotal_minor' => 1500]);
    expect($cartOrder->currency)->toBe('EUR')
        ->and($cart->fresh()->status)->toBe('checked_out');

    expect(fn () => app(CheckoutCart::class)->execute($cart->fresh(), ['subtotal_minor' => 1500]))
        ->toThrow(LogicException::class, 'Only open, non-expired carts can be checked out.');

    // Exercise post-lock check with a stale in-memory open cart.
    expect(fn () => app(CheckoutCart::class)->execute($staleCart, ['subtotal_minor' => 1500]))
        ->toThrow(LogicException::class, 'Only open, non-expired carts can be checked out.');

    expect(fn () => app(CreateQuote::class)->execute(['currency' => 'USD', 'total_minor' => -1, 'items' => [['sku' => 'A']]]))
        ->toThrow(InvalidArgumentException::class, 'Quote total and items are invalid.');

    $quote = app(CreateQuote::class)->execute([
        'team_id' => 10,
        'currency' => 'usd',
        'total_minor' => 3000,
        'items' => [['sku' => 'PLAN-1', 'qty' => 1]],
    ]);

    expect(fn () => app(TransitionQuote::class)->execute($quote, 'invalid'))
        ->toThrow(InvalidArgumentException::class, 'Quote status is invalid.');

    expect(fn () => app(ConvertQuoteToOrder::class)->execute($quote))
        ->toThrow(LogicException::class, 'Only accepted quotes can be converted to orders.');

    $quote = app(TransitionQuote::class)->execute($quote, 'draft');
    $quote = app(TransitionQuote::class)->execute($quote, 'sent');
    $quote = app(TransitionQuote::class)->execute($quote, 'viewed');
    $quote = app(TransitionQuote::class)->execute($quote, 'accepted');

    expect($quote->sent_at)->not->toBeNull()
        ->and($quote->viewed_at)->not->toBeNull()
        ->and($quote->accepted_at)->not->toBeNull();

    expect(fn () => app(TransitionQuote::class)->execute($quote, 'declined'))
        ->toThrow(LogicException::class, 'A terminal quote cannot transition.');

    $convertedOrder = app(ConvertQuoteToOrder::class)->execute($quote);
    $convertedAgain = app(ConvertQuoteToOrder::class)->execute($quote);
    expect($convertedAgain->id)->toBe($convertedOrder->id);

    $declinedQuote = app(CreateQuote::class)->execute([
        'team_id' => 10,
        'currency' => 'usd',
        'total_minor' => 1000,
        'items' => [['sku' => 'PLAN-2']],
    ]);
    $declinedQuote = app(TransitionQuote::class)->execute($declinedQuote, 'declined');
    expect($declinedQuote->declined_at)->not->toBeNull();

    $manualExpired = app(CreateQuote::class)->execute([
        'team_id' => 10,
        'currency' => 'usd',
        'total_minor' => 1000,
        'items' => [['sku' => 'PLAN-3']],
    ]);
    $manualExpired = app(TransitionQuote::class)->execute($manualExpired, 'expired');
    expect($manualExpired->expired_at)->not->toBeNull();

    $expirableQuote = app(CreateQuote::class)->execute([
        'team_id' => 10,
        'currency' => 'usd',
        'total_minor' => 1000,
        'items' => [['sku' => 'PLAN-4']],
        'valid_until' => now()->subDay(),
    ]);
    app(TransitionQuote::class)->execute($expirableQuote, 'sent');

    expect(app(ExpireQuotes::class)->execute(10))->toBe(1)
        ->and($expirableQuote->fresh()->status)->toBe('expired');

    Event::assertDispatched(CartCreated::class);
    Event::assertDispatched(CartCheckedOut::class);
    Event::assertDispatched(QuoteCreated::class, 4);
    Event::assertDispatched(QuoteStatusChanged::class, 7);
    Event::assertDispatched(QuoteExpired::class, 1);
    Event::assertDispatched(OrderCreated::class, 2);
});

it('validates customer references, lists team-scoped orders, and enforces order and quote policies', function (): void {
    $database = app(DatabaseManager::class);

    expect(CustomerReference::assertBelongsToTeam($database, null, 10))->toBeNull();

    if (Schema::hasTable('customers')) {
        $teamOwner = User::factory()->withPersonalTeam()->create();
        $teamId = $teamOwner->ownedTeams()->sole()->id;

        $customerColumns = ['name' => 'Acme Corp', 'email' => 'acme@example.com', 'created_at' => now(), 'updated_at' => now()];
        if (Schema::hasColumn('customers', 'team_id')) {
            $customerColumns['team_id'] = $teamId;
        }
        $customerId = DB::table('customers')->insertGetId($customerColumns);

        expect(CustomerReference::assertBelongsToTeam($database, $customerId, $teamId))->toBe($customerId);
        expect(fn () => CustomerReference::assertBelongsToTeam($database, 999999, $teamId))
            ->toThrow(InvalidArgumentException::class, 'Customer reference is invalid.');

        if (Schema::hasColumn('customers', 'team_id')) {
            expect(fn () => CustomerReference::assertBelongsToTeam($database, $customerId, $teamId + 1))
                ->toThrow(InvalidArgumentException::class, 'Customer reference is invalid.');
        }
    }

    Schema::partialMock()->shouldReceive('hasTable')->with('customers')->once()->andReturn(false);
    expect(fn () => CustomerReference::assertBelongsToTeam($database, 1, 10))
        ->toThrow(InvalidArgumentException::class, 'Customer reference is invalid.');

    $sharedOrder = app(CreateOrder::class)->execute(['currency' => 'USD', 'subtotal_minor' => 100]);
    $ownOrder = app(CreateOrder::class)->execute(['team_id' => 10, 'currency' => 'USD', 'subtotal_minor' => 200]);
    app(CreateOrder::class)->execute(['team_id' => 20, 'currency' => 'USD', 'subtotal_minor' => 300]);

    expect(app(ListOrders::class)->execute(null)->pluck('id')->all())->toBe([$sharedOrder->id])
        ->and(app(ListOrders::class)->execute(10)->pluck('id')->all())->toContain($ownOrder->id, $sharedOrder->id)
        ->and(app(ListOrders::class)->execute(10)->total())->toBe(2);

    $actor = new User();
    $actor->forceFill(['current_team_id' => 10]);

    $foreignOrder = new Order(['team_id' => 20]);
    $ownQuote = new Quote(['team_id' => 10]);
    $foreignQuote = new Quote(['team_id' => 20]);

    Sanctum::actingAs($actor, ['billing.orders.read']);

    expect(Gate::allows('viewAny', Order::class))->toBeTrue()
        ->and(Gate::allows('view', $ownOrder))->toBeTrue()
        ->and(Gate::denies('view', $foreignOrder))->toBeTrue()
        ->and(Gate::allows('create', Order::class))->toBeTrue()
        ->and(Gate::denies('update', $ownOrder))->toBeTrue()
        ->and(Gate::allows('viewAny', Quote::class))->toBeTrue()
        ->and(Gate::allows('view', $ownQuote))->toBeTrue()
        ->and(Gate::denies('view', $foreignQuote))->toBeTrue()
        ->and(Gate::denies('create', Quote::class))->toBeTrue()
        ->and(Gate::denies('update', $ownQuote))->toBeTrue();

    Sanctum::actingAs($actor, ['billing.orders.write']);

    expect(Gate::allows('update', $ownOrder))->toBeTrue()
        ->and(Gate::denies('update', $foreignOrder))->toBeTrue()
        ->and(Gate::allows('create', Quote::class))->toBeTrue()
        ->and(Gate::allows('update', $ownQuote))->toBeTrue()
        ->and(Gate::denies('update', $foreignQuote))->toBeTrue();
});
