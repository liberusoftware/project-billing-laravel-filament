<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Invoicing\Actions\AddInvoiceLine;
use Liberu\Billing\Invoicing\Actions\ApplyInvoiceAdjustment;
use Liberu\Billing\Invoicing\Actions\ApplyInvoiceLateFee;
use Liberu\Billing\Invoicing\Actions\CreateInvoice;
use Liberu\Billing\Invoicing\Actions\CreateInvoiceSchedule;
use Liberu\Billing\Invoicing\Actions\CreateInvoiceSupport;
use Liberu\Billing\Invoicing\Actions\CreatePaymentPlan;
use Liberu\Billing\Invoicing\Actions\DeliverInvoice;
use Liberu\Billing\Invoicing\Actions\FinalizeInvoice;
use Liberu\Billing\Invoicing\Actions\GenerateInvoiceDocument;
use Liberu\Billing\Invoicing\Actions\RunInvoiceSchedule;
use Liberu\Billing\Invoicing\Actions\RunPaymentPlan;
use Liberu\Billing\Invoicing\Enums\InvoiceStatus;
use Liberu\Billing\Invoicing\Events\InvoiceAdjusted;
use Liberu\Billing\Invoicing\Events\InvoiceCreated;
use Liberu\Billing\Invoicing\Events\InvoiceDelivered;
use Liberu\Billing\Invoicing\Events\InvoiceDocumentGenerated;
use Liberu\Billing\Invoicing\Events\InvoiceFinalized;
use Liberu\Billing\Invoicing\Events\InvoiceLateFeeApplied;
use Liberu\Billing\Invoicing\Events\InvoiceLineAdded;
use Liberu\Billing\Invoicing\Events\InvoiceScheduleCreated;
use Liberu\Billing\Invoicing\Events\InvoiceScheduleRun;
use Liberu\Billing\Invoicing\Events\InvoiceSupportCreated;
use Liberu\Billing\Invoicing\Events\PaymentPlanCreated;
use Liberu\Billing\Invoicing\Events\PaymentPlanInstallmentGenerated;
use Liberu\Billing\Invoicing\Models\Invoice;
use Liberu\Billing\Invoicing\Models\InvoiceSchedule;
use Liberu\Billing\Invoicing\Models\InvoiceSupport;
use Liberu\Billing\Invoicing\Queries\ListInvoices;
use Liberu\Billing\Invoicing\Support\CustomerReference;

