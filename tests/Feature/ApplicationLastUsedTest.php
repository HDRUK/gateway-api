<?php

namespace Tests\Feature;

use App\Models\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

/**
 * applications.last_used_at records an integration's latest authenticated
 * API call, stamped by JwtMiddleware once its credentials are verified.
 */
class ApplicationLastUsedTest extends TestCase
{
    use Authorization;
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const URL = '/_test/application-last-used';

    private Application $integration;

    private array $integrationHeader;

    protected function setUp(): void
    {
        $this->commonSetUp();

        // Exercise the middleware itself, not any one endpoint's permissions.
        Route::middleware('jwt.verify')->get(self::URL, fn () => response()->json(['ok' => true]));

        $this->integration = Application::where('id', 1)->first();

        DB::table('applications')->where('id', $this->integration->id)->update(['last_used_at' => null]);

        $this->integrationHeader = [
            'Accept' => 'application/json',
            'x-application-id' => $this->integration->app_id,
            'x-client-id' => $this->integration->client_id,
        ];
    }

    private function lastUsedAt(): ?string
    {
        return DB::table('applications')->where('id', $this->integration->id)->value('last_used_at');
    }

    public function test_an_authenticated_integration_call_records_last_used_at(): void
    {
        $this->freezeSecond();

        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);

        $this->assertEquals(now()->toDateTimeString(), $this->lastUsedAt());
    }

    public function test_invalid_credentials_do_not_record_last_used_at(): void
    {
        $header = array_merge($this->integrationHeader, ['x-client-id' => 'not-the-client-id']);

        $this->json('GET', self::URL, [], $header)->assertStatus(401);

        $this->assertNull($this->lastUsedAt());
    }

    /**
     * Busy integrations mustn't write to their row on every request - a
     * repeat call inside the window leaves the stamp alone.
     */
    public function test_repeat_calls_within_the_window_do_not_rewrite_last_used_at(): void
    {
        $this->freezeSecond();
        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);
        $first = $this->lastUsedAt();

        $this->travel(Application::LAST_USED_RESOLUTION_MINUTES - 1)->minutes();
        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);

        $this->assertEquals($first, $this->lastUsedAt());
    }

    public function test_a_call_after_the_window_advances_last_used_at(): void
    {
        $this->freezeSecond();
        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);

        $this->travel(Application::LAST_USED_RESOLUTION_MINUTES + 1)->minutes();
        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);

        $this->assertEquals(now()->toDateTimeString(), $this->lastUsedAt());
    }

    /**
     * updated_at means "the integration's configuration changed" - usage
     * alone mustn't move it.
     */
    public function test_recording_usage_does_not_touch_updated_at(): void
    {
        $before = DB::table('applications')->where('id', $this->integration->id)->value('updated_at');

        $this->travel(1)->hours();
        $this->json('GET', self::URL, [], $this->integrationHeader)->assertStatus(200);

        $this->assertNotNull($this->lastUsedAt());
        $this->assertEquals($before, DB::table('applications')->where('id', $this->integration->id)->value('updated_at'));
    }
}
