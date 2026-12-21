<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\UpdateSpecialLeaveType;
use App\Models\CompanyCalendar;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveGrantStatus;
use App\Models\EmployeeCalendarEntry;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkStyle;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 本人の休暇残数の合計(GET /leave/balance/mine)。有給・特別休暇(種別ごと)・代休の形、0返し、無効種別の除外、
 * 期限(当日は有効・前日は無効・利用者のタイムゾーン基準)、既存の3つの grants/mine との一致、Featureの判定、
 * 代休の付与→消化(承認時のReactor連鎖)後の残数を確かめる。
 */
class LeaveBalanceMineTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /** 今日(JST)は 2026-12-21。 */
    private const TODAY = '2026-12-21';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::TODAY.' 12:00:00', 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr(): User
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        return $hr;
    }

    private function paidGrant(User $hr, User $employee, string $expiresOn, float $days = 10, string $grantedOn = '2026-07-01'): string
    {
        return $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $employee->id,
            'granted_on' => $grantedOn,
            'expires_on' => $expiresOn,
            'granted_days' => $days,
            'grant_reason' => '付与',
        ])->assertCreated()->json('id');
    }

    private function specialGrant(User $hr, User $employee, string $typeId, ?string $expiresOn, float $days, string $grantedOn = '2026-07-01'): string
    {
        return $this->actingAs($hr)->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $typeId,
            'granted_on' => $grantedOn,
            'expires_on' => $expiresOn,
            'granted_days' => $days,
            'grant_reason' => '付与',
        ])->assertCreated()->json('id');
    }

    /**
     * 休日出勤を実績として記録し、月次を提出して代休の付与(確定済み・1日ずつ)を作る(付与の作成経路そのもの)。
     * 期限の確かめは、返された付与の expires_on をテストごとに書き換えて行う(付与の期限は別の経路では決まらないため)。
     *
     * @param  list<string>  $workDates  2026-08 の休日(日付の昇順)
     * @return list<CompensatoryLeaveGrant>
     */
    private function confirmedCompensatoryGrants(User $employee, array $workDates): array
    {
        SystemSetting::current()->update(['compensatory_leave_enabled' => true, 'compensatory_leave_unit' => 'daily']);
        $workStyle = $this->makeWorkStyle();
        foreach ($workDates as $workDate) {
            $this->makeHolidayShift($employee, $workStyle, $workDate);
            $this->recordAttendance($employee, $workDate);
        }
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', [
            'approver_user_id' => $this->createApprover()->id,
        ])->assertSuccessful();

        return CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->orderBy('work_date')->get()->all();
    }

    private function makeWorkStyle(): WorkStyle
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'standard-'.uniqid(), 'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
    }

    private function makeHolidayShift(User $user, WorkStyle $workStyle, string $date): void
    {
        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'company_holiday', 'is_working_day' => false,
            'is_legal_holiday' => false, 'is_company_holiday' => true,
            'planned_break_minutes' => 0,
        ]);
    }

    private function recordAttendance(User $user, string $date): void
    {
        $this->actingAs($user)->postJson('/api/attendance/days', [
            'user_id' => $user->id,
            'work_date' => $date,
            'actual_start_at' => "{$date}T09:00:00+09:00",
            'actual_end_at' => "{$date}T17:00:00+09:00",
            'breaks' => [['start' => "{$date}T12:00:00+09:00", 'end' => "{$date}T13:00:00+09:00"]],
            'reason' => 'テスト勤務',
        ])->assertCreated();
    }

    public function test_the_response_has_paid_special_and_compensatory_blocks_with_the_documented_shape(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $withGrant = $this->createSpecialLeaveType(['name' => '慶弔休暇']);
        $withoutGrant = $this->createSpecialLeaveType(['name' => '誕生日休暇']);
        $this->paidGrant($hr, $employee, '2028-06-30', 10);
        $this->specialGrant($hr, $employee, $withGrant->id, '2027-06-30', 3);
        [$compensatory] = $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);

        $data = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk()->json('data');

        $this->assertSame(['paid', 'special', 'compensatory'], array_keys($data));
        $this->assertSame(['total_remaining_days', 'grants'], array_keys($data['paid']));
        $this->assertSame(['total_remaining_days', 'total_remaining_minutes', 'provisional_remaining_days', 'provisional_remaining_minutes', 'unallocated_days', 'unallocated_minutes', 'grants'], array_keys($data['compensatory']));
        $this->assertSame(['id', 'user_id', 'source', 'attendance_day_id', 'work_date', 'status', 'is_provisional', 'granted_days', 'granted_minutes', 'used_days', 'used_minutes', 'remaining_days', 'remaining_minutes', 'confirmed_at', 'expires_on', 'grant_reason'], array_keys($data['compensatory']['grants'][0]));
        $this->assertEquals(10.0, $data['paid']['total_remaining_days']);
        $this->assertEquals(1.0, $data['compensatory']['total_remaining_days']);
        $this->assertSame(0, $data['compensatory']['total_remaining_minutes']);
        $this->assertSame([$compensatory->id], array_column($data['compensatory']['grants'], 'id'));

        // 特別休暇は有効な種別ごと(名前順)。付与が無い種別も0・空配列で返す。
        $special = collect($data['special'])->keyBy('type_id');
        $this->assertSame(['慶弔休暇', '誕生日休暇'], array_column($data['special'], 'type_name'));
        $this->assertSame(['type_id', 'type_name', 'unit', 'total_remaining_days', 'grants'], array_keys($data['special'][0]));
        $this->assertEquals(3.0, $special[$withGrant->id]['total_remaining_days']);
        $this->assertSame('day', $special[$withGrant->id]['unit']);
        $this->assertCount(1, $special[$withGrant->id]['grants']);
        $this->assertEquals(0.0, $special[$withoutGrant->id]['total_remaining_days']);
        $this->assertSame([], $special[$withoutGrant->id]['grants']);
    }

    public function test_totals_are_computed_by_the_backend_without_float_error(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        // 1.1 + 2.2 は浮動小数で 3.3000000000000003 になるが、小数1桁に丸めて 3.8 になる(0.5を足しても同様)。
        $this->paidGrant($hr, $employee, '2028-06-30', 1.1, '2026-07-01');
        $this->paidGrant($hr, $employee, '2028-06-30', 2.2, '2026-07-02');
        $this->paidGrant($hr, $employee, '2028-06-30', 0.5, '2026-07-03');

        $paid = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.paid.total_remaining_days');

        $this->assertSame(3.8, $paid);
    }

    public function test_an_inactive_special_leave_type_and_its_grants_are_not_included(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '廃止予定の休暇']);
        $this->specialGrant($hr, $employee, $type->id, '2027-06-30', 2);

        app(CommandBus::class)->dispatch(new UpdateSpecialLeaveType(
            specialLeaveTypeId: $type->id,
            name: '廃止予定の休暇',
            isActive: false,
            requiresGrant: null,
        ));

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data');

        $this->assertSame([], $balance['special']);
    }

    public function test_a_grant_expiring_today_counts_and_one_expiring_yesterday_does_not_in_all_three_leaves(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '特別']);
        $this->paidGrant($hr, $employee, self::TODAY, 2);
        $this->paidGrant($hr, $employee, '2026-12-20', 4);
        $this->specialGrant($hr, $employee, $type->id, self::TODAY, 3);
        $this->specialGrant($hr, $employee, $type->id, '2026-12-20', 5);
        [$todayGrant, $yesterdayGrant] = $this->confirmedCompensatoryGrants($employee, ['2026-08-08', '2026-08-09']);
        $todayGrant->update(['expires_on' => self::TODAY]);
        $yesterdayGrant->update(['expires_on' => '2026-12-20']);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data');

        $this->assertEquals(2.0, $balance['paid']['total_remaining_days']);
        $this->assertCount(1, $balance['paid']['grants']);
        $this->assertEquals(3.0, $balance['special'][0]['total_remaining_days']);
        $this->assertCount(1, $balance['special'][0]['grants']);
        $this->assertEquals(1.0, $balance['compensatory']['total_remaining_days']);
        $this->assertSame([$todayGrant->id], array_column($balance['compensatory']['grants'], 'id'));
    }

    public function test_a_special_grant_without_expiry_is_always_counted(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '無期限']);
        $this->specialGrant($hr, $employee, $type->id, null, 4);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data');

        $this->assertEquals(4.0, $balance['special'][0]['total_remaining_days']);
    }

    public function test_the_day_is_the_users_timezone_so_jst_0030_is_judged_by_jst_not_utc(): void
    {
        // JST 2026-12-21 00:30 は UTC では 2026-12-20 15:30。利用者のタイムゾーン(JST)基準の「今日」は 12-21。
        Carbon::setTestNow(Carbon::parse('2026-12-21 00:30:00', 'Asia/Tokyo'));
        $hr = $this->hr();
        $employee = User::factory()->create(['timezone' => 'Asia/Tokyo']);
        $this->paidGrant($hr, $employee, '2026-12-21', 1);
        $this->paidGrant($hr, $employee, '2026-12-20', 2);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.paid');

        $this->assertEquals(1.0, $balance['total_remaining_days']);
        $this->assertSame(['2026-12-21'], array_column($balance['grants'], 'expires_on'));
    }

    public function test_without_the_user_timezone_the_default_timezone_of_the_system_setting_is_used(): void
    {
        // 日本時間 2026-12-21 00:30 は、既定のタイムゾーン(ロサンゼルス)では 2026-12-20 07:30。
        // timezone 列は NOT NULL のため、未設定は空文字で表す(LeaveGrantExpiry::today は空なら既定を使う)。
        Carbon::setTestNow(Carbon::parse('2026-12-21 00:30:00', 'Asia/Tokyo'));
        SystemSetting::current()->update(['default_timezone' => 'America/Los_Angeles']);
        $hr = $this->hr();
        $employee = User::factory()->create(['timezone' => '']);
        $this->paidGrant($hr, $employee, '2026-12-20', 1);
        $this->paidGrant($hr, $employee, '2026-12-19', 2);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.paid');

        $this->assertEquals(1.0, $balance['total_remaining_days']);
        $this->assertSame(['2026-12-20'], array_column($balance['grants'], 'expires_on'));
    }

    public function test_the_three_existing_grants_mine_endpoints_use_the_same_expiry_rule_and_agree_with_the_balance(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '特別']);
        $this->paidGrant($hr, $employee, self::TODAY, 2);
        $this->paidGrant($hr, $employee, '2026-12-20', 4);
        $this->paidGrant($hr, $employee, '2028-01-01', 0.5);
        $this->specialGrant($hr, $employee, $type->id, self::TODAY, 3);
        $this->specialGrant($hr, $employee, $type->id, '2026-12-20', 5);
        $this->specialGrant($hr, $employee, $type->id, null, 1);
        [$todayGrant, $yesterdayGrant] = $this->confirmedCompensatoryGrants($employee, ['2026-08-08', '2026-08-09']);
        $todayGrant->update(['expires_on' => self::TODAY]);
        $yesterdayGrant->update(['expires_on' => '2026-12-20']);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data');
        $paidMine = $this->actingAs($employee)->getJson('/api/paid-leave/grants/mine')->assertOk()->json();
        $specialMine = $this->actingAs($employee)->getJson('/api/special-leave/grants/mine')->assertOk()->json();
        $compensatoryMine = $this->actingAs($employee)->getJson('/api/compensatory-leave/grants/mine')->assertOk()->json();

        $this->assertEqualsWithDelta(array_sum(array_column($paidMine, 'remaining_days')), $balance['paid']['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(array_sum(array_column($specialMine, 'remaining_days')), $balance['special'][0]['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(array_sum(array_column($compensatoryMine, 'remaining_days')), $balance['compensatory']['total_remaining_days'], 0.0001);
        $this->assertSame(array_column($paidMine, 'id'), array_column($balance['paid']['grants'], 'id'));
        $this->assertSame(array_column($specialMine, 'id'), array_column($balance['special'][0]['grants'], 'id'));
        $this->assertSame(array_column($compensatoryMine, 'id'), array_column($balance['compensatory']['grants'], 'id'));
        // 期限切れ(前日まで)の付与は、残数の一覧にも残数の合計にも含まれない。
        $this->assertCount(2, $paidMine);
        $this->assertCount(2, $specialMine);
        $this->assertCount(1, $compensatoryMine);
    }

    public function test_the_balance_is_forbidden_when_the_user_lacks_the_paid_leave_requests_feature(): void
    {
        $this->seed([UserManagementSeeder::class, AccessControlSeeder::class]);
        config(['access_control.allow_unconfigured_catalog' => false]);
        $employee = User::factory()->create();

        $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertForbidden();
    }

    public function test_a_compensatory_grant_consumed_through_the_approval_reaction_is_reflected_in_the_balance(): void
    {
        $employee = User::factory()->create();
        [$grant] = $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);
        $this->assertEquals(1.0, $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory.total_remaining_days'));

        // 翌月の平日に代休を申請し、承認する。承認時の消化は代休文脈のReactor連鎖で付与の残数に反映される。
        $approver = $this->createApprover();
        $workStyle = WorkStyle::query()->where('code', 'like', 'standard-%')->firstOrFail();
        EmployeeCalendarEntry::query()->create([
            'user_id' => $employee->id, 'work_date' => '2026-09-10', 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => '2026-09-10 09:00:00', 'planned_end_at' => '2026-09-10 18:00:00', 'planned_break_minutes' => 60,
        ]);
        $requestId = $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'target_date' => '2026-09-10',
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ])->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');
        $this->assertEquals(0.0, $balance['total_remaining_days']);
        $this->assertSame([], $balance['grants']);
        $this->assertEquals(1.0, (float) $grant->refresh()->used_days);
    }

    /**
     * 休日出勤を記録するだけ(月次は提出しない)。仮付与(status=draft)が1件できる。
     */
    private function provisionalCompensatoryGrant(User $employee, WorkStyle $workStyle, string $workDate): CompensatoryLeaveGrant
    {
        $this->makeHolidayShift($employee, $workStyle, $workDate);
        $this->recordAttendance($employee, $workDate);

        return CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->whereDate('work_date', $workDate)->firstOrFail();
    }

    private function existingWorkStyle(): WorkStyle
    {
        return WorkStyle::query()->where('code', 'like', 'standard-%')->firstOrFail();
    }

    public function test_compensatory_with_only_confirmed_grants_has_zero_provisional_and_all_is_provisional_false(): void
    {
        $employee = User::factory()->create();
        $grants = $this->confirmedCompensatoryGrants($employee, ['2026-08-08', '2026-08-09']);

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');

        $this->assertEquals(2.0, $compensatory['total_remaining_days']);
        $this->assertEquals(0.0, $compensatory['provisional_remaining_days']);
        $this->assertSame(0, $compensatory['provisional_remaining_minutes']);
        $this->assertCount(2, $compensatory['grants']);
        foreach ($compensatory['grants'] as $grant) {
            $this->assertFalse($grant['is_provisional']);
            $this->assertSame('confirmed', $grant['status']);
        }
        $this->assertCount(count($grants), $compensatory['grants']);
    }

    public function test_compensatory_with_only_provisional_grants_has_provisional_equal_to_the_total(): void
    {
        $employee = User::factory()->create();
        SystemSetting::current()->update(['compensatory_leave_enabled' => true, 'compensatory_leave_unit' => 'daily']);
        $workStyle = $this->makeWorkStyle();
        $this->provisionalCompensatoryGrant($employee, $workStyle, '2026-09-05');
        $this->provisionalCompensatoryGrant($employee, $workStyle, '2026-09-06');

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');

        $this->assertEquals(2.0, $compensatory['total_remaining_days']);
        $this->assertEquals(2.0, $compensatory['provisional_remaining_days']);
        $this->assertSame(0, $compensatory['provisional_remaining_minutes']);
        $this->assertCount(2, $compensatory['grants']);
        foreach ($compensatory['grants'] as $grant) {
            $this->assertTrue($grant['is_provisional']);
            $this->assertSame('draft', $grant['status']);
        }
    }

    public function test_compensatory_with_mixed_grants_splits_the_total_into_confirmed_and_provisional(): void
    {
        $employee = User::factory()->create();
        $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);
        $this->provisionalCompensatoryGrant($employee, $this->existingWorkStyle(), '2026-09-05');

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');

        $this->assertEquals(2.0, $compensatory['total_remaining_days']);
        $this->assertEquals(1.0, $compensatory['provisional_remaining_days']);
        $this->assertSame(0, $compensatory['provisional_remaining_minutes']);
        $flags = collect($compensatory['grants'])->mapWithKeys(fn (array $grant) => [$grant['status'] => $grant['is_provisional']])->all();
        $this->assertSame(['confirmed' => false, 'draft' => true], $flags);
        $this->assertEquals(
            $compensatory['total_remaining_days'] - $compensatory['provisional_remaining_days'],
            collect($compensatory['grants'])->reject(fn (array $grant) => $grant['is_provisional'])->sum('remaining_days'),
        );
    }

    public function test_the_provisional_minutes_are_the_sum_of_the_draft_grants_remaining_minutes(): void
    {
        SystemSetting::current()->update(['compensatory_leave_enabled' => true, 'compensatory_leave_unit' => 'hourly']);
        $employee = User::factory()->create();
        $this->provisionalCompensatoryGrant($employee, $this->makeWorkStyle(), '2026-09-05');

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');
        $draftMinutes = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->sum('remaining_minutes');

        $this->assertGreaterThan(0, $draftMinutes);
        $this->assertSame((int) $draftMinutes, $compensatory['total_remaining_minutes']);
        $this->assertSame((int) $draftMinutes, $compensatory['provisional_remaining_minutes']);
        $this->assertEquals(0.0, $compensatory['provisional_remaining_days']);
    }

    public function test_a_cancelled_grant_is_not_included_in_the_total_or_the_provisional_part(): void
    {
        $employee = User::factory()->create();
        $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);
        $cancelledDraft = $this->provisionalCompensatoryGrant($employee, $this->existingWorkStyle(), '2026-09-05');
        $cancelledDraft->update(['status' => CompensatoryLeaveGrantStatus::CANCELLED]);

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');

        $this->assertEquals(1.0, $compensatory['total_remaining_days']);
        $this->assertEquals(0.0, $compensatory['provisional_remaining_days']);
        $this->assertSame(0, $compensatory['provisional_remaining_minutes']);
        $this->assertNotContains($cancelledDraft->id, array_column($compensatory['grants'], 'id'));
    }

    public function test_the_provisional_part_follows_the_expiry_rule_too(): void
    {
        $employee = User::factory()->create();
        [$expiredConfirmed] = $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);
        $expiredConfirmed->update(['expires_on' => '2026-12-20']);
        $todayDraft = $this->provisionalCompensatoryGrant($employee, $this->existingWorkStyle(), '2026-09-05');
        $todayDraft->update(['expires_on' => self::TODAY]);
        $expiredDraft = $this->provisionalCompensatoryGrant($employee, $this->existingWorkStyle(), '2026-09-06');
        $expiredDraft->update(['expires_on' => '2026-12-20']);

        $compensatory = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.compensatory');

        // 期限切れ(前日まで)は確定・仮付与とも除外。期限当日の仮付与だけが残り、それは仮付与分にもなる。
        $this->assertEquals(1.0, $compensatory['total_remaining_days']);
        $this->assertEquals(1.0, $compensatory['provisional_remaining_days']);
        $this->assertSame([$todayDraft->id], array_column($compensatory['grants'], 'id'));
    }

    public function test_is_provisional_and_the_provisional_split_agree_between_the_balance_and_the_compensatory_grants_mine(): void
    {
        $employee = User::factory()->create();
        $this->confirmedCompensatoryGrants($employee, ['2026-08-08']);
        $this->provisionalCompensatoryGrant($employee, $this->existingWorkStyle(), '2026-09-05');

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk()->json('data.compensatory');
        $mine = $this->actingAs($employee)->getJson('/api/compensatory-leave/grants/mine')->assertOk()->json();

        $this->assertSame(array_column($balance['grants'], 'is_provisional', 'id'), array_column($mine, 'is_provisional', 'id'));
        $this->assertEqualsWithDelta(
            collect($mine)->where('is_provisional', true)->sum('remaining_days'),
            $balance['provisional_remaining_days'],
            0.0001,
        );
        $this->assertEqualsWithDelta(
            array_sum(array_column($mine, 'remaining_days')),
            $balance['total_remaining_days'],
            0.0001,
        );
    }
}
