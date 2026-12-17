<?php

use App\DeploymentSteps\DeploymentStep;

/**
 * GAT-9953: reload email templates so the NHS SDE approval email fills in the
 * Cohort Discovery expiry date.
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
