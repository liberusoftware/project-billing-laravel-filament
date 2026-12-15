<?php

declare(strict_types=1);

namespace Liberu\Billing\Pricing\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['team_id', 'code', 'kind', 'value', 'currency', 'starts_at', 'ends_at', 'max_redemptions', 'redemptions', 'active'])]
class PricingDiscount extends Model
{
    protected $table = 'billing_pricing_discounts';

    public function team(): BelongsTo
    {
        /** @var class-string<Model> $teamModel */
        $teamModel = (string) config('jetstream.team_model', 'Liberu\\Foundation\\Organizations\\Models\\Team');

        return $this->belongsTo($teamModel);
    }

    protected function casts(): array
    {
        return ['value' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'active' => 'boolean'];
    }
}
