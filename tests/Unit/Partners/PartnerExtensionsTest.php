<?php

namespace Tests\Unit\Partners;

use App\Partners\BasePartnerExtension;
use App\Partners\PartnerExtensions;
use Tests\TestCase;

/**
 * Core code asks the registry for a record's partner extension by its
 * partner context, rather than naming partners. A partner without one gets
 * none, and core code carries on as for any other dataset.
 */
class PartnerExtensionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['partners.extensions' => ['EXAMPLE' => ExamplePartnerExtension::class]]);
    }

    public function test_finds_the_extension_for_a_partner_context(): void
    {
        $this->assertInstanceOf(
            ExamplePartnerExtension::class,
            app(PartnerExtensions::class)->for('EXAMPLE'),
        );
    }

    public function test_a_partner_without_an_extension_has_none(): void
    {
        foreach (['HDRUK', 'UNKNOWN', null] as $context) {
            $this->assertNull(app(PartnerExtensions::class)->for($context));
        }
    }

    public function test_collects_the_search_fields_every_extension_adds(): void
    {
        $extensions = app(PartnerExtensions::class);

        $this->assertSame(['exampleColour', 'exampleNote'], array_column($extensions->searchFields(), 'name'));
        $this->assertSame(['exampleColour'], $extensions->facetFields());
    }

    public function test_an_extension_only_implements_what_it_needs(): void
    {
        $extension = app(PartnerExtensions::class)->for('EXAMPLE');

        $this->assertSame([], $extension->searchValues([]));
        $this->assertSame([], $extension->referencedDatasetPids([]));
        $this->assertNull($extension->cardFacts([], []));
        $this->assertNull($extension->datasetExtras([]));
    }
}

class ExamplePartnerExtension extends BasePartnerExtension
{
    public function searchFields(): array
    {
        return [
            ['name' => 'exampleColour', 'type' => 'string', 'facet' => true, 'optional' => true],
            ['name' => 'exampleNote', 'type' => 'string', 'optional' => true],
        ];
    }
}
