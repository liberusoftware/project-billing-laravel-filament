<?php

declare(strict_types=1);

namespace Liberu\Billing\Reporting\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class MetricSnapshot extends Model
{
    use SoftDeletes;

    protected $table = 'billing_reporting_records';

    protected $guarded = ['id'];

    public function team(): BelongsTo
    {
        /** @var class-string<Model> $teamModel */
        $teamModel = (string) config('jetstream.team_model', 'Liberu\\Foundation\\Organizations\\Models\\Team');

        return $this->belongsTo($teamModel);
    }

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function scopeForTeam(Builder $query, int $teamId): Builder
    {
        return $query->where('team_id', $teamId);
    }
}
