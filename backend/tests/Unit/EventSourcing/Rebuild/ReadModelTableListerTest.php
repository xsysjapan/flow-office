<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use Tests\TestCase;

/**
 * Projectorがリレーション経由(->roles()->create 等)で書くテーブルも一覧に含まれること。
 */
class ReadModelTableListerTest extends TestCase
{
    public function test_リレーション経由で書くテーブルも拾う(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('device_roles', $tables);
        $this->assertArrayHasKey('device_scopes', $tables);
        $this->assertContains('Device/Projectors/DeviceProjector.php', $tables['device_roles']);
        $this->assertContains('Device/Projectors/DeviceProjector.php', $tables['device_scopes']);

        $this->assertArrayHasKey('attendance_breaks', $tables);
        $this->assertArrayHasKey('attendance_leave_segments', $tables);
        $this->assertContains('Attendance/Projectors/AttendanceDayProjector.php', $tables['attendance_breaks']);
        $this->assertContains('Attendance/Projectors/AttendanceDayProjector.php', $tables['attendance_leave_segments']);
    }

    public function test_付与ルール・付与表の6つの表は作り直しの対象に入る(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        foreach (['paid_leave_grant_rules', 'paid_leave_grant_rule_steps', 'paid_leave_grant_policies', 'paid_leave_proportional_grant_policies', 'special_leave_grant_rules', 'special_leave_grant_rule_steps'] as $grantTable) {
            $this->assertArrayHasKey($grantTable, $tables);
        }
    }

    public function test_参照マスタ・認証情報は一覧に含まれず書き込み先は含まれる(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        foreach (['features', 'permissions', 'permission_scope_types', 'system_settings', 'user_credentials', 'stored_events', 'snapshots'] as $master) {
            $this->assertArrayNotHasKey($master, $tables);
        }
        foreach (['device_roles', 'users', 'roles', 'permission_role'] as $written) {
            $this->assertArrayHasKey($written, $tables);
        }
    }
}
