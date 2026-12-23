<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Domain\CompensatoryLeave\Queries\CompensatoryLeaveRequestWarningQuery;
use App\Models\CompensatoryLeaveGrant;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 代休の申請時の警告(仕様 決定9)の業務シナリオテスト。申請APIから始まり、申請は拒否せず201で成立し、
 * 利用日に使える確定付与が足りない見込みのときだけ`warnings`に1件返すことを確かめる。
 */
class CompensatoryLeaveRequestWarningTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use RefreshDatabase;

    private const SHORTAGE = CompensatoryLeaveRequestWarningQuery::SHORTAGE_MESSAGE;

    /** 7月の休日出勤を提出して確定付与を作る(期限は設定に従う)。 */
    private function confirmedGrantFromJuly(User $employee, User $approver): void
    {
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryHolidayShift($employee, $workStyle, '2026-07-11');
        $this->recordCompensatoryAttendance($employee, '2026-07-11', '09:00', '17:00', [
            ['start' => '2026-07-11T12:00:00+09:00', 'end' => '2026-07-11T13:00:00+09:00'],
        ]);
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-07/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
    }

    /** 代休の申請(承認が必要な入口)を作り、応答を返す。勤務予定日は事前に作る。 */
    private function requestWorkflow(User $employee, User $approver, array $dates, string $leaveType = 'full', ?float $hours = null)
    {
        $workStyle = WorkStyle::query()->firstOrFail();
        foreach ($dates as $date) {
            $this->makeCompensatoryWorkingDayShift($employee, $workStyle, $date);
        }

        $body = [
            'dates' => $dates,
            'leave_type' => $leaveType,
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ];
        if ($hours !== null) {
            $body['hours'] = $hours;
        }

        return $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', $body);
    }

    public function test_a_request_without_any_confirmed_grant_is_created_with_the_shortage_warning(): void
    {
        // 確定付与が無い(仮付与も無い)ので、利用日8/20の1.0日は未充当になる見込み。申請は201のまま警告を1件返す。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->makeCompensatoryWorkStyle();

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20']);

        $response->assertCreated();
        $response->assertJsonPath('warnings', [self::SHORTAGE]);
        // 応答は現行どおりラップなし(トップレベルに申請の項目)で、warningsが同階層にある。
        $response->assertJsonPath('status', 'submitted');
        $response->assertJsonPath('dates.0', '2026-08-20');
    }

    public function test_a_request_covered_by_a_confirmed_grant_has_no_warning(): void
    {
        // 7月に確定済みの付与(1.0日・期限なし)があり、8/20の1.0日はそれで足りる。警告は空配列。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantFromJuly($employee, $approver);

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20']);

        $response->assertCreated();
        $this->assertSame([], $response->json('warnings'));
    }

    public function test_a_request_covered_only_by_a_provisional_grant_has_the_shortage_warning(): void
    {
        // 仮付与(8/8の休日出勤・未提出)だけでは、利用日に使える確定付与が無いため未充当になる見込み(仮付与は提出まで消化できない)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryHolidayShift($employee, $workStyle, '2026-08-08');
        $this->recordCompensatoryAttendance($employee, '2026-08-08', '09:00', '17:00', [
            ['start' => '2026-08-08T12:00:00+09:00', 'end' => '2026-08-08T13:00:00+09:00'],
        ]);
        $this->assertSame('draft', CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->status);

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20']);

        $response->assertCreated();
        $response->assertJsonPath('warnings', [self::SHORTAGE]);
    }

    public function test_a_confirmed_grant_that_has_expired_on_the_leave_date_does_not_cover_it(): void
    {
        // 期限1日の確定付与(確定日の翌日まで有効)。利用日は確定から30日後なので期限切れ付与は使えず、警告が出る。
        $this->enableCompensatoryLeave('daily', 1);
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantFromJuly($employee, $approver);
        $this->assertNotNull(CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->expires_on);

        $leaveDate = Carbon::now()->addDays(30)->toDateString();
        $response = $this->requestWorkflow($employee, $approver, [$leaveDate]);

        $response->assertCreated();
        $response->assertJsonPath('warnings', [self::SHORTAGE]);
    }

    public function test_multiple_days_produce_one_warning_for_the_whole_request(): void
    {
        // 2日の申請(8/20・8/21)。確定付与が無いので全日が未充当になる。警告は日ごとではなく申請全体で1件。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->makeCompensatoryWorkStyle();

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20', '2026-08-21']);

        $response->assertCreated();
        $this->assertSame([self::SHORTAGE], $response->json('warnings'));
    }

    public function test_an_hourly_request_beyond_the_hourly_grant_minutes_has_the_shortage_warning(): void
    {
        // 時間単位の確定付与(分)に対して、分数の需要で判定する。付与の分数を超える申請は警告が出る。
        $this->enableCompensatoryLeave('hourly');
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantFromJuly($employee, $approver);
        $grantedMinutes = (int) CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->granted_minutes;

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20'], 'hourly', ($grantedMinutes / 60) + 1);

        $response->assertCreated();
        $this->assertSame([self::SHORTAGE], $response->json('warnings'));
    }

    public function test_an_hourly_request_within_the_hourly_grant_minutes_has_no_warning(): void
    {
        // 付与の分数の範囲内(1時間)の時間単位の申請は、確定付与で足りるため警告なし。
        $this->enableCompensatoryLeave('hourly');
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantFromJuly($employee, $approver);
        $this->assertGreaterThan(60, (int) CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->granted_minutes);

        $response = $this->requestWorkflow($employee, $approver, ['2026-08-20'], 'hourly', 1.0);

        $response->assertCreated();
        $this->assertSame([], $response->json('warnings'));
    }

    public function test_the_non_workflow_entrypoint_returns_the_warnings_and_still_creates_the_request(): void
    {
        // 承認不要の設定の入口(POST /compensatory-leave/requests)でも、警告は同じ規則で返り、申請は作られる(201)。
        $this->enableCompensatoryLeave();
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => false]);
        $employee = User::factory()->create();
        $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, WorkStyle::query()->firstOrFail(), '2026-08-20');

        $response = $this->actingAs($employee)->postJson('/api/compensatory-leave/requests', [
            'dates' => ['2026-08-20'],
            'leave_type' => 'full',
            'reason' => '代休消化',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('status', 'approved');
        $this->assertSame([self::SHORTAGE], $response->json('warnings'));
    }
}
