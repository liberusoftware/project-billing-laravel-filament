<?php

declare(strict_types=1);

namespace Liberu\Billing\Reporting\Policies;

final class ReportingMetricPolicy
{
    public function viewAny(?object $user): bool
    {
        return $this->access($user, 'read');
    }

    public function create(?object $user): bool
    {
        return $this->access($user, 'write');
    }

    public function view(?object $user, object $record): bool
    {
        $team = data_get($user, 'current_team_id') ?? data_get($user, 'currentTeam.id');

        return $this->access($user, 'read') && $team !== null && (int) $team === (int) $record->team_id;
    }

    private function access(?object $user, string $action): bool
    {
        if ($user === null) {
            return false;
        }
        if (! method_exists($user, 'tokenCan')) {
            return true;
        }
        if (method_exists($user, 'currentAccessToken') && $user->currentAccessToken() === null) {
            return true;
        }

        $ability = "billing.reporting.$action";

        return $user->tokenCan($ability) || $user->tokenCan('*') || (method_exists($user, 'can') && $user->can($ability));
    }
}
