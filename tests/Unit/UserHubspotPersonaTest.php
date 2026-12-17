<?php

namespace Tests\Unit;

use App\Models\Role;
use App\Models\Team;
use App\Models\TeamHasUser;
use App\Models\TeamUserHasRole;
use App\Models\User;
use Tests\TestCase;

/**
 * The persona a user is given on HubSpot in production:
 * Data Custodian = At least on a team + at least a Role
 * Researcher = No Team + No Role
 */
class UserHubspotPersonaTest extends TestCase
{
    private const PERSONA = 'gateway__prod_persona';

    public function test_in_production_a_user_with_no_team_is_a_researcher(): void
    {
        $user = User::factory()->create();
        $this->app['env'] = 'prod';

        $this->assertSame('Researcher', $user->toHubspotProperties()[self::PERSONA]);
    }

    public function test_in_production_a_user_with_a_team_role_is_a_data_custodian(): void
    {
        $user = User::factory()->create();
        $this->addToTeam($user, 'developer');
        $this->app['env'] = 'prod';

        $this->assertSame('Data Custodian', $user->toHubspotProperties()[self::PERSONA]);
    }

    public function test_outside_production_no_persona_is_sent(): void
    {
        $user = User::factory()->create();
        $this->addToTeam($user, 'developer');
        $this->app['env'] = 'preprod';

        $properties = $user->toHubspotProperties();

        $this->assertTrue($properties['gateway_preproduction']);
        $this->assertArrayNotHasKey(self::PERSONA, $properties);
    }

    private function addToTeam(User $user, ?string $roleName = null): void
    {
        $teamHasUser = TeamHasUser::create([
            'team_id' => Team::factory()->create()->id,
            'user_id' => $user->id,
        ]);

        if ($roleName !== null) {
            TeamUserHasRole::create([
                'team_has_user_id' => $teamHasUser->id,
                'role_id' => Role::where('name', $roleName)->firstOrFail()->id,
            ]);
        }
    }
}