it('manages the full invoice lifecycle, adjustments, late fees, documents, delivery, and support records', function (): void {
    Event::fake([
        InvoiceCreated::class,
        InvoiceLineAdded::class,
        InvoiceFinalized::class,
        InvoiceAdjusted::class,
        InvoiceLateFeeApplied::class,
        InvoiceDocumentGenerated::class,
        InvoiceDelivered::class,
        InvoiceSupportCreated::class,
    ]);

    expect(fn () => app(CreateInvoice::class)->execute(['currency' => 'US']))
        ->toThrow(InvalidArgumentException::class, 'Invoice currency is invalid.');

    $invoice = app(CreateInvoice::class)->execute([
        'team_id' => 10,
        'number' => 'INV-1001',
        'currency' => 'usd',
        'due_at' => CarbonImmutable::now()->subDays(5),
    ]);

    expect($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->currency)->toBe('USD');

    expect(fn () => app(AddInvoiceLine::class)->execute($invoice, '', 1, 100))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => app(FinalizeInvoice::class)->execute($invoice))
        ->toThrow(LogicException::class, 'Only non-empty draft invoices can be finalized.');

    $line = app(AddInvoiceLine::class)->execute($invoice, 'Hosting Plan', 2, 1000, 10.0);
    expect($line->amount_minor)->toBe(2000)
        ->and($invoice->refresh()->subtotal_minor)->toBe(2000)
        ->and($invoice->tax_minor)->toBe(200)
        ->and($invoice->total_minor)->toBe(2200)
        ->and($invoice->lines()->count())->toBe(1);

    // Stale draft model hits lockForUpdate guard in AddInvoiceLine and FinalizeInvoice
    $staleInvoice = clone $invoice;
    Invoice::query()->whereKey($invoice->getKey())->update(['status' => InvoiceStatus::Finalized]);

    expect(fn () => app(AddInvoiceLine::class)->execute($staleInvoice, 'Stale Line', 1, 500))
        ->toThrow(LogicException::class, 'Only draft invoices can be changed.');

    expect(fn () => app(FinalizeInvoice::class)->execute($staleInvoice))
        ->toThrow(LogicException::class, 'Only non-empty draft invoices can be finalized.');

    Invoice::query()->whereKey($invoice->getKey())->update(['status' => InvoiceStatus::Draft]);
    $invoice->refresh();

    expect(fn () => app(GenerateInvoiceDocument::class)->execute($invoice))
        ->toThrow(LogicException::class, 'Only finalized invoices can produce documents.');

    expect(fn () => app(DeliverInvoice::class)->execute($invoice, 'not-an-email'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => app(DeliverInvoice::class)->execute($invoice, 'billing@example.test'))
        ->toThrow(LogicException::class, 'Only finalized invoices can be delivered.');

    expect(fn () => app(ApplyInvoiceLateFee::class)->execute($invoice, 0))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => app(ApplyInvoiceLateFee::class)->execute($invoice, 250))
        ->toThrow(LogicException::class, 'Only overdue finalized invoices can receive a late fee.');

    $finalized = app(FinalizeInvoice::class)->execute($invoice);
    expect($finalized->status)->toBe(InvoiceStatus::Finalized)
        ->and($finalized->finalized_at)->not->toBeNull();

    // Adjustments
    expect(fn () => app(ApplyInvoiceAdjustment::class)->execute($finalized, 0, 'Zero'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => app(ApplyInvoiceAdjustment::class)->execute($finalized, -999999, 'Too big', 'credit'))
        ->toThrow(LogicException::class);

    $adjusted = app(ApplyInvoiceAdjustment::class)->execute($finalized, 300, 'Add-on fee', 'adjustment');
    expect($adjusted->total_minor)->toBe(2500);

    $credited = app(ApplyInvoiceAdjustment::class)->execute($adjusted, -500, 'Loyalty credit', 'credit');
    expect($credited->total_minor)->toBe(2000);

    // Late fee + same-day idempotency
    $now = CarbonImmutable::now();
    $withLateFee = app(ApplyInvoiceLateFee::class)->execute($credited, 150, $now);
    expect($withLateFee->total_minor)->toBe(2150);

    $sameDayLateFee = app(ApplyInvoiceLateFee::class)->execute($withLateFee, 150, $now);
    expect($sameDayLateFee->total_minor)->toBe(2150);

    // Document generation (HTML & PDF)
    $htmlDoc = app(GenerateInvoiceDocument::class)->execute($withLateFee, 'html');
    expect($htmlDoc->type)->toBe('html')
        ->and($htmlDoc->payload['content_type'])->toBe('text/html');

    $pdfDoc = app(GenerateInvoiceDocument::class)->execute($withLateFee, 'pdf');
    expect($pdfDoc->type)->toBe('pdf')
        ->and($pdfDoc->payload['content_type'])->toBe('application/pdf')
        ->and($pdfDoc->payload['content_base64'])->not->toBeEmpty();

    // Delivery
    $delivery = app(DeliverInvoice::class)->execute($withLateFee, 'BILLING@EXAMPLE.TEST', $pdfDoc->getKey());
    expect($delivery->destination)->toBe('billing@example.test')
        ->and($delivery->status)->toBe('delivered');

    // Invoice support
    expect(fn () => app(CreateInvoiceSupport::class)->execute(999, ['invoice_id' => $withLateFee->getKey(), 'type' => 'tax']))
        ->toThrow(InvalidArgumentException::class);

    $taxSupport = app(CreateInvoiceSupport::class)->execute(10, [
        'invoice_id' => $withLateFee->getKey(),
        'type' => 'tax',
        'amount_minor' => 100,
        'currency' => 'USD',
    ]);
    $pdfSupport = app(CreateInvoiceSupport::class)->execute(10, [
        'invoice_id' => $withLateFee->getKey(),
        'type' => 'pdf',
    ]);

    expect($taxSupport->status)->toBe('applied')
        ->and($pdfSupport->status)->toBe('pending')
        ->and($withLateFee->supports()->count())->toBeGreaterThanOrEqual(6);

    // ListInvoices query
    expect(app(ListInvoices::class)->execute(10, 10)->total())->toBe(1)
        ->and(app(ListInvoices::class)->execute(null)->total())->toBe(0);

    Event::assertDispatched(InvoiceCreated::class);
    Event::assertDispatched(InvoiceLineAdded::class);
    Event::assertDispatched(InvoiceFinalized::class);
    Event::assertDispatched(InvoiceAdjusted::class, 2);
    Event::assertDispatched(InvoiceLateFeeApplied::class, 1);
    Event::assertDispatched(InvoiceDocumentGenerated::class, 2);
    Event::assertDispatched(InvoiceDelivered::class);
    Event::assertDispatched(InvoiceSupportCreated::class, 2);
});

