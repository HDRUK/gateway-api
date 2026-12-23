<?php

namespace Database\Seeders;

use Exception;
use Illuminate\Database\Seeder;
use Laravel\Pennant\Feature;

class FeatureSeeder extends Seeder
{
    private static array $defaults = [
        'SDEConciergeServiceEnquiry' => true,
        'Aliases' => true,
        'NhsSdeApplicationsEnabled' => false,
        'Widgets' => false,
        'RQuest' => true,
        'CohortDiscoveryService' => false,
        'V3_CustodianDashboard' => false,
        // Renders /dataset/{id} from native GWDM (gateway-web). Off = the
        // existing HDRUK-translated page.
        'GwdmDatasetPage' => false,
        // Generates the metadata onboarding form from the selected input
        // schema (gateway-web) and validates GWDM on activation. Off = the
        // existing form hydration flow.
        'SchemaOnboardingForm' => false,
        // Lets users switch input schema on the onboarding form (gateway-web).
        // Off = the default schema only.
        'SchemaOnboardingFormSelector' => false,
        // Let the HDRUK context read and render each partner's datasets
        // (PartnerContext::CROSS_CONTEXT_FLAGS). Off = HDRUK datasets only.
        'RenderSchemaCRUK' => false,
        'RenderSchemaPRUK' => false,
        'RenderSchemaCROCOD' => false,
        'RenderSchemaABPI' => false,
        // In-app feedback prompts and the search admin Experiments tab
        // (gateway-web). Off = no prompts served and responses rejected.
        'POC_FeedbackExperiments' => false,
        'SafePeopleRegistrySSOEnabled' => false,
        'LoginDisabled' => false,
        'LoginGoogleEnabled' => true,
        'LoginAzureEnabled' => true,
        'LoginLinkedInEnabled' => true,
        'LoginOpenAthensEnabled' => true,
        'LoginRegistryEnabled' => true,
        // Tokenised share links for anonymous collaborative dataset
        // onboarding (DatasetCollabController). Off = collab routes 404.
        'CollaborativeMetadataOnboarding' => false,
        // Dataset searches with text use the metadata summary (semantic) search,
        // with keyword search as the fallback (HDRUK::semanticDatasetIds).
        // Off = keyword search only, as before.
        'SemanticDatasetSearch' => false,
    ];

    public function run(): void
    {
        $this->requirePennantDatabaseStore();

        $created = 0;
        $existing = 0;

        $storedNames = \DB::table('features')
            ->distinct()
            ->orderBy('name')
            ->pluck('name')
            ->all();

        foreach (self::$defaults as $name => $defaultValue) {
            if (in_array($name, $storedNames, true)) {
                $existing++;

                continue;
            }
            if ($defaultValue) {
                Feature::activate($name);
            } else {
                Feature::deactivate($name);
            }
            $this->command->info(
                'CREATED: '.$name.' = '.var_export($defaultValue, true)
            );
            $created++;
        }

        Feature::flushCache();

        $this->command->newLine();
        $this->command->info("Feature flags seeded. Created: {$created}, Existing: {$existing}");
        $this->command->newLine();
    }

    private function requirePennantDatabaseStore(): void
    {
        $storeName = config('pennant.default', 'array');
        $driver = config("pennant.stores.$storeName.driver", 'array');

        if ($driver !== 'database') {
            throw new Exception('FeatureSeeder requires PENNANT_STORE=database.');
        }
    }
}
