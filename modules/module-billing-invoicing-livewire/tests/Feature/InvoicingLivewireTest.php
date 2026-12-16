<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Invoicing\Actions\AddInvoiceLine;
use Liberu\Billing\Invoicing\Enums\InvoiceStatus;
use Liberu\Billing\Invoicing\Livewire\Components\InvoiceList;
use Liberu\Billing\Invoicing\Livewire\Components\InvoiceSchedules;
use Liberu\Billing\Invoicing\Livewire\Components\InvoiceSupportList;
use Liberu\Billing\Invoicing\Livewire\Components\PaymentPlans;
use Liberu\Billing\Invoicing\Livewire\InvoicingLivewireServiceProvider;
use Liberu\Billing\Invoicing\Models\Invoice;
use Liberu\Billing\Invoicing\Models\InvoiceSchedule;
use Liberu\Billing\Invoicing\Models\InvoiceSupport;
use Liberu\Billing\Invoicing\Models\PaymentPlan;
use Livewire\Livewire;

beforeEach(function (): void {
    (new InvoicingLivewireServiceProvider(app()))->boot();
    Livewire::resolveMissingComponent(static fn (string $name): ?string => match ($name) {
        'module-billing-invoicing::invoice-list' => InvoiceList::class,
        'module-billing-invoicing::schedules' => InvoiceSchedules::class,
        'module-billing-invoicing::support-list' => InvoiceSupportList::class,
        'module-billing-invoicing::payment-plans' => PaymentPlans::class,
        default => null,
    });
});

it('manages invoices, schedules, support records, and payment plans via Livewire components', function (): void {
    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    $this->actingAs($user, 'web');
    Sanctum::actingAs($user, ['billing.invoicing.read', 'billing.invoicing.write']);

    $invoiceList = Livewire::test(InvoiceList::class)
        ->set('showCreate', true)
        ->set('currency', 'USD')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('showCreate', false);

    $invoice = Invoice::query()->where('team_id', $user->current_team_id)->sole();
    $invoice->update(['due_at' => CarbonImmutable::now()->subDays(2)]);

    Livewire::test(InvoiceSupportList::class)
        ->set('selectedInvoiceId', $invoice->getKey())
        ->set('description', 'Livewire Consulting')
        ->set('quantity', 2)
        ->set('unitAmountMinor', 1500)
        ->set('taxRate', 10)
        ->call('addLine')
        ->assertHasNoErrors()
        ->set('supportType', 'tax')
        ->set('supportAmountMinor', 300)
        ->set('supportCurrency', 'USD')
        ->set('supportDestination', 'tax@example.test')
        ->call('createSupport')
        ->assertHasNoErrors();

    expect(InvoiceSupport::query()->where('invoice_id', $invoice->getKey())->count())->toBe(1);

    $invoiceList->call('finalize', $invoice->getKey())
        ->assertHasNoErrors()
        ->call('document', $invoice->getKey())
        ->assertHasNoErrors()
        ->set('deliveryDestination', 'customer@example.test')
        ->call('deliver', $invoice->getKey())
        ->assertHasNoErrors()
        ->set('selectedInvoiceId', $invoice->getKey())
        ->set('adjustmentMinor', 500)
        ->set('adjustmentReason', 'Expedited service')
        ->call('adjust')
        ->assertHasNoErrors()
        ->set('selectedInvoiceId', $invoice->getKey())
        ->set('lateFeeMinor', 200)
        ->call('applyLateFee')
        ->assertHasNoErrors();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Finalized)
        ->and($invoice->fresh()->total_minor)->toBe(4000);

    $schedules = Livewire::test(InvoiceSchedules::class)
        ->set('frequency', 'monthly')
        ->set('nextRunAt', CarbonImmutable::now()->subMinute()->toDateTimeString())
        ->set('active', true)
        ->call('createSchedule')
        ->assertHasNoErrors();

    $schedule = InvoiceSchedule::query()->where('team_id', $user->current_team_id)->sole();

    $schedules->set('selectedScheduleId', $schedule->getKey())
        ->call('runSchedule')
        ->assertHasNoErrors();

    $paymentPlans = Livewire::test(PaymentPlans::class)
        ->set('invoiceId', $invoice->getKey())
        ->set('totalInstallments', 2)
        ->set('frequency', 'weekly')
        ->call('createPlan')
        ->assertHasNoErrors();

    $plan = PaymentPlan::query()->where('invoice_id', $invoice->getKey())->sole();
    $plan->update(['next_due_at' => CarbonImmutable::now()->subMinute()]);

    $paymentPlans->set('selectedPlanId', $plan->getKey())
        ->call('runPlan')
        ->assertHasNoErrors();

    expect($plan->fresh()->generated_installments)->toBe(1);
});

it('renders team-less invoicing Livewire components safely when no team is active', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user, 'web');
    Sanctum::actingAs($user, ['billing.invoicing.read', 'billing.invoicing.write']);

    $invoice = Invoice::query()->create([
        'team_id' => null,
        'status' => InvoiceStatus::Draft,
        'currency' => 'USD',
        'subtotal_minor' => 0,
        'tax_minor' => 0,
        'total_minor' => 0,
    ]);
    app(AddInvoiceLine::class)->execute($invoice, 'Shared Line', 1, 1000);

    Livewire::test(InvoiceList::class)->assertOk();
    Livewire::test(InvoiceSchedules::class)->assertOk();
    Livewire::test(PaymentPlans::class)->assertOk();
});
