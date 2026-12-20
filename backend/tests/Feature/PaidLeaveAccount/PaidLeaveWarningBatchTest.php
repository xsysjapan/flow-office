<?php

namespace Tests\Feature\PaidLeaveAccount;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeave\Commands\WarnExpiringPaidLeave;
use App\Domain\PaidLeave\Commands\WarnFiveDayObligation;
use App\Domain\PaidLeaveAccount\Commands\CancelPaidLeaveUsage;
use App\Domain\PaidLeaveAccount\Commands\ConfirmPaidLeaveUsage;
use App\Domain\PaidLeaveAccount\Commands\DesignatePaidLeaveUsage;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\PaidLeaveAccount\Commands\RevokePaidLeaveGrant;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\PaidLeaveGrant;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * UC-P005: 有給消滅警告を出す(バッチ) / UC-P006: 年5日取得義務を警告する(バッチ)。
 *
 * `paid-leave:grant-scheduled`(旧`GrantScheduledPaidLeaveHandler`、日次全件評価バッチ)の
 * 廃止(docs/changesets/20260906-paid-leave-schedule-assessment/spec.md Phase C・論点10)に
 * 伴い、`tests/Feature/PaidLeaveAccount/PaidLeaveScheduledBatchTest.php`から
 * `WarnExpiringPaidLeave`/`WarnFiveDayObligation`(いずれも本変更セットの対象外、無変更で
 * 存続)のテストのみをこのファイルへ引き継ぐ。付与Schedule関連のテストは
 * `tests/Feature/PaidLeaveSchedule/RollPaidLeaveSchedulesCommandTest.php`へ移行した。
 *
 * 付与・消化はイベント経由で作る(付与は`GrantPaidLeave`、消化は申請・承認APIで作る。
 * 残数・使用日数のReadModelを直接作成しない)。
 */
class PaidLeaveWarningBatchTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    public function test_warn_expiring_notifies_and_marks_grants_within_the_warning_window(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        $expiringSoonId = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2024-08-10', '2026-10-01', 10.0, null));
        $expiringLaterId = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-08-10', '2028-08-10', 10.0, null));
        $this->approvedLeave($employee, $approver, '2026-07-06');
        $this->approvedLeave($employee, $approver, '2026-07-07');

        $count = app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave($today->toDateString()));

        $this->assertSame(1, $count);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($expiringSoonId)->expiry_warned_at);
        $this->assertNull(PaidLeaveGrant::query()->findOrFail($expiringLaterId)->expiry_warned_at);
    }

    public function test_warn_expiring_determines_each_users_today_using_their_own_timezone_not_the_company_default(): void
    {
        // UTC 2026-08-10 03:00は、Asia/Tokyo(UTC+9)では2026-08-10 12:00(8/10)だが、
        // America/Los_Angeles(夏時間UTC-7)では2026-08-09 20:00(8/9)であり、日付が
        // ユーザーごとに異なる。asOfを渡さない場合、会社既定のタイムゾーン(Asia/Tokyo)を
        // 全員に適用するのではなく、各社員の`users.timezone`基準の「今日」で
        // 期限切れ判定できていることを確認する(同じexpires_onでも扱いが変わる)。
        $tokyoUser = User::factory()->create(['timezone' => 'Asia/Tokyo']);
        $laUser = User::factory()->create(['timezone' => 'America/Los_Angeles']);
        $approver = $this->createApprover();

        // Tokyoの「今日」(8/10)からはすでに過ぎているため対象外になるが、
        // LAの「今日」(8/9)からはちょうど当日(下限境界)のため対象になる。
        $tokyoGrantId = app(CommandBus::class)->dispatch(new GrantPaidLeave($tokyoUser->id, '2024-08-10', '2026-08-09', 10.0, null));
        $laGrantId = app(CommandBus::class)->dispatch(new GrantPaidLeave($laUser->id, '2024-08-10', '2026-08-09', 10.0, null));
        $this->approvedLeave($tokyoUser, $approver, '2026-05-11');
        $this->approvedLeave($tokyoUser, $approver, '2026-05-12');
        $this->approvedLeave($laUser, $approver, '2026-05-11');
        $this->approvedLeave($laUser, $approver, '2026-05-12');

        $this->travelTo(Carbon::parse('2026-08-10 03:00:00', 'UTC'));
        $count = app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave);

        $this->assertSame(1, $count);
        $this->assertNull(PaidLeaveGrant::query()->findOrFail($tokyoGrantId)->expiry_warned_at);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($laGrantId)->expiry_warned_at);
    }

    public function test_warn_expiring_does_not_renotify_an_already_warned_grant(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2024-08-10', '2026-10-01', 10.0, null));
        $this->approvedLeave($employee, $approver, '2026-07-06');
        $this->approvedLeave($employee, $approver, '2026-07-07');

        // 先に8/1時点で警告済みにする(警告の記録はWarnExpiringPaidLeaveのイベントで行う)。
        $this->assertSame(1, app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave('2026-08-01')));

        $count = app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave($today->toDateString()));

        $this->assertSame(0, $count);
    }

    public function test_warn_five_day_obligation_warns_when_usage_is_insufficient_near_the_deadline(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        $grantId = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-09-01', '2027-08-31', 10.0, null));
        $this->approvedLeave($employee, $approver, '2026-06-01');
        $this->approvedLeave($employee, $approver, '2026-06-02');

        $count = app(CommandBus::class)->dispatch(new WarnFiveDayObligation($today->toDateString()));

        $this->assertSame(1, $count);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($grantId)->five_day_obligation_warned_at);
    }

    public function test_warn_five_day_obligation_uses_calendar_days_across_user_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-09 00:00:00', 'Asia/Tokyo'));
        $employee = User::factory()->create(['timezone' => 'Asia/Tokyo']);
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-10-08', '2027-10-08', 10.0, null));

        try {
            $this->assertSame(1, app(CommandBus::class)->dispatch(new WarnFiveDayObligation));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_warn_five_day_obligation_skips_when_five_days_are_already_used(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-09-01', '2027-08-31', 10.0, null));
        foreach (['2026-06-01', '2026-06-02', '2026-06-03', '2026-06-04', '2026-06-05'] as $date) {
            $this->approvedLeave($employee, $approver, $date);
        }

        $count = app(CommandBus::class)->dispatch(new WarnFiveDayObligation($today->toDateString()));

        $this->assertSame(0, $count);
    }

    public function test_five_day_obligation_counts_only_confirmed_and_not_cancelled_usages(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();
        $bus = app(CommandBus::class);

        $bus->dispatch(new GrantPaidLeave($employee->id, '2025-09-01', '2027-08-31', 10.0, null));
        $usageIds = [];
        foreach (['2026-06-01', '2026-06-02', '2026-06-03', '2026-06-04', '2026-06-05'] as $date) {
            $usageIds[] = $bus->dispatch(new DesignatePaidLeaveUsage(
                userId: $employee->id,
                workflowRequestId: 'wf-'.$date,
                attendanceDayId: null,
                usedOn: $date,
                usedDays: 1.0,
                usageType: 'full',
            ));
        }

        // 指定しただけ(is_confirmed=false)の5件は数えない: 義務の未達として警告する。
        $this->assertSame(1, $bus->dispatch(new WarnFiveDayObligation($today->toDateString())));
        PaidLeaveGrant::query()->update(['five_day_obligation_warned_at' => null]);

        // 5件とも確定(is_confirmed=true, is_cancelled=false)すると達成済み: 警告しない。
        foreach ($usageIds as $usageId) {
            $bus->dispatch(new ConfirmPaidLeaveUsage($employee->id, $usageId, $employee->id));
        }
        $this->assertSame(0, $bus->dispatch(new WarnFiveDayObligation($today->toDateString())));

        // 1件を取り消す(is_confirmed=true のまま is_cancelled=true)と数えず、未達に戻る。
        $bus->dispatch(new CancelPaidLeaveUsage($employee->id, $usageIds[0], $employee->id, '取消'));
        $this->assertSame(1, $bus->dispatch(new WarnFiveDayObligation($today->toDateString())));
    }

    public function test_warn_five_day_obligation_skips_grants_outside_the_warning_window(): void
    {
        $today = Carbon::parse('2026-08-10');
        $employee = User::factory()->create();

        // 義務期限(付与日+1年)が2027-08-31で、警告ウィンドウ(60日前)にまだ入っていない
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-08-31', '2028-08-31', 10.0, null));

        $count = app(CommandBus::class)->dispatch(new WarnFiveDayObligation($today->toDateString()));

        $this->assertSame(0, $count);
    }

    public function test_five_day_obligation_counts_usage_spanning_two_grants_of_the_same_day(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        // 2026-04-01に3日と10日(合計13日)。5日の消化は3日+2日と2つの付与にまたがるが、基準日の合計5日で警告なし。
        $first = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 3.0, null));
        $second = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 10.0, null));
        foreach (['2026-05-01', '2026-05-04', '2026-06-01', '2026-06-02', '2026-06-03'] as $date) {
            $this->approvedLeave($employee, $approver, $date);
        }
        $this->assertEquals(3.0, (float) PaidLeaveGrant::query()->findOrFail($first)->allocated_days);
        $this->assertEquals(2.0, (float) PaidLeaveGrant::query()->findOrFail($second)->allocated_days);

        $this->assertSame(0, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-15')));
    }

    public function test_five_day_obligation_counts_usage_allocated_to_the_carried_over_grant_of_the_previous_year(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        // 消化は失効の近い前年の付与(2025-04-01)に充当されるが、2026-04-01の基準日の期間内なので数えられる。
        $previous = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-04-01', '2027-03-31', 10.0, null));
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 11.0, null));
        foreach (['2026-05-01', '2026-05-04', '2026-06-01', '2026-06-02', '2026-06-03'] as $date) {
            $this->approvedLeave($employee, $approver, $date);
        }
        $this->assertEquals(5.0, (float) PaidLeaveGrant::query()->findOrFail($previous)->allocated_days);

        $this->assertSame(0, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-15')));
    }

    public function test_five_day_obligation_targets_a_pair_of_proportional_grants_totaling_ten_days(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        $first = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 7.0, null));
        $second = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 8.0, null));
        $this->approvedLeave($employee, $approver, '2026-05-01');

        $this->assertSame(1, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-15')));
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($first)->five_day_obligation_warned_at);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($second)->five_day_obligation_warned_at);
    }

    public function test_five_day_obligation_warns_once_for_two_grants_of_the_same_day(): void
    {
        $employee = User::factory()->create();

        $first = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 10.0, null));
        $second = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 11.0, null));

        $this->assertSame(1, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-15')));
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($first)->five_day_obligation_warned_at);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($second)->five_day_obligation_warned_at);

        // 警告済みの組は再度警告しない。
        $this->assertSame(0, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-16')));
    }

    public function test_five_day_obligation_excludes_a_revoked_grant_from_the_pair(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create();

        $first = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 4.0, null));
        $second = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2026-04-01', '2028-03-31', 8.0, null));
        // 後に記録した8日を取り消すと、組は4日だけになり義務の対象外。
        app(CommandBus::class)->dispatch(new RevokePaidLeaveGrant($employee->id, $second, $admin->id, '訂正'));

        $this->assertSame(0, app(CommandBus::class)->dispatch(new WarnFiveDayObligation('2027-02-15')));
        $this->assertNull(PaidLeaveGrant::query()->findOrFail($first)->five_day_obligation_warned_at);
    }

    public function test_warn_expiring_bundles_grants_of_the_same_day_and_expiry_into_one_warning(): void
    {
        $employee = User::factory()->create();

        $first = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2024-10-01', '2026-10-01', 10.0, null));
        $second = app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2024-10-01', '2026-10-01', 11.0, null));

        $this->assertSame(1, app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave('2026-08-10')));
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($first)->expiry_warned_at);
        $this->assertNotNull(PaidLeaveGrant::query()->findOrFail($second)->expiry_warned_at);
        $this->assertSame(0, app(CommandBus::class)->dispatch(new WarnExpiringPaidLeave('2026-08-11')));
    }

    /**
     * 有給を全休で申請し、承認する(消化記録・残数はイベントを受けて口座集約側が作る)。
     */
    private function approvedLeave(User $employee, User $approver, string $date): void
    {
        $this->createWorkingDayShift($employee, $date);

        $requestId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => $date,
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->approveRequest('paid_leave', $requestId, $approver)->assertOk();
    }

    private function createWorkingDayShift(User $user, string $date): void
    {
        $calendar = CompanyCalendar::query()->firstOrCreate(['name' => '2026年度'], ['week_starts_on' => 1]);
        if (! $calendar->years()->exists()) {
            $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        }
        $workStyle = WorkStyle::query()->firstOrCreate(['code' => 'standard-'.$user->id], [
            'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);

        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => "{$date} 09:00:00", 'planned_end_at' => "{$date} 18:00:00",
            'planned_break_minutes' => 60,
        ]);
    }
}
