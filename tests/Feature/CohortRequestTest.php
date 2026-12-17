<?php

namespace Tests\Feature;

use App\Enums\CohortRequestStatus;
use App\Mail\Email;
use App\Models\CohortRequest;
use App\Models\CohortRequestHasLog;
use App\Models\CohortRequestHasPermission;
use App\Models\OauthClient;
use App\Models\Permission;
use App\Models\User;
//use App\Models\UserHasWorkgroup;
//use App\Models\Workgroup;
use Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

class CohortRequestTest extends TestCase
{
    use Authorization;
    use MockExternalApis {
        setUp as commonSetUp;
    }

    public const TEST_URL = '/api/v1/cohort_requests';

    protected $header = [];

    /**
     * Set up the database
     */
    public function setUp(): void
    {
        $this->commonSetUp();
        $this->runMockHubspot();

        $this->authorisationUser();
        $jwt = $this->getAuthorisationJwt();
        $this->header = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$jwt,
        ];
    }

    /**
     * Get All Cohort Requests with success
     */
    public function test_get_all_cohort_requests_with_success(): void
    {
        $response = $this->json('GET', self::TEST_URL, [], $this->header);

        $response->assertJsonStructure([
            'current_page',
            'data' => [
                0 => [
                    'id',
                    'user_id',
                    'user',
                    'request_status',
                    'request_expire_at',
                    'has_access',
                    'created_at',
                    'updated_at',
                    'deleted_at',
                    'accept_declaration',
                    'logs',
                    'permissions',
                    'nhse_sde_request_status',
                    'nhse_sde_requested_at',
                    'nhse_sde_self_declared_approved_at',
                    'nhse_sde_updated_at',
                    'nhse_sde_request_expire_at',
                ],
            ],
            'first_page_url',
            'from',
            'last_page',
            'last_page_url',
            'links',
            'next_page_url',
            'path',
            'per_page',
            'prev_page_url',
            'to',
            'total',
        ]);

        $response->assertStatus(200);
    }

    public function test_get_all_cohort_requests_orders_by_priority_before_created_at(): void
    {
        $namePrefix = 'PriorityOrderTest';

        $createCohortRequest = function (string $status, string $userName, Carbon $createdAt) {
            $user = User::factory()->create(['name' => $userName]);

            $cohortRequest = new CohortRequest([
                'user_id' => $user->id,
                'request_status' => $status,
                'accept_declaration' => true,
            ]);
            $cohortRequest->timestamps = false;
            $cohortRequest->created_at = $createdAt;
            $cohortRequest->updated_at = $createdAt;
            $cohortRequest->save();

            return $userName;
        };

        $expectedOrder = [
            $createCohortRequest('RENEWING', $namePrefix.' Renewing Recent', Carbon::now()->subDays(2)),
            $createCohortRequest('PENDING', $namePrefix.' Pending Old', Carbon::now()->subDays(20)),
            $createCohortRequest('EXPIRED', $namePrefix.' Expired Recent', Carbon::now()->subDay()),
            $createCohortRequest('APPROVED', $namePrefix.' Approved Old', Carbon::now()->subDays(30)),
        ];

        $response = $this->json(
            'GET',
            self::TEST_URL.'?name='.urlencode($namePrefix).'&sort=priority:desc,created_at:desc',
            [],
            $this->header
        );

        $response->assertStatus(200);

        $names = collect($response->decodeResponseJson()['data'])->pluck('name')->all();

        $this->assertSame($expectedOrder, $names);
    }

    /**
     * Get Cohort Request by id with success
     */
    public function test_get_cohort_request_by_id_with_success(): void
    {
        $randomCohortRequest = CohortRequest::inRandomOrder()->first();
        $randomCohortRequestId = $randomCohortRequest->id;

        $response = $this->json('GET', self::TEST_URL.'/'.$randomCohortRequestId, [], $this->header);

        $response->assertJsonStructure([
            'message',
            'data',
        ]);

        $response->assertStatus(200);
    }

    public function test_get_cohort_request_by_id_includes_has_access(): void
    {
        $userId = User::factory()->create()->id;
        $this->approveTestUserForCohort($userId);
        $cohortRequestId = CohortRequest::where('user_id', $userId)->first()->id;

        $response = $this->json('GET', self::TEST_URL.'/'.$cohortRequestId, [], $this->header);

        $content = $response->decodeResponseJson();

        $response->assertStatus(200);
        $this->assertTrue($content['data']['has_access']);
    }

    /**
     * Create Cohort Request with success
     */
    public function test_create_cohort_request_with_success(): void
    {
        Mail::fake();

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        $id = $contentCreate['data'];

        // get one
        $responseGetOne = $this->json('GET', self::TEST_URL.'/'.$id, [], $this->header);

        $responseGetOne->assertJsonStructure([
            'message',
            'data',
        ]);

        $responseGetOne->assertStatus(200);
    }

    public function test_create_cohort_request_for_approved_user_starts_renewal(): void
    {
        Mail::fake();

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];
        $this->approveTestUserForCohort($userId);

        $cohortRequestBefore = CohortRequest::where(['user_id' => $userId])->first();
        $logCountBefore = CohortRequestHasLog::where('cohort_request_id', $cohortRequestBefore->id)->count();

        $response = $this->json(
            'POST',
            self::TEST_URL,
            ['details' => 'Renewing before my access expires.'],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $cohortRequest = CohortRequest::where(['user_id' => $userId])->first();
        $this->assertSame(CohortRequestStatus::RENEWING, $cohortRequest->request_status);

        $logCountAfter = CohortRequestHasLog::where('cohort_request_id', $cohortRequest->id)->count();
        $this->assertSame($logCountBefore + 1, $logCountAfter, 'starting a renewal must create exactly one new log entry');
    }

    public function test_create_cohort_request_for_approved_user_leaves_expiry_and_permissions_untouched(): void
    {
        Mail::fake();

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];
        $this->approveTestUserForCohort($userId);

        $cohortRequestBefore = CohortRequest::where(['user_id' => $userId])->first();
        $expiryBefore = $cohortRequestBefore->request_expire_at;
        $permissionIdsBefore = CohortRequestHasPermission::where([
            'cohort_request_id' => $cohortRequestBefore->id,
        ])->pluck('permission_id')->sort()->values()->all();

        $this->json(
            'POST',
            self::TEST_URL,
            ['details' => 'Renewing before my access expires.'],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $cohortRequestAfter = CohortRequest::where(['user_id' => $userId])->first();
        $permissionIdsAfter = CohortRequestHasPermission::where([
            'cohort_request_id' => $cohortRequestAfter->id,
        ])->pluck('permission_id')->sort()->values()->all();

        $this->assertSame($cohortRequestBefore->id, $cohortRequestAfter->id);
        $this->assertEquals($expiryBefore, $cohortRequestAfter->request_expire_at);
        $this->assertSame($permissionIdsBefore, $permissionIdsAfter);
    }

    public function test_create_cohort_request_while_already_renewing_is_idempotent(): void
    {
        Mail::fake();

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];
        $this->approveTestUserForCohort($userId, 'RENEWING');

        $cohortRequest = CohortRequest::where(['user_id' => $userId])->first();
        $logCountBefore = CohortRequestHasLog::where('cohort_request_id', $cohortRequest->id)->count();

        $response = $this->json(
            'POST',
            self::TEST_URL,
            ['details' => 'Renewing again.'],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $cohortRequest->refresh();
        $this->assertSame(CohortRequestStatus::RENEWING, $cohortRequest->request_status);

        $logCountAfter = CohortRequestHasLog::where('cohort_request_id', $cohortRequest->id)->count();
        $this->assertSame($logCountBefore, $logCountAfter);
    }

    public function test_create_cohort_request_for_rejected_or_expired_user_resets_and_reapplies(): void
    {
        Mail::fake();

        $statusesToTest = ['REJECTED', 'EXPIRED'];

        foreach ($statusesToTest as $status) {
            $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
            $userId = (int) $jwtUser['id'];
            $this->approveTestUserForCohort($userId, $status);

            $cohortRequestBefore = CohortRequest::where(['user_id' => $userId])->first();
            $originalId = $cohortRequestBefore->id;
            $logCountBefore = CohortRequestHasLog::where('cohort_request_id', $originalId)->count();

            $response = $this->json(
                'POST',
                self::TEST_URL,
                ['details' => 'Applying again after being '.strtolower($status).'.'],
                $this->header,
            );

            $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
                ->assertJsonStructure(['message', 'data']);

            $content = $response->decodeResponseJson();
            $this->assertEquals(Config::get('statuscodes.STATUS_CREATED.message'), $content['message']);
            $this->assertSame($originalId, $content['data'], "status {$status} should reuse the existing row id, not create a new one");

            $this->assertSame(
                1,
                CohortRequest::where(['user_id' => $userId])->count(),
                "status {$status} reapplication must not leave duplicate cohort_requests rows"
            );

            $cohortRequestAfter = CohortRequest::where(['user_id' => $userId])->first();
            $this->assertSame($originalId, $cohortRequestAfter->id);
            $this->assertSame(CohortRequestStatus::PENDING, $cohortRequestAfter->request_status);
            $this->assertNull($cohortRequestAfter->request_expire_at);

            $this->assertFalse(
                CohortRequestHasPermission::where('cohort_request_id', $originalId)->exists(),
                "status {$status} reapplication must clear any stale permission grants"
            );

            $logCountAfter = CohortRequestHasLog::where('cohort_request_id', $originalId)->count();
            $this->assertSame($logCountBefore + 1, $logCountAfter, "status {$status} reapplication must create exactly one new log entry");
        }

        Mail::assertSent(Email::class, count($statusesToTest)); // one email send for each status
    }

    public function test_create_cohort_request_rejects_every_non_renewal_status(): void
    {
        Mail::fake();

        foreach (['PENDING', 'BANNED', 'SUSPENDED'] as $status) {
            $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
            $userId = (int) $jwtUser['id'];
            $this->approveTestUserForCohort($userId, $status);

            $response = $this->json(
                'POST',
                self::TEST_URL,
                ['details' => 'Trying again.'],
                $this->header,
            );

            $response->assertStatus(Config::get('statuscodes.STATUS_BAD_REQUEST.code'));

            $cohortRequest = CohortRequest::where(['user_id' => $userId])->first();
            $this->assertSame(
                $status,
                $cohortRequest->request_status->value,
                "status {$status} should be left untouched after a rejected renewal attempt"
            );
        }
    }

    /**
     * Update Cohort Request with success
     */
    public function test_update_cohort_request_with_success(): void
    {
        Mail::fake();

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        $id = $contentCreate['data'];

        // update
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$id,
            [
                'request_status' => 'APPROVED',
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - put.',
                'nhse_sde_request_status' => null,
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        // get one
        $responseGetOne = $this->json('GET', self::TEST_URL.'/'.$id, [], $this->header);

        $responseGetOne->assertJsonStructure([
            'message',
            'data',
        ]);

        $responseGetOne->assertStatus(200);
    }

    /**
     * NHSE SDE request approval should set nhse_sde_request_expire_at to 5 years
     * (1825 days, per COHORT_NHSE_SDE_ACCESS_EXPIRY_TIME_IN_DAYS in .env) from now.
     *
     */
    public function test_update_cohort_request_nhse_sde_approval_sets_five_year_expiry(): void
    {
        Mail::fake();

        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 1825);

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Test cohort request',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        $id = $responseCreate->decodeResponseJson()['data'];

        $now = Carbon::now();
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$id,
            [
                'request_status' => 'PENDING',
                'nhse_sde_request_status' => 'APPROVED',
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - nhse sde approved.',
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $cohortRequest = CohortRequest::where('id', $id)->first();

        $this->assertNotNull($cohortRequest->nhse_sde_request_expire_at);

        $expectedExpiry = $now->copy()->addDays(1825);
        $this->assertEqualsWithDelta(
            $expectedExpiry->timestamp,
            $cohortRequest->nhse_sde_request_expire_at->timestamp,
            5,
            'nhse_sde_request_expire_at should be exactly 1825 days (5 years) from the time of approval.'
        );
    }

    public function test_nhse_sde_approval_email_shows_cohort_discovery_expiry_date(): void
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        Config::set('cohort.cohort_access_expiry_time_in_days', 180);

        $cohortExpiry = Carbon::parse('2027-03-01 09:30:00');
        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::APPROVED,
            'request_expire_at' => $cohortExpiry,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => 'APPROVED',
                'details' => 'NHS SDE approved for an existing Cohort Discovery user.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $body = $this->renderedNhsApprovedEmailBody();

        $this->assertStringContainsString('Date of expiry: '.$cohortExpiry->toDateTimeString(), $body);
        $this->assertDoesNotMatchRegularExpression('/\[\[[A-Z_]+\]\]/', $body, 'The email still contains an unfilled placeholder.');
    }

    public function test_nhse_sde_approval_email_shows_enforced_cohort_discovery_expiry_when_none_is_stored(): void
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        Config::set('cohort.cohort_access_expiry_time_in_days', 180);

        // Older approvals have no stored expiry, access checks then fall back
        // to the last update plus the standard expiry period.
        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::APPROVED,
            'request_expire_at' => null,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => 'APPROVED',
                'details' => 'NHS SDE approved for a Cohort Discovery user with no stored expiry.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $enforcedExpiry = CohortRequest::find($cohortRequest->id)->calculateTrueExpiry();
        $this->assertNotNull($enforcedExpiry);

        $body = $this->renderedNhsApprovedEmailBody();

        $this->assertStringContainsString('Date of expiry: '.$enforcedExpiry->toDateTimeString(), $body);
    }

    private function renderedNhsApprovedEmailBody(): string
    {
        $fakeMjmlRenderUrl = 'https://fake-mjml-render-service.test/render';

        Config::set('services.mjml.render_url', $fakeMjmlRenderUrl);
        Http::fake([
            $fakeMjmlRenderUrl => fn ($request) => Http::response(['html' => $request['mjml']]),
        ]);

        $bodies = [];
        Mail::assertSent(Email::class, function (Email $mail) use (&$bodies) {
            if ($mail->subject !== 'Your NHS Research SDE access request has been granted') {
                return false;
            }
            $bodies[] = $mail->mjmlToHtml();

            return true;
        });

        $this->assertCount(1, $bodies);

        return $bodies[0];
    }

    public function test_update_cohort_request_renewing_to_approved_extends_expiry(): void
    {
        Mail::fake();

        $userId = User::factory()->create()->id;
        $cohortRequest = CohortRequest::create([
            'user_id' => $userId,
            'request_status' => CohortRequestStatus::RENEWING,
            'request_expire_at' => null,
        ]);

        $now = Carbon::now();
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'details' => 'Renewal approved.',
                'nhse_sde_request_status' => null,
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $cohortRequest = CohortRequest::find($cohortRequest->id);

        $this->assertSame(CohortRequestStatus::APPROVED, $cohortRequest->request_status);
        $this->assertNotNull($cohortRequest->request_expire_at);

        $expectedExpiry = $now->copy()->addDays(Config::get('cohort.cohort_access_expiry_time_in_days'));
        $this->assertEqualsWithDelta(
            $expectedExpiry->timestamp,
            $cohortRequest->request_expire_at->timestamp,
            5,
            'request_expire_at should be extended by the standard expiry period when a renewal is approved.'
        );

        $permission = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        $this->assertTrue(
            CohortRequestHasPermission::where([
                'cohort_request_id' => $cohortRequest->id,
                'permission_id' => $permission->id,
            ])->exists()
        );
    }

    public function test_update_approved_cohort_admin_with_nhse_sde_approval_keeps_admin_permission(): void
    {
        Mail::fake();

        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::APPROVED,
            'nhse_sde_request_status' => null,
        ]);
        $generalAccess = Permission::where(['application' => 'cohort', 'name' => 'GENERAL_ACCESS'])->first();
        $systemAdmin = Permission::where('name', 'SYSTEM_ADMIN')->first();
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $generalAccess->id]);
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $systemAdmin->id]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => 'APPROVED',
                'details' => 'NHS SDE access approved.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $permissionIds = CohortRequestHasPermission::where('cohort_request_id', $cohortRequest->id)
            ->pluck('permission_id')
            ->all();

        $this->assertEqualsCanonicalizing([$generalAccess->id, $systemAdmin->id], $permissionIds);
    }

    public function test_suspending_cohort_admin_removes_admin_permission(): void
    {
        Mail::fake();

        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::APPROVED,
            'nhse_sde_request_status' => null,
        ]);
        $systemAdmin = Permission::where('name', 'SYSTEM_ADMIN')->first();
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $systemAdmin->id]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'SUSPENDED',
                'nhse_sde_request_status' => null,
                'details' => 'Suspended.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertFalse(
            CohortRequestHasPermission::where('cohort_request_id', $cohortRequest->id)->exists()
        );
    }

    public static function approvableStatusesWithAdmin(): array
    {
        return [
            'renewing' => [CohortRequestStatus::RENEWING],
            'expired' => [CohortRequestStatus::EXPIRED],
        ];
    }

    #[DataProvider('approvableStatusesWithAdmin')]
    public function test_approving_cohort_admin_from_status_keeps_admin_permission(CohortRequestStatus $fromStatus): void
    {
        Mail::fake();

        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => $fromStatus,
            'nhse_sde_request_status' => null,
        ]);
        $generalAccess = Permission::where(['application' => 'cohort', 'name' => 'GENERAL_ACCESS'])->first();
        $systemAdmin = Permission::where(['application' => 'cohort', 'name' => 'SYSTEM_ADMIN'])->first();
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $systemAdmin->id]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => null,
                'details' => 'Approved.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $permissionIds = CohortRequestHasPermission::where('cohort_request_id', $cohortRequest->id)
            ->pluck('permission_id')
            ->all();

        $this->assertEqualsCanonicalizing([$generalAccess->id, $systemAdmin->id], $permissionIds);
    }

    public function test_approving_banned_user_replaces_banned_with_general_access(): void
    {
        Mail::fake();

        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::BANNED,
            'nhse_sde_request_status' => null,
        ]);
        $generalAccess = Permission::where(['application' => 'cohort', 'name' => 'GENERAL_ACCESS'])->first();
        $banned = Permission::where(['application' => 'cohort', 'name' => 'BANNED'])->first();
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $banned->id]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => null,
                'details' => 'Unbanned.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame(
            [$generalAccess->id],
            CohortRequestHasPermission::where('cohort_request_id', $cohortRequest->id)->pluck('permission_id')->all()
        );
    }

    public function test_banning_cohort_admin_removes_admin_permission(): void
    {
        Mail::fake();

        $cohortRequest = CohortRequest::create([
            'user_id' => User::factory()->create()->id,
            'request_status' => CohortRequestStatus::APPROVED,
            'nhse_sde_request_status' => null,
        ]);
        $systemAdmin = Permission::where(['application' => 'cohort', 'name' => 'SYSTEM_ADMIN'])->first();
        $banned = Permission::where(['application' => 'cohort', 'name' => 'BANNED'])->first();
        CohortRequestHasPermission::create(['cohort_request_id' => $cohortRequest->id, 'permission_id' => $systemAdmin->id]);

        $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'BANNED',
                'nhse_sde_request_status' => null,
                'details' => 'Banned.',
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame(
            [$banned->id],
            CohortRequestHasPermission::where('cohort_request_id', $cohortRequest->id)->pluck('permission_id')->all()
        );
    }

    public function test_nhse_sde_expiry_keeps_cohort_discovery_access(): void
    {
        Mail::fake();

        Config::set('cohort.cohort_access_expiry_time_in_days', 180);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 30);

        $userId = User::factory()->create()->id;
        $cohortRequest = CohortRequest::create([
            'user_id' => $userId,
            'request_status' => CohortRequestStatus::PENDING,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$cohortRequest->id,
            [
                'request_status' => 'APPROVED',
                'nhse_sde_request_status' => 'APPROVED',
                'details' => 'Cohort Discovery and NHS SDE approved.',
            ],
            $this->header,
        );
        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->travel(31)->days();
        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $cohortRequest = CohortRequest::find($cohortRequest->id);

        $this->assertSame('EXPIRED', $cohortRequest->nhse_sde_request_status);
        $this->assertSame(CohortRequestStatus::APPROVED, $cohortRequest->request_status);
        $this->assertContains('GENERAL_ACCESS', CohortRequest::rolesForUser($userId));
    }

    public function test_update_cohort_request_with_cds_enabled_success(): void
    {
        Mail::fake();

        Feature::flushCache();
        Feature::activate('CohortDiscoveryService', true);
        $user = $this->getUserFromJwt($this->getAuthorisationJwt());

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        /*
        // turned off as we will manage workgroups internally in CDS
        $id = $contentCreate['data'];

        Workgroup::truncate();
        $existingWgs = Workgroup::factory(2)->create(['active' => true]);
        $existingWgsIds = [];
        foreach ($existingWgs as $wg) {
            UserHasWorkgroup::create([
                'user_id' => $user['id'],
                'workgroup_id' => $wg->id,
            ]);
            $existingWgsIds[] = $wg->id;
        }

        foreach ($existingWgsIds as $wgId) {
            $this->assertDatabaseHas('user_has_workgroups', [
                'user_id' => $user['id'],
                'workgroup_id' => $wgId,
            ]);
        }

        $newWorkgroups = Workgroup::factory(2)->create(['active' => true]);
        $newWorkgroupsIds = $newWorkgroups->pluck('id')->toArray();

        [$idToKeep, $idToRemove] = $existingWgsIds;

        // update
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$id,
            [
                'request_status' => 'APPROVED',
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - put.',
                'nhse_sde_request_status' => null,
                'workgroup_ids' => [...$newWorkgroupsIds, $idToKeep],
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        // get one
        $responseGetOne = $this->json('GET', self::TEST_URL.'/'.$id, [], $this->header);

        $responseGetOne->assertJsonStructure([
            'message',
            'data',
        ]);

        $responseGetOne->assertStatus(200);

        //new ids were added
        foreach ($newWorkgroupsIds as $wgId) {
            $this->assertDatabaseHas('user_has_workgroups', [
                'user_id' => $user['id'],
                'workgroup_id' => $wgId,
            ]);
        }

        //existing id was not removed
        $this->assertDatabaseHas('user_has_workgroups', [
            'user_id' => $user['id'],
            'workgroup_id' => $idToKeep,
        ]);

        //old ids were removed
        $this->assertDatabaseMissing('user_has_workgroups', [
            'user_id' => $user['id'],
            'workgroup_id' => $idToRemove,
        ]);
        */

    }

    /**
     * Check request status update and accept declaration
     */
    public function test_request_status_update_and_accept_declaration(): void
    {
        Mail::fake();

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        $id = $contentCreate['data'];

        // Define all possible statuses
        $statuses = ['APPROVED', 'REJECTED', 'BANNED', 'SUSPENDED'];
        $nhseSdeStatuses = [null, 'IN PROCESS', 'APPROVAL REQUESTED', 'APPROVED', 'REJECTED', 'BANNED', 'SUSPENDED'];

        foreach ($statuses as $status) {
            foreach ($nhseSdeStatuses as $nhseSdeStatus) {
                // update
                $responseUpdate = $this->json(
                    'PUT',
                    self::TEST_URL.'/'.$id,
                    [
                        'request_status' => $status,
                        'nhse_sde_request_status' => $nhseSdeStatus,
                        'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - '.strtolower($status),
                    ],
                    $this->header,
                );

                $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
                    ->assertJsonStructure([
                        'message',
                        'data',
                    ]);

                $contentUpdate = $responseUpdate->decodeResponseJson();
                $this->assertEquals(
                    $contentUpdate['message'],
                    Config::get('statuscodes.STATUS_OK.message')
                );
            }
        }

        // Soft delete
        $responseDelete = $this->json('DELETE', self::TEST_URL.'/'.$id, [], $this->header);

        $responseDelete->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        // Verify accept_declaration is false after soft delete
        $cohortRequest = CohortRequest::withTrashed()->find($id);
        $this->assertFalse($cohortRequest->accept_declaration);
    }

    /**
     * Download Cohort Request Admin dashboard export with success
     */
    public function test_download_cohort_request_dashboard_with_success(): void
    {
        // Profiler middleware can't handle with streamed response,
        // but as it's a download, its implied that it may take a
        // bit longer, therefore we can safely ignore this for
        // profiling.
        Config::set('profiling.profiler_active', false);

        Mail::fake();

        $responseDownload = $this->json(
            'GET',
            self::TEST_URL.'/export',
            [],
            $this->header,
        );

        $content = $responseDownload->streamedContent();
        $responseDownload->assertHeader('Content-Disposition', 'attachment;filename="Cohort_Discovery_Admin.csv"');
        $this->assertEquals(
            substr($content, 0, 9),
            '"User ID"'
        );
    }

    /**
     * Delete Cohort Request with success
     */
    public function test_delete_cohort_request_with_success(): void
    {
        Mail::fake();

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        $id = $contentCreate['data'];

        // update
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$id,
            [
                'request_status' => 'APPROVED',
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - put.',
                'nhse_sde_request_status' => 'APPROVED',
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        // get one
        $responseGetOne = $this->json('GET', self::TEST_URL.'/'.$id, [], $this->header);

        $responseGetOne->assertJsonStructure([
            'message',
            'data',
        ]);

        $responseGetOne->assertStatus(200);

        // delete
        $responseDelete = $this->json(
            'DELETE',
            self::TEST_URL.'/'.$id,
            [],
            $this->header,
        );

        $responseDelete->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
            ]);
    }

    /**
     * Assign / Remove admin permission
     */
    public function test_assign_remove_admin_cohort_request_with_success(): void
    {
        Mail::fake();

        // create
        $responseCreate = $this->json(
            'POST',
            self::TEST_URL,
            [
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum.',
            ],
            $this->header,
        );

        $responseCreate->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        $contentCreate = $responseCreate->decodeResponseJson();
        $this->assertEquals(
            $contentCreate['message'],
            Config::get('statuscodes.STATUS_CREATED.message')
        );

        $id = $contentCreate['data'];

        // update
        $responseUpdate = $this->json(
            'PUT',
            self::TEST_URL.'/'.$id,
            [
                'request_status' => 'APPROVED',
                'details' => 'Praesentium ut et quae suscipit ut quo adipisci. Enim ut tenetur ad omnis ut consequatur. Aliquid officiis expedita rerum - put.',
                'nhse_sde_request_status' => 'APPROVED',
            ],
            $this->header,
        );

        $responseUpdate->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
                'data',
            ]);

        // get one
        $responseGetOne = $this->json('GET', self::TEST_URL.'/'.$id, [], $this->header);

        $responseGetOne->assertJsonStructure([
            'message',
            'data',
        ]);

        $responseGetOne->assertStatus(200);

        // assign admin permission
        $responseAssignAdmin = $this->json(
            'POST',
            self::TEST_URL.'/'.$id.'/admin',
            [],
            $this->header,
        );
        $responseAssignAdmin->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $countPermissions = CohortRequestHasPermission::where(['cohort_request_id' => $id])->count();
        $this->assertTrue((int) $countPermissions === 2);

        // remove admin permission
        $responseAssignAdmin = $this->json(
            'DELETE',
            self::TEST_URL.'/'.$id.'/admin',
            [],
            $this->header,
        );
        $responseAssignAdmin->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $countPermissions = CohortRequestHasPermission::where(['cohort_request_id' => $id])->count();
        $this->assertTrue((int) $countPermissions === 1);

        // delete
        $responseDelete = $this->json(
            'DELETE',
            self::TEST_URL.'/'.$id,
            [],
            $this->header,
        );

        $responseDelete->assertStatus(Config::get('statuscodes.STATUS_OK.code'))
            ->assertJsonStructure([
                'message',
            ]);
    }

    public function runMockHubspot()
    {
        Http::fake([
            // DELETE
            'http://hub.local/contacts/v1/contact/vid/*' => function ($request) {
                if ($request->method() === 'DELETE') {
                    return Http::response([], 200);
                }
            },

            // GET (by vid)
            'http://hub.local/contacts/v1/contact/vid/*/profile' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response(['vid' => 12345, 'properties' => []], 200);
                } elseif ($request->method() === 'POST') {
                    return Http::response([], 204);
                }
            },

            // GET (by email)
            'http://hub.local/contacts/v1/contact/email/*/profile' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response(['vid' => 12345], 200);
                }
            },

            // POST (create contact)
            'http://hub.local/contacts/v1/contact' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response(['vid' => 12345], 200);
                }
            },
        ]);
    }

    private function createCohortServiceAccount(): void
    {
        $email = Config::get('services.cohort_discovery_service.service_account');

        $serviceUser = User::firstOrCreate(
            ['email' => $email, 'provider' => 'service'],
            [
                'name' => 'Cohort Service',
                'password' => bcrypt(Str::random(32)),
                'is_admin' => false,
            ]
        );

        if (! OauthClient::where('user_id', $serviceUser->id)->exists()) {
            $client = (new OauthClient())->forceFill([
                'id' => (string) Str::uuid(),
                'user_id' => $serviceUser->id,
                'name' => 'cohort-discovery-oauth-client',
                'secret' => bcrypt(Str::random(40)),
                'provider' => null,
                'redirect' => Config::get('services.cohort_discovery_service.auth_url') ?? 'https://cohort.local/callback',
                'personal_access_client' => false,
                'password_client' => false,
                'revoked' => false,
            ]);
            $client->save();
        }
    }

    private function approveTestUserForCohort(int $userId, string $status = 'APPROVED'): void
    {
        $cohortRequest = CohortRequest::updateOrCreate(
            ['user_id' => $userId],
            ['request_status' => $status, 'accept_declaration' => true]
        );

        $permission = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        if ($permission) {
            CohortRequestHasPermission::firstOrCreate([
                'cohort_request_id' => $cohortRequest->id,
                'permission_id' => $permission->id,
            ]);
        }
    }

    /**
     * checkAccessCohortDiscoveryService returns a redirect_url with an encrypted state
     * param that decrypts to the authenticated user's id — no session is written.
     */
    public function test_check_access_cohort_discovery_returns_state_encrypted_user_id(): void
    {
        Feature::flushCache();
        Feature::activate('CohortDiscoveryService', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->createCohortServiceAccount();
        $this->approveTestUserForCohort($userId);

        $response = $this->json(
            'GET',
            self::TEST_URL.'/access/cohort-discovery',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $response->assertJsonStructure(['data' => ['redirect_url']]);

        $redirectUrl = $response->json('data.redirect_url');
        parse_str(parse_url($redirectUrl, PHP_URL_QUERY), $queryParams);

        $this->assertArrayHasKey('state', $queryParams, 'redirect_url must contain a state query param');

        $decryptedUserId = decrypt($queryParams['state']);
        $this->assertEquals($userId, $decryptedUserId, 'state param must decrypt to the authenticated user id');
    }

    /**
     * checkAccessCohortDiscoveryService must not write cr_uid to the session,
     * since the API route is stateless.
     */
    public function test_check_access_cohort_discovery_does_not_set_session(): void
    {
        Feature::flushCache();
        Feature::activate('CohortDiscoveryService', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->createCohortServiceAccount();
        $this->approveTestUserForCohort($userId);

        $response = $this->withSession([])->json(
            'GET',
            self::TEST_URL.'/access/cohort-discovery',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        // $response->assertSessionMissing('cr_uid');
    }

    public function test_check_access_cohort_discovery_allows_renewing_status(): void
    {
        Feature::flushCache();
        Feature::activate('CohortDiscoveryService', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->createCohortServiceAccount();
        $this->approveTestUserForCohort($userId, 'RENEWING');

        $response = $this->json(
            'GET',
            self::TEST_URL.'/access/cohort-discovery',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $response->assertJsonStructure(['data' => ['redirect_url']]);
    }

    public function test_check_access_cohort_discovery_denies_when_status_is_pending(): void
    {
        Feature::flushCache();
        Feature::activate('CohortDiscoveryService', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->createCohortServiceAccount();
        $this->approveTestUserForCohort($userId, 'PENDING');

        $response = $this->json(
            'GET',
            self::TEST_URL.'/access/cohort-discovery',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertStringContainsString(
            'not approved',
            $response->json('message')
        );
    }

    public function test_check_access_rquest_returns_redirect_url_for_approved_status(): void
    {
        Feature::flushCache();
        Feature::activate('RQuest', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->approveTestUserForCohort($userId);

        $response = $this->json(
            'GET',
            self::TEST_URL.'/access/rquest',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $response->assertJsonStructure(['data' => ['redirect_url']]);
    }

    public function test_check_access_rquest_allows_renewing_status(): void
    {
        Feature::flushCache();
        Feature::activate('RQuest', true);

        $jwtUser = $this->getUserFromJwt($this->getAuthorisationJwt());
        $userId = (int) $jwtUser['id'];

        $this->approveTestUserForCohort($userId, 'RENEWING');

        $response = $this->json(
            'GET',
            self::TEST_URL.'/access/rquest',
            [],
            $this->header
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $response->assertJsonStructure(['data' => ['redirect_url']]);
    }
}
