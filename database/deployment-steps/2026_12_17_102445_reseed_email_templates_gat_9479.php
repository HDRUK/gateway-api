<?php

use App\DeploymentSteps\DeploymentStep;

/**
 * GAT-9479: load the new cohort.request.nhs.expired template.
 *
 * EmailTemplateSeeder truncates email_templates and re-inserts every template
 * from database/seeders/email-templates. DevOps must back up the table before
 * this deploys.
 */
return new class () extends DeploymentStep {
    public function handle(): void
    {
        $this->call('db:seed', ['--class' => 'EmailTemplateSeeder', '--force' => true]);
    }
};
