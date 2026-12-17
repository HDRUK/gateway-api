<?php

namespace Tests\Unit;

use Config;
use Tests\TestCase;
use App\Enums\CohortRequestStatus;
use App\Jobs\SendEmailJob;
use App\Mail\Email;
use App\Jobs\TermExtraction;
use App\Jobs\LinkageExtraction;
use App\Models\Permission;
use App\Models\CohortRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\MockExternalApis;
use Illuminate\Support\Facades\Mail;
use App\Models\CohortRequestHasPermission;

class CohortUserExpiryTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const NHS_SDE_EXPIRED_SUBJECT = 'Your NHS Research SDE access has expired';
    private const COHORT_DISCOVERY_EXPIRED_SUBJECT = 'Your Cohort Discovery access has expired';

    public function setUp(): void
    {
        $this->commonSetUp();

        Queue::fake([
            LinkageExtraction::class,
            TermExtraction::class,
            SendEmailJob::class,
        ]);
    }

    public function test_it_can_run(): void
    {
        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);
    }

    public function test_it_can_expire_requests(): void
    {
        Mail::fake();

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(181),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(181);
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'EXPIRED',
        ]);

        $this->assertDatabaseHas('cohort_request_logs', [
            'user_id' => 1,
            'details' => 'Access expired',
            'request_status' => 'EXPIRED',
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->assertDatabaseMissing('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_it_doesnt_expire_valid_requests(): void
    {
        Mail::fake();

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(100),
        ]);
        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(100);
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->assertDatabaseHas('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_it_can_expire_renewing_requests(): void
    {
        Mail::fake();

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => CohortRequestStatus::RENEWING,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(181),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(181);
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'EXPIRED',
        ]);

        $this->assertDatabaseHas('cohort_request_logs', [
            'user_id' => 1,
            'details' => 'Access expired',
            'request_status' => 'EXPIRED',
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->assertDatabaseMissing('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_it_doesnt_expire_valid_renewing_requests(): void
    {
        Mail::fake();

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => CohortRequestStatus::RENEWING,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(100),
        ]);
        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(100);
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'RENEWING',
            'request_expire_at' => null,
            'nhse_sde_request_status' => 'APPROVAL REQUESTED',
        ]);

        $this->assertDatabaseHas('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_it_sends_warning_email_when_renewing_request_nearing_expiry(): void
    {
        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => CohortRequestStatus::RENEWING,
            'nhse_sde_request_status' => null,
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(179),
        ]);

        // updated_at + 180 days = now + 1 day; diff = 1; 1 is in the warning window [1,7,14]
        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(179);
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        Queue::assertPushed(SendEmailJob::class, 1);

        // Status should NOT have changed to EXPIRED
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'RENEWING',
        ]);
    }

    public function test_approved_and_renewing_requests_are_both_watched_in_same_run(): void
    {
        Mail::fake();

        $approved = CohortRequest::create([
            'user_id' => 1,
            'request_status' => CohortRequestStatus::APPROVED,
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(181),
        ]);
        $approvedRecord = CohortRequest::find($approved->id);
        $approvedRecord->updated_at = Carbon::now()->subDays(181);
        $approvedRecord->save();

        $renewing = CohortRequest::create([
            'user_id' => 1,
            'request_status' => CohortRequestStatus::RENEWING,
            'request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(181),
        ]);
        $renewingRecord = CohortRequest::find($renewing->id);
        $renewingRecord->updated_at = Carbon::now()->subDays(181);
        $renewingRecord->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $approved->id,
            'request_status' => 'EXPIRED',
        ]);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $renewing->id,
            'request_status' => 'EXPIRED',
        ]);
    }

    public function test_it_can_expire_nhse_sde_requests(): void
    {
        Config::set('cohort.cohort_access_expiry_time_in_days', 50);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(401),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(10); // standard: well within its own 50-day window
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(401); // NHSE SDE access expired (past its own 400-day window)
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'nhse_sde_request_status' => 'EXPIRED',
            'request_status' => 'APPROVED', // standard access untouched
        ]);

        $this->assertDatabaseHas('cohort_request_logs', [
            'user_id' => 1,
            'details' => 'Access expired',
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'EXPIRED',
        ]);

        $this->assertDatabaseHas('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_it_doesnt_expire_valid_nhse_sde_requests(): void
    {
        Mail::fake();

        Config::set('cohort.cohort_access_expiry_time_in_days', 50);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(100),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(10);
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(100);
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'nhse_sde_request_status' => 'APPROVED',
            'request_status' => 'APPROVED',
        ]);

        $this->assertDatabaseHas('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_nhse_sde_expiry_does_not_affect_standard_request(): void
    {
        Config::set('cohort.cohort_access_expiry_time_in_days', 50);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(401),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(10); // standard NOT expired (within its own 50-day window)
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(401); // NHSE SDE expired (past its own 400-day window)
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        // NHSE SDE should be expired, standard should remain APPROVED
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'EXPIRED',
        ]);
    }

    public function test_standard_expiry_does_not_affect_nhse_sde_request(): void
    {
        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(181),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(181); // standard expired
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(100); // NHSE SDE NOT expired
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        // Standard should be expired, NHSE SDE should remain APPROVED
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'EXPIRED',
            'nhse_sde_request_status' => 'APPROVED',
        ]);
    }

    public function test_it_sends_warning_email_when_standard_request_nearing_expiry(): void
    {
        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => null,
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(179),
        ]);

        // updated_at + 180 days = now + 1 day; diff = 1; 1 is in the warning window [1,7,14]
        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(179);
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        Queue::assertPushed(SendEmailJob::class, 1);

        // Status should NOT have changed to EXPIRED
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'APPROVED',
        ]);
    }

    public function test_it_sends_warning_email_when_nhse_sde_request_nearing_expiry(): void
    {
        Config::set('cohort.cohort_access_expiry_time_in_days', 50);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'created_at' => Carbon::now()->subDays(399),
        ]);

        // Make standard not in window and NHSE SDE in window (1 day left of its
        // own 400-day window) to isolate the test.
        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(10); // standard: 40 days left, not in warning
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(399); // NHSE SDE: 1 day left, in warning
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        Queue::assertPushed(SendEmailJob::class, 1);

        // Neither status should have changed to EXPIRED
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
        ]);
    }

    public function test_it_skips_nhse_sde_check_when_no_dates_are_set(): void
    {
        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
            'nhse_sde_updated_at' => null,
            'created_at' => Carbon::now()->subDays(100),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(100);
        $cr->save();

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        // No NHSE SDE dates — should never touch nhse_sde_request_status
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'nhse_sde_request_status' => 'APPROVED',
        ]);

        Queue::assertNothingPushed();
    }

    public function test_explicit_nhse_sde_expire_at_date_triggers_expiry(): void
    {
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => 'APPROVED',
            'nhse_sde_request_status' => 'APPROVED',
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => Carbon::now()->subDay(),
            'created_at' => Carbon::now()->subDays(10),
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = Carbon::now()->subDays(10);
        $cr->nhse_sde_updated_at = Carbon::now()->subDays(10); // time-based expiry is ~390 days away
        $cr->save();

        $perms = Permission::where([
            'application' => 'cohort',
            'name' => 'GENERAL_ACCESS',
        ])->first();

        CohortRequestHasPermission::create([
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        // Explicit nhse_sde_request_expire_at was yesterday → must expire even though
        // nhse_sde_updated_at + 400 days is still far in the future.
        $this->assertDatabaseHas('cohort_requests', [
            'id' => $req->id,
            'nhse_sde_request_status' => 'EXPIRED',
            'request_status' => 'APPROVED',
        ]);

        $this->assertDatabaseHas('cohort_request_has_permissions', [
            'cohort_request_id' => $req->id,
            'permission_id' => $perms->id,
        ]);
    }

    public function test_nhse_sde_expiry_sends_the_nhs_sde_expired_email(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 09:00:00'));
        Config::set('cohort.cohort_access_expiry_time_in_days', 50);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $this->cohortRequestWith(
            requestStatus: 'APPROVED',
            updatedAt: Carbon::now()->subDays(10),
            nhseSdeStatus: 'APPROVED',
            nhseSdeUpdatedAt: Carbon::now()->subDays(401),
        );

        $emails = $this->runExpiryAndCollectEmails();

        $this->assertSame([self::NHS_SDE_EXPIRED_SUBJECT], array_column($emails, 'subject'));
        $body = $emails[0]['body'];
        $this->assertStringContainsString('Your access to the NHS Research SDE datasets within Cohort Discovery Service has expired', $body);
        $this->assertStringContainsString('Date of expiry: 2026-12-16 09:00:00', $body);
    }

    public function test_cohort_discovery_expiry_still_sends_the_cohort_discovery_expired_email(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 09:00:00'));
        Config::set('cohort.cohort_access_expiry_time_in_days', 180);

        $this->cohortRequestWith(
            requestStatus: 'APPROVED',
            updatedAt: Carbon::now()->subDays(181),
            nhseSdeStatus: null,
            nhseSdeUpdatedAt: null,
        );

        $emails = $this->runExpiryAndCollectEmails();

        $this->assertSame([self::COHORT_DISCOVERY_EXPIRED_SUBJECT], array_column($emails, 'subject'));
    }

    public function test_both_accesses_expiring_together_send_both_expired_emails(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 09:00:00'));
        Config::set('cohort.cohort_access_expiry_time_in_days', 180);
        Config::set('cohort.cohort_nhse_sde_access_expiry_time_in_days', 400);

        $this->cohortRequestWith(
            requestStatus: 'APPROVED',
            updatedAt: Carbon::now()->subDays(181),
            nhseSdeStatus: 'APPROVED',
            nhseSdeUpdatedAt: Carbon::now()->subDays(401),
        );

        $emails = $this->runExpiryAndCollectEmails();

        $this->assertEqualsCanonicalizing(
            [self::COHORT_DISCOVERY_EXPIRED_SUBJECT, self::NHS_SDE_EXPIRED_SUBJECT],
            array_column($emails, 'subject'),
        );
    }

    private function cohortRequestWith(string $requestStatus, Carbon $updatedAt, ?string $nhseSdeStatus, ?Carbon $nhseSdeUpdatedAt): void
    {
        $req = CohortRequest::create([
            'user_id' => 1,
            'request_status' => $requestStatus,
            'nhse_sde_request_status' => $nhseSdeStatus,
            'request_expire_at' => null,
            'nhse_sde_request_expire_at' => null,
        ]);

        $cr = CohortRequest::find($req->id);
        $cr->updated_at = $updatedAt;
        $cr->nhse_sde_updated_at = $nhseSdeUpdatedAt;
        $cr->save();
    }

    /**
     * @return list<array{subject: string, body: string}>
     */
    private function runExpiryAndCollectEmails(): array
    {
        Queue::fake([LinkageExtraction::class, TermExtraction::class]);
        Mail::fake();

        $fakeMjmlRenderUrl = 'https://fake-mjml-render-service.test/render';
        Config::set('services.mjml.render_url', $fakeMjmlRenderUrl);
        Http::fake([
            $fakeMjmlRenderUrl => fn ($request) => Http::response(['html' => $request['mjml']]),
        ]);

        $this->artisan('app:cohort-user-expiry')->assertExitCode(0);

        $emails = [];
        Mail::assertSent(Email::class, function (Email $mail) use (&$emails) {
            $emails[] = ['subject' => $mail->subject, 'body' => $mail->mjmlToHtml()];

            return true;
        });

        return $emails;
    }
}
