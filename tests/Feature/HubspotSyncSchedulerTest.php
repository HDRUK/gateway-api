<?php

namespace Tests\Feature;

use App\Models\User;
use Hdruk\LaravelHubspotManager\Jobs\SyncContactToHubspot;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\TestCase;

/**
 * Nightly safety net for HubSpot: re-sends every user, catching
 * changes that no model event or queueHubspotSync() call reported, such as
 * bulk updates or a Team role change made somewhere we don't hook into.
 *
 */
class HubspotSyncSchedulerTest extends TestCase
{
    public function test_the_scheduler_route_queues_a_hubspot_sync_for_every_user(): void
    {
        Feature::activate('HubspotEnabled');
        $this->app['env'] = 'prod';

        $this->get('/api/scheduler/hubspot_sync')->assertOk();

        Queue::assertPushed(SyncContactToHubspot::class, User::count());
    }

    public function test_the_scheduler_route_queues_nothing_while_hubspot_sync_is_off(): void
    {
        Feature::deactivate('HubspotEnabled');

        $this->get('/api/scheduler/hubspot_sync')->assertOk();

        Queue::assertNotPushed(SyncContactToHubspot::class);
    }
}
