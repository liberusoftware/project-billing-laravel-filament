<?php

declare(strict_types=1);

namespace Liberu\Billing\Pricing\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['team_id', 'pricing_plan_id', 'version', 'payload', 'captured_at'])]
class PricingSnapshot extends Model
{
    protected $table = 'billing_pricing_snapshots';

    public function team(): BelongsTo
    {
        /** @var class-string<Model> $teamModel */
        $teamModel = (string) config('jetstream.team_model', 'Liberu\\Foundation\\Organizations\\Models\\Team');

        return $this->belongsTo($teamModel);
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'captured_at' => 'datetime'];
    }
}
