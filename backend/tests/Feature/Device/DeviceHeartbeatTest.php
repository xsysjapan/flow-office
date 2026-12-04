<?php

namespace Tests\Feature\Device;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Http\Resources\DeviceResource;
use App\Models\Device;
use App\Models\DeviceHeartbeat;
use App\Models\DeviceOwnerType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 端末の疎通確認(heartbeat)の状態は `device_heartbeats` に置く(docs/changesets/20261204-release-migration-rehearsal-fixes 論点2)。
 * ReadModel(`devices`)ではないので、作り直しで消えず、作り直しの対象(ReadModelTableLister)にも入らない。
 */
class DeviceHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_04_000010_create_device_heartbeats_table.php';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sharedDevice(): Device
    {
        return Device::factory()->create(['owner_type' => DeviceOwnerType::ORGANIZATION_SHARED]);
    }

    public function test_the_heartbeat_writes_the_device_heartbeats_row_and_not_devices(): void
    {
        Carbon::setTestNow('2026-12-04 09:00:00');
        $device = $this->sharedDevice();
        Sanctum::actingAs($device, ['recorder:punch']);

        $this->postJson('/api/devices/heartbeat', ['app_version' => '1.2.3'])->assertSuccessful();

        $this->assertDatabaseHas('device_heartbeats', ['device_id' => $device->id, 'app_version' => '1.2.3']);
        $this->assertSame('2026-12-04 09:00:00', DB::table('device_heartbeats')->where('device_id', $device->id)->value('last_seen_at'));
        $this->assertFalse(Schema::hasColumn('devices', 'last_seen_at'));
        $this->assertFalse(Schema::hasColumn('devices', 'app_version'));
    }

    public function test_a_heartbeat_without_app_version_keeps_the_previous_one_and_updates_the_time(): void
    {
        $device = $this->sharedDevice();
        Sanctum::actingAs($device, ['recorder:punch']);

        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->postJson('/api/devices/heartbeat', ['app_version' => '1.2.3'])->assertSuccessful();
        Carbon::setTestNow('2026-12-04 09:00:00');
        $this->postJson('/api/devices/heartbeat')->assertSuccessful();

        $row = DeviceHeartbeat::query()->findOrFail($device->id);
        $this->assertSame('1.2.3', $row->app_version);
        $this->assertSame('2026-12-04 09:00:00', $row->last_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, DeviceHeartbeat::query()->count());
    }

    public function test_the_device_resource_shows_the_heartbeat_values(): void
    {
        $device = $this->sharedDevice();
        DeviceHeartbeat::query()->create(['device_id' => $device->id, 'last_seen_at' => '2026-12-04 08:30:00', 'app_version' => '2.0.0']);

        $array = (new DeviceResource($device->load('heartbeat')))->toArray(Request::create('/'));

        $this->assertSame('2.0.0', $array['app_version']);
        $this->assertSame(Carbon::parse('2026-12-04 08:30:00')->toIso8601String(), $array['last_seen_at']);
    }

    public function test_a_rebuild_of_devices_keeps_the_heartbeat_rows(): void
    {
        $device = $this->sharedDevice();
        DeviceHeartbeat::query()->create(['device_id' => $device->id, 'last_seen_at' => '2026-12-04 08:30:00', 'app_version' => '2.0.0']);

        // 作り直しは devices を空にして再生する(イベントの無い端末は戻らない)。疎通確認の行は残る。
        app(ReadModelRebuilder::class)->rebuild(false);

        $this->assertSame(0, DB::table('devices')->count());
        $this->assertDatabaseHas('device_heartbeats', ['device_id' => $device->id, 'app_version' => '2.0.0']);
    }

    public function test_the_heartbeat_table_is_not_a_read_model_table(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('devices', $tables);
        $this->assertArrayNotHasKey('device_heartbeats', $tables);
    }

    public function test_the_migration_moves_the_existing_values_into_device_heartbeats(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $withBoth = Device::factory()->create();
        $versionOnly = Device::factory()->create();
        $none = Device::factory()->create();
        DB::table('devices')->where('id', $withBoth->id)->update(['last_seen_at' => '2026-12-03 07:15:00', 'app_version' => '2.0.0']);
        DB::table('devices')->where('id', $versionOnly->id)->update(['app_version' => '1.0.0']);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('devices', 'last_seen_at'));
        $this->assertFalse(Schema::hasColumn('devices', 'app_version'));
        $this->assertSame('2026-12-03 07:15:00', DB::table('device_heartbeats')->where('device_id', $withBoth->id)->value('last_seen_at'));
        $this->assertSame('2.0.0', DB::table('device_heartbeats')->where('device_id', $withBoth->id)->value('app_version'));
        $this->assertSame('1.0.0', DB::table('device_heartbeats')->where('device_id', $versionOnly->id)->value('app_version'));
        $this->assertDatabaseMissing('device_heartbeats', ['device_id' => $none->id]);
        $this->assertSame(2, DB::table('device_heartbeats')->count());
    }

    public function test_the_migration_down_puts_the_values_back_on_devices(): void
    {
        $device = $this->sharedDevice();
        DeviceHeartbeat::query()->create(['device_id' => $device->id, 'last_seen_at' => '2026-12-03 07:15:00', 'app_version' => '2.0.0']);

        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $this->assertFalse(Schema::hasTable('device_heartbeats'));
        $this->assertSame('2.0.0', DB::table('devices')->where('id', $device->id)->value('app_version'));
        $this->assertSame('2026-12-03 07:15:00', DB::table('devices')->where('id', $device->id)->value('last_seen_at'));
    }
}
