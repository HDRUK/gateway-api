<?php

namespace Tests\Feature;

use App\Context\PartnerContext;
use App\Models\Dataset;
use App\Models\ProjectGrant;
use App\Models\ProjectGrantVersion;
use App\Models\Publication;
use App\Models\Team;
use App\Models\TeamHasUser;
use App\Models\Tool;
use App\Models\User;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

/**
 * Tools, publications and project grants follow Dataset partner isolation:
 * the x-partner-context header stamps creates, and reads only return
 * contexts PartnerContext::readableContextsFor() allows.
 */
class PartnerContextEntitiesTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    protected $header = [];

    public function setUp(): void
    {
        $this->commonSetUp();

        Feature::flushCache();
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
    }

    public function test_tool_create_stamps_the_request_partner_and_lists_are_isolated(): void
    {
        $teamId = Team::query()->value('id');
        $created = $this->json('POST', '/api/v2/teams/' . $teamId . '/tools', [
            'name' => 'CRUK analysis tool',
            'description' => 'A CRUK tool',
            'user_id' => User::query()->value('id'),
            'enabled' => 1,
            'status' => Tool::STATUS_ACTIVE,
            'tag' => [],
        ], array_merge($this->header, ['x-partner-context' => 'CRUK']));

        $created->assertStatus(201);
        $cruk = Tool::find($created->json('data'));
        $this->assertSame('CRUK', $cruk->partner_context);

        $hdruk = $this->makeTool('HDRUK analysis tool', 'HDRUK');
        $this->assertSame('HDRUK', $hdruk->fresh()->partner_context);

        $hdrukList = $this->json('GET', '/api/v2/tools?name=' . urlencode($hdruk->name), [], $this->header);
        $hdrukIds = collect($hdrukList->json('data'))->pluck('id');
        $this->assertTrue($hdrukIds->contains($hdruk->id));

        $hidden = $this->json('GET', '/api/v2/tools?name=' . urlencode($cruk->name), [], $this->header);
        $this->assertFalse(collect($hidden->json('data'))->pluck('id')->contains($cruk->id));

        $crukList = $this->json(
            'GET',
            '/api/v2/tools?name=' . urlencode($cruk->name),
            [],
            array_merge($this->header, ['x-partner-context' => 'CRUK'])
        );
        $this->assertTrue(collect($crukList->json('data'))->pluck('id')->contains($cruk->id));

        $this->json('GET', '/api/v2/tools/' . $cruk->id, [], $this->header)->assertStatus(404);
    }

    public function test_publication_lists_are_isolated_by_partner_context(): void
    {
        $cruk = Publication::factory()->create([
            'paper_title' => 'CRUK paper',
            'partner_context' => 'CRUK',
            'status' => Publication::STATUS_ACTIVE,
        ]);
        $hdruk = Publication::factory()->create([
            'paper_title' => 'HDRUK paper',
            'partner_context' => 'HDRUK',
            'status' => Publication::STATUS_ACTIVE,
        ]);

        $hdrukList = $this->json(
            'GET',
            '/api/v2/publications?paper_title=' . urlencode($hdruk->paper_title),
            [],
            $this->header
        );
        $this->assertTrue(collect($hdrukList->json('data'))->pluck('id')->contains($hdruk->id));

        $hidden = $this->json(
            'GET',
            '/api/v2/publications?paper_title=' . urlencode($cruk->paper_title),
            [],
            $this->header
        );
        $this->assertFalse(collect($hidden->json('data'))->pluck('id')->contains($cruk->id));

        $crukList = $this->json(
            'GET',
            '/api/v2/publications?paper_title=' . urlencode($cruk->paper_title),
            [],
            array_merge($this->header, ['x-partner-context' => 'CRUK'])
        );
        $this->assertTrue(collect($crukList->json('data'))->pluck('id')->contains($cruk->id));

        $this->json('GET', '/api/v2/publications/' . $cruk->id, [], $this->header)->assertStatus(404);
    }

    public function test_project_grant_create_stamps_partner_and_reads_are_isolated(): void
    {
        $teamHasUser = TeamHasUser::query()->first();
        $dataset = Dataset::where('status', Dataset::STATUS_ACTIVE)->first();

        $response = $this->json('POST', '/api/v1/project_grants', [
            'pid' => 'partner-grant-' . uniqid(),
            'user_id' => $teamHasUser->user_id,
            'team_id' => $teamHasUser->team_id,
            'projectGrantName' => 'CRUK Grant',
            'datasets' => [$dataset->id],
        ], array_merge($this->header, ['x-partner-context' => 'CRUK']));

        $response->assertStatus(201);
        $response->assertJsonPath('data.partner_context', 'CRUK');
        $crukId = $response->json('data.id');

        $hdruk = $this->makeGrant('HDRUK');

        $hdrukList = $this->json('GET', '/api/v1/project_grants?pid=' . urlencode($hdruk->pid), [], $this->header);
        $this->assertTrue(collect($hdrukList->json('data'))->pluck('id')->contains($hdruk->id));

        $hidden = $this->json('GET', '/api/v1/project_grants?pid=' . urlencode(ProjectGrant::find($crukId)->pid), [], $this->header);
        $this->assertFalse(collect($hidden->json('data'))->pluck('id')->contains($crukId));

        $this->json('GET', '/api/v1/project_grants/' . $crukId, [], $this->header)->assertNotFound();
    }

    private function makeTool(string $name, string $partner): Tool
    {
        return Tool::create([
            'name' => $name,
            'description' => $name,
            'user_id' => User::query()->value('id'),
            'enabled' => 1,
            'status' => Tool::STATUS_ACTIVE,
            'partner_context' => $partner,
        ]);
    }

    private function makeGrant(string $partner): ProjectGrant
    {
        $teamHasUser = TeamHasUser::query()->first();

        $grant = ProjectGrant::create([
            'pid' => 'grant-' . $partner . '-' . uniqid(),
            'user_id' => $teamHasUser->user_id,
            'team_id' => $teamHasUser->team_id,
            'partner_context' => $partner,
        ]);

        ProjectGrantVersion::create([
            'project_grant_id' => $grant->id,
            'version' => 1,
            'project_grant_name' => $partner . ' grant',
        ]);

        return $grant;
    }
}