it('creates and runs invoice schedules across all frequencies and error cases', function (): void {
    Event::fake([
        InvoiceScheduleCreated::class,
        InvoiceScheduleRun::class,
    ]);

    expect(fn () => app(CreateInvoiceSchedule::class)->execute(['frequency' => 'hourly']))
        ->toThrow(InvalidArgumentException::class, 'Invoice schedule frequency is invalid.');

    expect(fn () => app(CreateInvoiceSchedule::class)->execute(['frequency' => 'monthly', 'metadata' => 'bad']))
        ->toThrow(InvalidArgumentException::class, 'Invoice schedule metadata must be an array.');

    $inactive = app(CreateInvoiceSchedule::class)->execute([
        'team_id' => 10,
        'frequency' => 'daily',
        'active' => false,
        'next_run_at' => now()->subHour(),
    ]);
    expect(fn () => app(RunInvoiceSchedule::class)->execute($inactive))
        ->toThrow(LogicException::class, 'Inactive invoice schedules cannot be run.');

    $future = app(CreateInvoiceSchedule::class)->execute([
        'team_id' => 10,
        'frequency' => 'weekly',
        'active' => true,
        'next_run_at' => now()->addDay(),
    ]);
    expect(fn () => app(RunInvoiceSchedule::class)->execute($future))
        ->toThrow(LogicException::class, 'Invoice schedule is not due yet.');

    $badLines = app(CreateInvoiceSchedule::class)->execute([
        'team_id' => 10,
        'frequency' => 'daily',
        'active' => true,
        'next_run_at' => now()->subMinute(),
        'metadata' => ['lines' => ['not-an-array']],
    ]);
    expect(fn () => app(RunInvoiceSchedule::class)->execute($badLines))
        ->toThrow(InvalidArgumentException::class, 'Invoice schedule lines must be arrays.');

    foreach (['daily', 'weekly', 'monthly', 'yearly'] as $frequency) {
        $schedule = app(CreateInvoiceSchedule::class)->execute([
            'team_id' => 10,
            'frequency' => $frequency,
            'active' => true,
            'next_run_at' => now()->subMinute(),
            'metadata' => [
                'currency' => 'USD',
                'lines' => [
                    ['description' => "Recurring {$frequency}", 'quantity' => 1, 'unit_amount_minor' => 1500, 'tax_rate' => 0],
                ],
            ],
        ]);

        $invoice = app(RunInvoiceSchedule::class)->execute($schedule);
        expect($invoice->status)->toBe(InvoiceStatus::Finalized)
            ->and($invoice->total_minor)->toBe(1500);
    }

    $invalidFreq = app(CreateInvoiceSchedule::class)->execute([
        'team_id' => 10,
        'frequency' => 'daily',
        'active' => true,
        'next_run_at' => now()->subMinute(),
    ]);
    InvoiceSchedule::query()->whereKey($invalidFreq->getKey())->update(['frequency' => 'bogus']);
    expect(fn () => app(RunInvoiceSchedule::class)->execute($invalidFreq))
        ->toThrow(LogicException::class, 'Invoice schedule frequency is invalid.');

    Event::assertDispatched(InvoiceScheduleCreated::class, 8);
    Event::assertDispatched(InvoiceScheduleRun::class, 4);
});

