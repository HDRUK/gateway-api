<?php

namespace Tests\Unit;

use App\Models\User;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which HubSpot properties a user owns on their shared contact.
 */
class UserHubspotOwnershipTest extends TestCase
{
    public static function nonProductionEnvironments(): array
    {
        return [
            'local' => ['local', 'gateway_development'],
            'development' => ['development', 'gateway_development'],
            'dev' => ['dev', 'gateway_development'],
            'preprod' => ['preprod', 'gateway_preproduction'],
            'preproduction' => ['preproduction', 'gateway_preproduction'],
        ];
    }

    public static function productionEnvironments(): array
    {
        return [
            'prod' => ['prod'],
            'production' => ['production'],
        ];
    }

    public function test_an_environment_with_no_hubspot_property_fails_naming_it(): void
    {
        $this->app['env'] = 'staging';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'staging'");

        (new User())->hubspotOwnership();
    }

    #[DataProvider('nonProductionEnvironments')]
    public function test_outside_production_a_user_owns_only_their_environment_flag(string $env, string $property): void
    {
        $this->app['env'] = $env;

        $ownership = (new User())->hubspotOwnership();

        $this->assertSame([$property], $ownership->ownedProperties);
    }

    #[DataProvider('productionEnvironments')]
    public function test_in_production_a_user_owns_their_environment_flag_and_persona(string $env): void
    {
        $this->app['env'] = $env;

        $ownership = (new User())->hubspotOwnership();

        $this->assertSame(
            ['gateway_production', 'gateway__prod_persona'],
            $ownership->ownedProperties,
        );
    }
}
