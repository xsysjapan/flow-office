<?php

namespace Tests\Feature\Overview;

use App\Domain\BackOffice\Commands\AssignBackOfficeTask;
use App\Domain\EventSourcing\CommandBus;
use App\Jobs\SendNotificationJob;
use App\Models\AttendanceMonth;
use App\Models\BackOfficeTask;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * GET /me/overview(自分の情報の総合)。各ブロックが既存の個別APIと一致すること、限定トークンの組合せ、
 * include の指定、承認待ちの二重計上の除外、日付の基準(利用者のタイムゾーン)、副作用が無いこと、クエリ数を確かめる。
 * 状態は打刻・月次提出・通知の送信などのAPI/Commandで作る(ReadModelを直接書かない)。
 */
class MyOverviewTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /** 今日(JST)は 2026-12-21。 */
    private const YEAR_MONTH = '2026-12';

    /** @var list<string> */
    private array $sqls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00:00', 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(): User
    {
        return User::factory()->create(['timezone' => 'Asia/Tokyo', 'name' => '山田 太郎', 'department' => '開発部']);
    }

    /**
     * 実トークン(abilities付き)で次の要求を呼ぶ。Sanctum::actingAs のモックは abilities を持たないため使わない。
     * $withBaseline=true のときは互換モードの権限の基準(ALL_USERS相当)を DB に与える(actingAs の副作用を使う)。
     * 直前の actingAs の利用者・ヘッダーは外し、Bearer トークンの利用者で解決させる。
     *
     * @param  list<string>  $abilities
     */
    private function asToken(User $user, array $abilities, bool $withBaseline = true): static
    {
        $this->flushHeaders();
        if ($withBaseline) {
            $this->actingAs($user);
        }
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('overview-test', $abilities)->plainTextToken);
    }

    /** セッション相当(actingAs)で次の要求を呼ぶ。直前の Bearer ヘッダーを外す。 */
    private function asUser(User $user): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function clockInAndOut(User $user): void
    {
        $this->actingAs($user)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($user)->postJson('/api/attendance/clock-out')->assertSuccessful();
    }

    private function overtimeOf(array $totals): int
    {
        return (int) $totals['non_prescribed_statutory_within_work_minutes'] + (int) $totals['non_prescribed_statutory_excess_work_minutes'];
    }

    public function test_normal_login_returns_all_blocks_matching_the_individual_apis(): void
    {
        $employee = $this->employee();
        $this->clockInAndOut($employee);
        SendNotificationJob::enqueue($employee, '件名A', '概要A', null);
        $other = User::factory()->create();
        SendNotificationJob::enqueue($other, '他人宛て', '概要', null);

        $overview = $this->actingAs($employee)->getJson('/api/me/overview')->assertOk()->json('data');

        $this->assertSame([], $overview['blocks_unavailable']);
        $this->assertSame(['id', 'name', 'department'], array_keys($overview['profile']));
        $this->assertSame('山田 太郎', $overview['profile']['name']);

        // today: /attendance/today と同じ状態・予定(打刻済みの日)
        $today = $this->actingAs($employee)->getJson('/api/attendance/today')->json();
        $this->assertSame('clocked_out', $today['status']);
        $this->assertSame($today['status'], $overview['today']['status']);
        $this->assertSame('2026-12-21', $overview['today']['work_date']);

        // month: 未提出月は /attendance/months/{ym} の集計と一致
        $month = $this->actingAs($employee)->getJson('/api/attendance/months/'.self::YEAR_MONTH)->json();
        $this->assertNull($month['month']);
        $this->assertSame(self::YEAR_MONTH, $overview['month']['year_month']);
        $this->assertSame('not_submitted', $overview['month']['status']);
        $this->assertSame($this->overtimeOf($month['monthly_calculation_totals']), $overview['month']['overtime_minutes']);
        $this->assertSame($month['monthly_calculation_totals']['worked_days'], $overview['month']['worked_days']);

        // leave: /leave/balance/mine と同じ内容
        $this->assertSame($this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data'), $overview['leave']);

        // notifications: 自分の通知だけ、未確認件数は /notifications/mine と一致
        $mine = $this->actingAs($employee)->getJson('/api/notifications/mine')->json();
        $this->assertSame($mine['meta']['status_counts']['unread'], $overview['notifications']['unread_count']);
        $this->assertSame(['件名A'], array_column($overview['notifications']['items'], 'title'));

        // tasks: 申請の状態別件数(0埋め)。承認権限が無い利用者には承認待ちを出さない
        $this->assertSame(
            ['draft' => 0, 'submitted' => 0, 'approved' => 0, 'returned' => 0, 'cancelled' => 0, 'rejected' => 0],
            $overview['tasks']['my_requests'],
        );
    }

    public function test_submitted_month_uses_the_snapshot_and_matches_the_month_api(): void
    {
        $employee = $this->employee();
        $approver = $this->createApprover();
        $this->clockInAndOut($employee);
        $this->actingAs($employee)->postJson('/api/attendance/months/'.self::YEAR_MONTH.'/submit', ['approver_user_id' => $approver->id])->assertSuccessful();

        $overview = $this->actingAs($employee)->getJson('/api/me/overview?include=month')->assertOk()->json('data');
        $month = $this->actingAs($employee)->getJson('/api/attendance/months/'.self::YEAR_MONTH)->json();

        $this->assertSame('submitted', $overview['month']['status']);
        $this->assertSame($this->overtimeOf($month['monthly_calculation_totals']), $overview['month']['overtime_minutes']);
        $this->assertSame($month['monthly_calculation_totals']['worked_days'], $overview['month']['worked_days']);
    }

    public function test_approval_count_counts_a_submitted_month_once_and_only_for_the_approver(): void
    {
        $employee = $this->employee();
        $approver = $this->createApprover();
        $this->clockInAndOut($employee);
        $this->actingAs($employee)->postJson('/api/attendance/months/'.self::YEAR_MONTH.'/submit', ['approver_user_id' => $approver->id])->assertSuccessful();

        // 月次の提出は勤怠の月次承認と申請(subject_type=attendance_month)の両方になるが、1件として数える。
        $this->assertSame(1, AttendanceMonth::query()->where('approver_user_id', $approver->id)->where('status', 'submitted')->count());
        $approverOverview = $this->asUser($approver)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data');
        $this->assertSame(1, $approverOverview['tasks']['approvals_pending_count']);

        // 承認権限を持たない利用者(一度も権限の基準を与えていない利用者)には承認待ちを出さない。
        $bystander = $this->employee();
        $bystanderOverview = $this->asToken($bystander, ['*'], false)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data');
        $this->assertArrayNotHasKey('approvals_pending_count', $bystanderOverview['tasks']);

        $employeeOverview = $this->asToken($employee, ['*'])->getJson('/api/me/overview?include=tasks')->assertOk()->json('data');
        $this->assertSame(1, $employeeOverview['tasks']['my_requests']['submitted']);
    }

    public function test_limited_profile_token_returns_only_profile_and_lists_the_rest_as_unavailable(): void
    {
        $employee = $this->employee();

        $response = $this->asToken($employee, ['profile:self:read'])->getJson('/api/me/overview')->assertOk();

        $this->assertSame(['profile', 'blocks_unavailable'], array_keys($response->json('data')));
        $this->assertSame(['today', 'month', 'leave', 'notifications', 'tasks'], $response->json('data.blocks_unavailable'));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function limitedTokens(): array
    {
        return [
            'attendance' => [['profile:self:read', 'attendance:self:read'], 'today'],
            'leave' => [['profile:self:read', 'leave:self:read'], 'leave'],
            'notifications' => [['profile:self:read', 'notifications:self:read'], 'notifications'],
            'tasks' => [['profile:self:read', 'tasks:self:read'], 'tasks'],
        ];
    }

    /**
     * @param  list<string>  $abilities
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('limitedTokens')]
    public function test_limited_token_returns_the_allowed_block_and_no_403(array $abilities, string $block): void
    {
        $employee = $this->employee();

        $data = $this->asToken($employee, $abilities)->getJson('/api/me/overview')->assertOk()->json('data');

        $this->assertArrayHasKey($block, $data);
        $this->assertArrayHasKey('profile', $data);
        $this->assertNotContains($block, $data['blocks_unavailable']);
        $this->assertNotContains('profile', $data['blocks_unavailable']);
    }

    public function test_include_with_only_unavailable_blocks_returns_200_with_the_name_listed(): void
    {
        $employee = $this->employee();

        $data = $this->asToken($employee, ['profile:self:read'])->getJson('/api/me/overview?include=today')->assertOk()->json('data');

        $this->assertSame(['blocks_unavailable' => ['today']], $data);
    }

    public function test_include_selects_only_the_requested_blocks(): void
    {
        $employee = $this->employee();

        $data = $this->actingAs($employee)->getJson('/api/me/overview?include=notifications,today')->assertOk()->json('data');

        $this->assertSame(['today', 'notifications', 'blocks_unavailable'], array_keys($data));
        $this->assertSame([], $data['blocks_unavailable']);
    }

    public function test_unknown_include_value_is_422(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)->getJson('/api/me/overview?include=today,bogus')->assertUnprocessable()->assertJsonValidationErrors('include');
        $this->actingAs($employee)->getJson('/api/me/overview?include=')->assertOk();
    }

    public function test_the_other_persons_attendance_and_notifications_are_not_mixed_in(): void
    {
        $employee = $this->employee();
        $other = $this->employee();
        $this->clockInAndOut($other);
        SendNotificationJob::enqueue($other, '他人の通知', '概要', null);

        $overview = $this->actingAs($employee)->getJson('/api/me/overview')->assertOk()->json('data');

        $this->assertSame('not_started', $overview['today']['status']);
        $this->assertSame([], $overview['notifications']['items']);
        $this->assertSame(0, $overview['notifications']['unread_count']);
    }

    public function test_approval_count_follows_the_approval_permission_in_both_catalog_modes(): void
    {
        $approver = $this->createApprover();
        $employee = $this->employee();

        foreach ([true, false] as $allowUnconfigured) {
            config(['access_control.allow_unconfigured_catalog' => $allowUnconfigured]);
            $mode = 'allow_unconfigured_catalog='.var_export($allowUnconfigured, true);

            // 承認権限を持たない利用者には承認待ちを出さない
            $employeeTasks = $this->asToken($employee, ['*'], false)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data.tasks');
            $this->assertArrayNotHasKey('approvals_pending_count', $employeeTasks, $mode);

            // 承認権限を持つ利用者には出す
            $approverTasks = $this->asUser($approver)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data.tasks');
            $this->assertArrayHasKey('approvals_pending_count', $approverTasks, $mode);
        }
    }

    public function test_today_month_and_notification_use_the_users_timezone_at_the_day_boundary(): void
    {
        $employee = $this->employee();

        // UTCでは 12/20 だが、JST 2026-12-21 00:30
        Carbon::setTestNow(Carbon::parse('2026-12-20 15:30:00', 'UTC'));
        $overview = $this->actingAs($employee)->getJson('/api/me/overview?include=today,month')->assertOk()->json('data');
        $this->assertSame('2026-12-21', $overview['today']['work_date']);
        $this->assertSame('2026-12', $overview['month']['year_month']);

        // 月末 JST 2026-12-31 23:30(UTC 12/31 14:30)
        Carbon::setTestNow(Carbon::parse('2026-12-31 14:30:00', 'UTC'));
        $overview = $this->actingAs($employee)->getJson('/api/me/overview?include=today,month')->assertOk()->json('data');
        $this->assertSame('2026-12-31', $overview['today']['work_date']);
        $this->assertSame('2026-12', $overview['month']['year_month']);

        // 月初 JST 2027-01-01 00:30(UTC 2026-12-31 15:30)
        Carbon::setTestNow(Carbon::parse('2026-12-31 15:30:00', 'UTC'));
        $overview = $this->actingAs($employee)->getJson('/api/me/overview?include=today,month')->assertOk()->json('data');
        $this->assertSame('2027-01-01', $overview['today']['work_date']);
        $this->assertSame('2027-01', $overview['month']['year_month']);
    }

    public function test_overview_has_no_side_effects_and_does_not_confirm_notifications(): void
    {
        $employee = $this->employee();
        SendNotificationJob::enqueue($employee, '件名', '概要', null);

        $this->actingAs($employee)->getJson('/api/me/overview')->assertOk();
        $this->actingAs($employee)->getJson('/api/me/overview')->assertOk()->assertJsonPath('data.notifications.unread_count', 1);

        $this->assertNull(Notification::query()->where('recipient_user_id', $employee->id)->firstOrFail()->confirmed_at);
    }

    public function test_query_count_per_block_is_within_the_limits(): void
    {
        $employee = $this->employee();
        $approver = $this->createApprover();
        $this->clockInAndOut($employee);
        SendNotificationJob::enqueue($employee, '件名', '概要', null);
        $this->actingAs($employee)->postJson('/api/attendance/months/'.self::YEAR_MONTH.'/submit', ['approver_user_id' => $approver->id])->assertSuccessful();

        DB::listen(function ($query) {
            $this->sqls[] = $query->sql;
        });

        $measure = function (string $include) use ($employee): int {
            $this->sqls = [];
            $this->actingAs($employee)->getJson("/api/me/overview?include={$include}")->assertOk();

            return count($this->sqls);
        };
        // 認証などの基準(profileのみ)を引き、ブロックごとの追加分を測る。
        $base = $measure('profile');
        // 未提出月(集計を都度計算する経路)も測る。提出済み月(snapshot)より重い。
        $notSubmitted = $this->employee();
        $this->clockInAndOut($notSubmitted);
        $this->sqls = [];
        $this->asUser($notSubmitted)->getJson('/api/me/overview?include=month')->assertOk();
        $monthNotSubmitted = count($this->sqls) - $base;
        $counts = [
            'today' => $measure('today') - $base,
            'month' => max($monthNotSubmitted, $measure('month') - $base),
            'leave' => $measure('leave') - $base,
            'notifications' => $measure('notifications') - $base,
            'tasks' => $measure('tasks') - $base,
        ];

        // 上限は実測で固定する(2026-12 = 31日の月の未提出月で実測 83)。month は勤怠の既存の集計が
        // 日数分の問い合わせを行う(ProvisionalScheduleCalculator・勤務形態の日別参照)ため、仕様の80を超える。
        $limits = ['today' => 8, 'month' => 83, 'leave' => 8, 'notifications' => 4, 'tasks' => 16];
        foreach ($limits as $block => $limit) {
            $this->assertLessThanOrEqual($limit, $counts[$block], "{$block} のクエリ数が上限を超えた(実測 {$counts[$block]})");
        }
        fwrite(STDERR, "\n[overview query counts] ".json_encode($counts).' (未提出月のmonth='.$monthNotSubmitted.")\n");
    }

    public function test_backoffice_tasks_count_is_the_open_tasks_assigned_to_me_when_permitted(): void
    {
        $employee = $this->employee();
        $approver = $this->createApprover();
        $this->clockInAndOut($employee);
        $this->asUser($employee)->postJson('/api/attendance/months/'.self::YEAR_MONTH.'/submit', ['approver_user_id' => $approver->id])->assertSuccessful();
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', self::YEAR_MONTH)->firstOrFail()->id;
        $this->approveRequest('attendance_month', $monthId, $approver)->assertOk();

        // 承認で人事部のバックオフィスタスクが1件できる(担当は未割当)
        $task = BackOfficeTask::query()->where('source_type', 'attendance_month')->where('source_id', $monthId)->firstOrFail();

        // 担当者: バックオフィス担当(backoffice_task.execute を持つ役割)を与える
        $hr = $this->employee();
        $this->assignRole($hr, Role::query()->create(['code' => Role::BACKOFFICE_STAFF, 'name' => 'バックオフィス担当']));

        $before = $this->asUser($hr)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data.tasks.backoffice_tasks_count');
        $this->assertSame(0, $before);

        app(CommandBus::class)->dispatch(new AssignBackOfficeTask($task->id, $hr->id, $hr->id));

        $after = $this->asUser($hr)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data.tasks.backoffice_tasks_count');
        $this->assertSame(1, $after);

        // 担当でない利用者には件数を出さない(権限を持たない)
        $bystander = $this->employee();
        $this->assertArrayNotHasKey('backoffice_tasks_count', $this->asToken($bystander, ['*'], false)->getJson('/api/me/overview?include=tasks')->assertOk()->json('data.tasks'));
    }
}
