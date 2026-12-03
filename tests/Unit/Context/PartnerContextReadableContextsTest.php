<?php

namespace Tests\Unit\Context;

use App\Context\PartnerContext;
use Laravel\Pennant\Feature;
use Tests\TestCase;

/**
 * HDRUK always reads its own context, plus each partner context whose
 * RenderSchema<CONTEXT> flag is active:
 *   RenderSchemaCRUK   → CRUK
 *   RenderSchemaPRUK   → PRUK
 *   RenderSchemaCROCOD → CROCOD
 *
 * Non-HDRUK partners are always isolated to their own context.
 */
class PartnerContextReadableContextsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Feature::flushCache();
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
    }

    public function test_listed_contexts_leave_out_own_page_contexts_unless_asked_for(): void
    {
        Feature::activate(['RenderSchemaCRUK', 'RenderSchemaABPI']);

        $this->assertSame(['HDRUK', 'CRUK'], PartnerContext::listedContextsFor('HDRUK'));
        $this->assertSame(['HDRUK', 'CRUK', 'ABPI'], PartnerContext::listedContextsFor('HDRUK', ['ABPI']));
    }

    public function test_asking_for_an_own_page_context_never_reads_past_its_flag(): void
    {
        $this->assertSame(['HDRUK'], PartnerContext::listedContextsFor('HDRUK', ['ABPI']));
    }

    public function test_a_partner_isolated_to_an_own_page_context_still_lists_it(): void
    {
        $this->assertSame(['ABPI'], PartnerContext::listedContextsFor('ABPI'));
    }

    public function test_hdruk_is_restricted_to_itself_when_no_flags_are_active(): void
    {
        $this->assertSame(['HDRUK'], PartnerContext::readableContextsFor('HDRUK'));
    }

    public function test_hdruk_reads_each_context_whose_flag_is_active(): void
    {
        Feature::activate('RenderSchemaCRUK');
        $this->assertSame(['HDRUK', 'CRUK'], PartnerContext::readableContextsFor('HDRUK'));

        Feature::activate('RenderSchemaCROCOD');
        $this->assertSame(['HDRUK', 'CRUK', 'CROCOD'], PartnerContext::readableContextsFor('HDRUK'));
    }

    public function test_hdruk_reads_every_flagged_context_when_all_flags_are_active(): void
    {
        Feature::activate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->assertSame(
            ['HDRUK', 'CRUK', 'PRUK', 'CROCOD', 'ABPI'],
            PartnerContext::readableContextsFor('HDRUK'),
        );
    }

    /**
     * ABPI survey data is embargoed until 2027-01-11; the HDRUK Gateway must
     * not read it until RenderSchemaABPI is switched on.
     */
    public function test_hdruk_reads_abpi_only_when_its_flag_is_active(): void
    {
        Feature::activate(['RenderSchemaCRUK', 'RenderSchemaPRUK', 'RenderSchemaCROCOD']);
        $this->assertNotContains('ABPI', PartnerContext::readableContextsFor('HDRUK'));

        Feature::activate('RenderSchemaABPI');
        $this->assertContains('ABPI', PartnerContext::readableContextsFor('HDRUK'));
    }

    public function test_flags_are_undefined_so_an_unseeded_environment_fails_closed(): void
    {
        Feature::flushCache();
        Feature::purge(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->assertSame(['HDRUK'], PartnerContext::readableContextsFor('HDRUK'));
    }

    public function test_non_hdruk_partner_is_always_isolated(): void
    {
        Feature::activate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->assertSame(['CRUK'], PartnerContext::readableContextsFor('CRUK'));
        $this->assertSame(['PRUK'], PartnerContext::readableContextsFor('PRUK'));
        $this->assertSame(['CROCOD'], PartnerContext::readableContextsFor('CROCOD'));
        $this->assertSame(['ABPI'], PartnerContext::readableContextsFor('ABPI'));
    }

    public function test_instance_method_uses_request_partner(): void
    {
        Feature::activate('RenderSchemaCRUK');
        request()->headers->set('x-partner-context', 'PRUK');

        $this->assertSame(['PRUK'], app(PartnerContext::class)->readableContexts());
    }
}
