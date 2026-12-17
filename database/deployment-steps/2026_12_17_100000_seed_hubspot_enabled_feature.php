<?php

use App\DeploymentSteps\DeploymentStep;

/**
 * Seed the `HubspotEnabled` flag (GAT-9880), so it is present in the
 * `features` table and can be switched on per environment without a deploy.
 *
 * The flag gates laravel-hubspot-manager: with it on, Gateway users are synced
 * to HubSpot contacts (environment flag and, on prod, persona). It is seeded
 * off, so no user is synced until an operator turns it on, after
 * HUBSPOT_API_KEY is set and a queue worker is running. An environment that
 * misses this step also stays off, since Pennant resolves an unstored flag to
 * false.
 *
 * FeatureSeeder skips any flag already stored, so this neither resets a flag an
 * operator has since turned on nor touches the other defaults.
 */
return new class () extends DeploymentStep {
    public function handle(): void
    {
        $this->call('db:seed', ['--class' => 'FeatureSeeder', '--force' => true]);
    }
};
