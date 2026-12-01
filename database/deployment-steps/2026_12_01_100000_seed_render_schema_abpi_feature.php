<?php

use App\DeploymentSteps\DeploymentStep;

/**
 * Seed the `RenderSchemaABPI` flag, so it is present in the `features` table
 * and toggleable from the search admin screen without a deploy.
 *
 * It is seeded off: ABPI survey data is embargoed until 2027-01-11, and with
 * the flag off the HDRUK Gateway does not read ABPI datasets. An environment
 * that misses this step also fails closed, since Pennant resolves an unstored
 * flag to false.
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
