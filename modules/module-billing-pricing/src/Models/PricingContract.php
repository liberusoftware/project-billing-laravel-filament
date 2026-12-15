<?php

declare(strict_types=1);

namespace Liberu\Billing\Pricing\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['team_id', 'pricing_plan_id', 'customer_id', 'starts_at', 'ends_at', 'terms', 'status'])]
class PricingContract extends Model
{
    protected $table = 'billing_pricing_contracts';

    public function team(): BelongsTo
    {
        /** @var class-string<Model> $teamModel */
        $teamModel = (string) config('jetstream.team_model', 'Liberu\\Foundation\\Organizations\\Models\\Team');

        return $this->belongsTo($teamModel);
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'terms' => 'array'];
    }
}