it('creates and runs payment plans across frequencies with remainder handling', function (): void {
    Event::fake([
        PaymentPlanCreated::class,
        PaymentPlanInstallmentGenerated::class,
    ]);

    $draft = app(CreateInvoice::class)->execute(['team_id' => 10, 'number' => 'INV-PP', 'currency' => 'USD']);
    expect(fn () => app(CreatePaymentPlan::class)->execute($draft, 2))
        ->toThrow(InvalidArgumentException::class, 'Payment plan details are invalid.');

    app(AddInvoiceLine::class)->execute($draft, 'Tiny Fee', 1, 1);
    $tinyFinalized = app(FinalizeInvoice::class)->execute($draft);
    expect(fn () => app(CreatePaymentPlan::class)->execute($tinyFinalized, 5))
        ->toThrow(InvalidArgumentException::class, 'Payment plan installment amount is invalid.');

    $invoice1 = app(CreateInvoice::class)->execute(['team_id' => 10, 'number' => 'INV-2001', 'currency' => 'USD']);
    app(AddInvoiceLine::class)->execute($invoice1, 'Annual License', 1, 1001);
    $finalized1 = app(FinalizeInvoice::class)->execute($invoice1);

    $invoice2 = app(CreateInvoice::class)->execute(['team_id' => 10, 'number' => 'INV-2002', 'currency' => 'USD']);
    app(AddInvoiceLine::class)->execute($invoice2, 'Annual License 2', 1, 1000);
    $finalized2 = app(FinalizeInvoice::class)->execute($invoice2);

    $invoice3 = app(CreateInvoice::class)->execute(['team_id' => 10, 'number' => 'INV-2003', 'currency' => 'USD']);
    app(AddInvoiceLine::class)->execute($invoice3, 'Annual License 3', 1, 1000);
    $finalized3 = app(FinalizeInvoice::class)->execute($invoice3);

    $start = CarbonImmutable::now()->subMonths(6);
    $weeklyPlan = app(CreatePaymentPlan::class)->execute($finalized1, 2, 'weekly', $start);
    $monthlyPlan = app(CreatePaymentPlan::class)->execute($finalized2, 2, 'monthly', $start);
    $quarterlyPlan = app(CreatePaymentPlan::class)->execute($finalized3, 2, 'quarterly', $start);

    expect($weeklyPlan->invoice->getKey())->toBe($finalized1->getKey())
        ->and($weeklyPlan->installment_amount_minor)->toBe(500)
        ->and($weeklyPlan->metadata['remainder_minor'])->toBe(1);

    // Not due yet
    $futurePlan = app(CreatePaymentPlan::class)->execute($finalized1, 2, 'monthly', CarbonImmutable::now()->addMonth());
    expect(fn () => app(RunPaymentPlan::class)->execute($futurePlan))
        ->toThrow(LogicException::class, 'Payment plan installment is not due yet.');

    // Run weekly plan to completion (verifies remainder on final installment)
    $inst1 = app(RunPaymentPlan::class)->execute($weeklyPlan, CarbonImmutable::now());
    expect($inst1->total_minor)->toBe(500)
        ->and($weeklyPlan->refresh()->status)->toBe('active');

    $inst2 = app(RunPaymentPlan::class)->execute($weeklyPlan, CarbonImmutable::now());
    expect($inst2->total_minor)->toBe(501)
        ->and($weeklyPlan->refresh()->status)->toBe('completed');

    expect(fn () => app(RunPaymentPlan::class)->execute($weeklyPlan, CarbonImmutable::now()))
        ->toThrow(LogicException::class, 'Payment plan is not active.');

    // Run one installment on monthly and quarterly plans to cover match arms
    $monthlyInst = app(RunPaymentPlan::class)->execute($monthlyPlan, CarbonImmutable::now());
    $quarterlyInst = app(RunPaymentPlan::class)->execute($quarterlyPlan, CarbonImmutable::now());

    expect($monthlyInst->status)->toBe(InvoiceStatus::Finalized)
        ->and($quarterlyInst->status)->toBe(InvoiceStatus::Finalized);

    Event::assertDispatched(PaymentPlanCreated::class, 4);
    Event::assertDispatched(PaymentPlanInstallmentGenerated::class, 4);
});

