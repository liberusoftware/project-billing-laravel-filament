<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Liberu\Billing\Invoicing\Actions\AddInvoiceLine;
use Liberu\Billing\Invoicing\Actions\CreateInvoice;
use Liberu\Billing\Invoicing\Actions\CreatePaymentPlan;
use Liberu\Billing\Invoicing\Enums\InvoiceStatus;
use Liberu\Billing\Invoicing\Filament\InvoicingFilamentPlugin;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceLineResource;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceResource;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceResource\Pages\CreateInvoicePage;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceScheduleResource\Pages\CreateInvoiceSchedule;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceScheduleResource\Pages\ListInvoiceSchedules;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceSupportResource\Pages\CreateInvoiceSupport;
use Liberu\Billing\Invoicing\Filament\Resources\InvoiceSupportResource\Pages\ListInvoiceSupports;
use Liberu\Billing\Invoicing\Filament\Resources\PaymentPlanResource;
use Liberu\Billing\Invoicing\Models\Invoice;
use Liberu\Billing\Invoicing\Models\InvoiceSchedule;
use Liberu\Billing\Invoicing\Models\InvoiceSupport;
use Liberu\Billing\Invoicing\Models\PaymentPlan;
use Livewire\Livewire;

it('manages invoices, schedules, supports, lines, and payment plans through Filament resources', function (): void {
    $actor = User::factory()->withPersonalTeam()->create();
    $actor->switchTeam($actor->ownedTeams()->sole());
    $this->actingAs($actor, 'web');
    Sanctum::actingAs($actor, ['billing.invoicing.read', 'billing.invoicing.write']);

    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    $panel->boot();
    Filament::setTenant(null);
    URL::defaults(['tenant' => $actor->currentTeam->getKey()]);

    $plugin = InvoicingFilamentPlugin::make();
    expect($plugin->getId())->toBe('module-billing-invoicing-filament');
    $plugin->register($panel);
    $plugin->boot($panel);

    Livewire::test(CreateInvoicePage::class)->fillForm([
        'currency' => 'USD',
        'due_at' => CarbonImmutable::now()->subDays(2)->format('Y-m-d\TH:i'),
    ])->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->where('team_id', $actor->current_team_id)->sole();
    app(AddInvoiceLine::class)->execute($invoice, 'Filament Service', 1, 2000);

    Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$invoice])
        ->callTableAction('finalize', $invoice)
        ->callTableAction('document', $invoice)
        ->callTableAction('deliver', $invoice, data: ['destination' => 'client@example.test'])
        ->callTableAction('paymentPlan', $invoice, data: ['total_installments' => 2, 'frequency' => 'weekly'])
        ->callTableAction('lateFee', $invoice, data: ['amount_minor' => 200]);

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Finalized)
        ->and($invoice->fresh()->total_minor)->toBe(2200);

    Livewire::test(CreateInvoiceSchedule::class)->fillForm([
        'frequency' => 'monthly',
        'next_run_at' => CarbonImmutable::now()->format('Y-m-d\TH:i'),
        'active' => true,
    ])->call('create')->assertHasNoFormErrors();

    $schedule = InvoiceSchedule::query()->where('team_id', $actor->current_team_id)->sole();
    Livewire::test(ListInvoiceSchedules::class)
        ->assertCanSeeTableRecords([$schedule]);

    Livewire::test(CreateInvoiceSupport::class)->fillForm([
        'invoice_id' => $invoice->getKey(),
        'type' => 'delivery',
        'amount_minor' => 0,
        'destination' => 'ops@example.test',
    ])->call('create')->assertHasNoFormErrors();

    $support = InvoiceSupport::query()->where('destination', 'ops@example.test')->sole();
    Livewire::test(ListInvoiceSupports::class)
        ->assertCanSeeTableRecords([$support]);

    // Cover InvoiceLineResource::table() and PaymentPlanResource::table() directly
    $livewireTableHost = Livewire::test(ListInvoices::class)->instance();
    $lineTable = InvoiceLineResource::table(Table::make($livewireTableHost));
    expect($lineTable->getColumns())->toHaveCount(4);

    $plan = app(CreatePaymentPlan::class)->execute($invoice->fresh(), 2, 'weekly', CarbonImmutable::now()->subWeeks(2));
    $planTable = PaymentPlanResource::table(Table::make($livewireTableHost));
    $runAction = $planTable->getAction('run');
    expect($runAction)->not->toBeNull();
    $runAction->record($plan);
    expect($runAction->isVisible())->toBeTrue();
    $runAction->call();

    expect($plan->fresh()->generated_installments)->toBe(1)
        ->and(PaymentPlan::query()->whereKey($plan->getKey())->exists())->toBeTrue();
});

it('scopes Filament invoicing queries to shared records when no current team is active', function (): void {
    $shared = app(CreateInvoice::class)->execute([
        'currency' => 'USD',
    ]);
    app(CreateInvoice::class)->execute([
        'team_id' => 999,
        'currency' => 'USD',
    ]);

    $this->actingAs(User::factory()->create(), 'web');

    expect(InvoiceResource::getEloquentQuery()->pluck('id')->all())->toBe([$shared->id]);
});
