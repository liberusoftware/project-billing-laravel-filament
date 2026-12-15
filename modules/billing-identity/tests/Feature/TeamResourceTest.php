<?php

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamResource;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamResource\Pages\ListTeams;
use Liberu\Foundation\RolesPermissions\Enums\Role as RoleEnum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role as SpatieRole;

uses(RefreshDatabase::class);

it('is not scoped to the team tenant (Team is the tenant itself)', function () {
    expect(TeamResource::isScopedToTenant())->toBeFalse();
});

it('renders the teams list for a super admin', function () {
    $admin = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $admin->id]);
    $admin->forceFill(['current_team_id' => $team->id])->save();
    $otherTeam = Team::factory()->create();

    setPermissionsTeamId($team->id);
    SpatieRole::findOrCreate(RoleEnum::SuperAdmin->value, 'web');
    $admin->assignRole(RoleEnum::SuperAdmin);

    Gate::before(fn () => true);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($team);

    Livewire::test(ListTeams::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$team, $otherTeam]);
});