it('validates customer references against the customers table and team ownership', function (): void {
    $database = app(DatabaseManager::class);

    expect(CustomerReference::assertBelongsToTeam($database, null, 10))->toBeNull();

    $customerId = DB::table('customers')->insertGetId([
        'name' => 'Invoicing Customer',
        'email' => 'invoicing-customer@example.test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(CustomerReference::assertBelongsToTeam($database, $customerId, 10))->toBe($customerId);

    expect(fn () => CustomerReference::assertBelongsToTeam($database, 999999, 10))
        ->toThrow(InvalidArgumentException::class, 'Customer reference is invalid.');

    Schema::shouldReceive('hasTable')->once()->with('customers')->andReturn(false);

    try {
        expect(fn () => CustomerReference::assertBelongsToTeam($database, $customerId, 10))
            ->toThrow(InvalidArgumentException::class, 'Customer reference is invalid.');
    } finally {
        Schema::clearResolvedInstances();
    }
});

it('enforces read and write policies for invoices, schedules, and support records', function (): void {
    $actor = new User();
    $actor->forceFill(['current_team_id' => 10]);

    $ownInvoice = new Invoice(['team_id' => 10]);
    $foreignInvoice = new Invoice(['team_id' => 20]);
    $ownSchedule = new InvoiceSchedule(['team_id' => 10]);
    $foreignSchedule = new InvoiceSchedule(['team_id' => 20]);
    $ownSupport = new InvoiceSupport(['team_id' => 10]);
    $foreignSupport = new InvoiceSupport(['team_id' => 20]);

    Sanctum::actingAs($actor, ['billing.invoicing.read']);

    expect(Gate::allows('viewAny', Invoice::class))->toBeTrue()
        ->and(Gate::allows('view', $ownInvoice))->toBeTrue()
        ->and(Gate::denies('view', $foreignInvoice))->toBeTrue()
        ->and(Gate::denies('create', Invoice::class))->toBeTrue()
        ->and(Gate::denies('update', $ownInvoice))->toBeTrue()
        ->and(Gate::allows('viewAny', InvoiceSchedule::class))->toBeTrue()
        ->and(Gate::allows('view', $ownSchedule))->toBeTrue()
        ->and(Gate::denies('view', $foreignSchedule))->toBeTrue()
        ->and(Gate::denies('create', InvoiceSchedule::class))->toBeTrue()
        ->and(Gate::denies('update', $ownSchedule))->toBeTrue()
        ->and(Gate::allows('viewAny', InvoiceSupport::class))->toBeTrue()
        ->and(Gate::allows('view', $ownSupport))->toBeTrue()
        ->and(Gate::denies('view', $foreignSupport))->toBeTrue()
        ->and(Gate::denies('create', InvoiceSupport::class))->toBeTrue();

    Sanctum::actingAs($actor, ['billing.invoicing.write']);

    expect(Gate::allows('create', Invoice::class))->toBeTrue()
        ->and(Gate::allows('update', $ownInvoice))->toBeTrue()
        ->and(Gate::denies('update', $foreignInvoice))->toBeTrue()
        ->and(Gate::allows('create', InvoiceSchedule::class))->toBeTrue()
        ->and(Gate::allows('update', $ownSchedule))->toBeTrue()
        ->and(Gate::denies('update', $foreignSchedule))->toBeTrue()
        ->and(Gate::allows('create', InvoiceSupport::class))->toBeTrue();
});
