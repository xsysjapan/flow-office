<?php

namespace Tests\Feature\Device;

use App\Models\Device;
use App\Models\DeviceHeartbeat;
use App\Models\DeviceStatus;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

class DeviceHealthCheckCommandTest extends TestCase
{
    use RefreshDatabase;

    /** 疎通確認の行つきで端末を作る(最終通信は device_heartbeats に置く。null なら行を作らない)。 */
    private function device(string $name, ?Carbon $lastSeen, string $status = DeviceStatus::ACTIVE): Device
    {
        $device = Device::factory()->create(['name' => $name, 'status' => $status]);
        if ($lastSeen !== null) {
            DeviceHeartbeat::query()->create(['device_id' => $device->id, 'last_seen_at' => $lastSeen]);
        }

        return $device;
    }

    public function test_it_reports_devices_with_no_recent_heartbeat(): void
    {
        $this->device('疎通中の端末', Carbon::now());
        $this->device('疎通が途絶えた端末', Carbon::now()->subHours(72));

        $this->artisan('devices:health-check', ['--stale-after-hours' => 48])
            ->expectsOutputToContain('疎通が途絶えた端末')
            ->assertExitCode(0);
    }

    public function test_a_device_that_never_sent_a_heartbeat_is_reported_as_never_connected(): void
    {
        $this->device('一度も通信していない端末', null);

        $this->artisan('devices:health-check', ['--stale-after-hours' => 48])
            ->expectsOutputToContain('(一度も通信なし)')
            ->assertExitCode(0);
    }

    public function test_it_reports_nothing_when_all_devices_are_healthy(): void
    {
        $this->device('端末', Carbon::now());

        $this->artisan('devices:health-check')
            ->expectsOutputToContain('疎通が途絶えている端末はありません。')
            ->assertExitCode(0);
    }

    public function test_it_queues_a_notification_when_devices_are_stale(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));

        $this->device('疎通が途絶えた端末', Carbon::now()->subHours(72));

        $this->artisan('devices:health-check', ['--stale-after-hours' => 48])->assertExitCode(0);

        $notification = EloquentStoredEvent::query()
            ->where('event_class', 'notification.queued')
            ->latest('id')
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame('端末の疎通が途絶えています', $notification->event_properties['title']);
        $this->assertStringContainsString('疎通が途絶えた端末', $notification->event_properties['summary']);
    }

    public function test_it_does_not_queue_a_notification_when_all_devices_are_healthy(): void
    {
        $this->device('端末', Carbon::now());

        $this->artisan('devices:health-check')->assertExitCode(0);

        $this->assertSame(0, EloquentStoredEvent::query()->where('event_class', 'notification.queued')->count());
    }
}
