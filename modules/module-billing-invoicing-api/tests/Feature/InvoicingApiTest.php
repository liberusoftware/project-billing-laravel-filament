<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

it('manages invoices, schedules, payment plans, and support records through the invoicing API', function (): void {
    $user = User::factory()->withPersonalTeam()->create();
    $user->switchTeam($user->ownedTeams()->sole());
    Sanctum::actingAs($user, ['billing.invoicing.read', 'billing.invoicing.write']);

    $invoiceId = $this->postJson(route('billing.invoicing.store'), [
        'currency' => 'USD',
        'due_at' => CarbonImmutable::now()->subDays(3)->toIso8601String(),
        'metadata' => ['source' => 'api-test'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-invoices')
        ->json('data.id');

    $this->getJson(route('billing.invoicing.index', ['per_page' => 10]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $invoiceId)
        ->assertJsonPath('meta.last_page', 1);

    $this->postJson(route('billing.invoicing.line', $invoiceId), [
        'description' => 'Managed Hosting',
        'quantity' => 2,
        'unit_amount_minor' => 2500,
        'tax_rate' => 10,
    ])->assertOk()
        ->assertJsonPath('data.attributes.total_minor', 5500);

    $this->postJson(route('billing.invoicing.finalize', $invoiceId))
        ->assertOk()
        ->assertJsonPath('data.attributes.status', 'finalized');

    $this->postJson(route('billing.invoicing.adjust', $invoiceId), [
        'amount_minor' => 500,
        'reason' => 'Priority support',
        'type' => 'adjustment',
    ])->assertOk()
        ->assertJsonPath('data.attributes.total_minor', 6000);

    $this->postJson(route('billing.invoicing.adjust', $invoiceId), [
        'amount_minor' => 1000,
        'reason' => 'Promo credit',
        'type' => 'credit',
    ])->assertOk()
        ->assertJsonPath('data.attributes.total_minor', 5000);

    $this->postJson(route('billing.invoicing.late-fee', $invoiceId), [
        'amount_minor' => 250,
    ])->assertOk()
        ->assertJsonPath('data.attributes.total_minor', 5250);

    $documentId = $this->postJson(route('billing.invoicing.document', $invoiceId))
        ->assertOk()
        ->json('data.id');

    $this->postJson(route('billing.invoicing.deliver', $invoiceId), [
        'destination' => 'finance@example.test',
        'document_id' => $documentId,
    ])->assertCreated()
        ->assertJsonPath('data.destination', 'finance@example.test');

    $scheduleId = $this->postJson(route('billing.invoicing.schedule'), [
        'frequency' => 'monthly',
        'next_run_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        'active' => true,
        'metadata' => [
            'currency' => 'USD',
            'lines' => [
                ['description' => 'Monthly Retainer', 'quantity' => 1, 'unit_amount_minor' => 3000],
            ],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-invoice-schedules')
        ->json('data.id');

    $this->postJson(route('billing.invoicing.schedule.run', $scheduleId))
        ->assertOk()
        ->assertJsonPath('data.attributes.status', 'finalized');

    $paymentPlanId = $this->postJson(route('billing.invoicing.payment-plan.create'), [
        'invoice_id' => (int) $invoiceId,
        'total_installments' => 2,
        'frequency' => 'weekly',
        'start_at' => CarbonImmutable::now()->subWeeks(2)->toIso8601String(),
    ])->assertCreated()
        ->assertJsonPath('data.type', 'billing-payment-plans')
        ->json('data.id');

    $this->postJson(route('billing.invoicing.payment-plan.run', $paymentPlanId))
        ->assertOk()
        ->assertJsonPath('data.attributes.status', 'finalized');

    $supportId = $this->postJson(route('billing.invoicing.support.store'), [
        'invoice_id' => (int) $invoiceId,
        'type' => 'tax',
        'amount_minor' => 400,
        'currency' => 'USD',
        'payload' => ['jurisdiction' => 'UK'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'invoice-support')
        ->json('data.id');

    $supportList = $this->getJson(route('billing.invoicing.support.index', ['per_page' => 10]))
        ->assertOk()
        ->assertJsonPath('meta.per_page', 10)
        ->json('data');

    expect(collect($supportList)->pluck('id')->contains($supportId))->toBeTrue();
});
