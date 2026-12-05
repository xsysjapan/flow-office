<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\Attendance\Commands\SwapEmployeeSchedule;
use App\Domain\Attendance\Events\EmployeeCalendarEntryAssigned;
use App\Domain\EventSourcing\CommandBus;
use App\Models\AttendanceLock;
use App\Models\AttendanceShiftSwapRequest;
use App\Models\ShiftSwapRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserWorkStyleMonthlyAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventSerializers\EventSerializer;
use Tests\TestCase;

/**
 * 振替休日の承認を勤怠文脈のReactor(EmployeeScheduleOnShiftSwapRequestApprovedReactor)が受けて
 * 勤務予定を入れ替える連鎖のシナリオテスト(変更セット20261205-month-submit-guard-and-shiftswap-reactor。UI非依存)。
 * 申請(ShiftSwap)・勤怠の振替休日ビュー・勤務予定(employee_calendar_entries)・stored_events を各ステップの後で確認する。
 * 失敗系は、どの文脈の状態(stored_eventsの件数を含む)も変わっていないことを確認する。
 */
class ShiftSwapAttendanceReactorTest extends TestCase
{
    use RefreshDatabase;
    use ShiftSwapScheduleHelpers;

    /** @return array{0: User, 1: User} */
    private function people(): array
    {
        $employee = User::factory()->create();
        $this->swapWeek($employee, $this->swapWorkStyle());

        return [$employee, User::factory()->create()];
    }

    private function viewStatus(string $requestId): ?string
    {
        return AttendanceShiftSwapRequest::query()->where('request_id', $requestId)->value('status');
    }

    private function eventCount(): int
    {
        return DB::table('stored_events')->count();
    }

    /** @return list<array<string, mixed>> 勤務予定の割当イベントのうち、その申請IDが付いたもの */
    private function swapAssignedEvents(string $requestId): array
    {
        return DB::table('stored_events')
            ->where('event_class', 'employee_calendar_entry.assigned')
            ->get()
            ->map(fn ($row) => json_decode($row->event_properties, true))
            ->filter(fn (array $properties) => ($properties['shiftSwapRequestId'] ?? null) === $requestId)
            ->values()
            ->all();
    }

    public function test_approving_swaps_both_days_through_the_attendance_reactor_even_when_the_substitute_day_is_not_expanded(): void
    {
        [$employee, $approver] = $this->people();
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-24');

        // 申請中: 勤怠の振替休日ビューは pending、勤務予定は変わらない。
        $this->assertSame('pending', $this->viewStatus($requestId));
        $this->assertFalse((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
        $this->assertNull($this->entryOn($employee, '2026-08-24'));

        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertSame('approved', ShiftSwapRequest::query()->findOrFail($requestId)->status);
        $this->assertSame('approved', $this->viewStatus($requestId));

        $target = $this->entryOn($employee, '2026-08-16');
        $this->assertTrue((bool) $target->is_working_day);
        $this->assertFalse((bool) $target->is_legal_holiday);
        $this->assertSame('2026-08-16 09:00:00', $target->planned_start_at->format('Y-m-d H:i:s'));

        // 振替先日の行は勤怠側が作る(労働日だった勤務予定が休日になる)。
        $substitute = $this->entryOn($employee, '2026-08-24');
        $this->assertNotNull($substitute);
        $this->assertFalse((bool) $substitute->is_working_day);
        $this->assertTrue((bool) $substitute->is_legal_holiday);
        $this->assertTrue((bool) $substitute->is_manually_overridden);

        // 入れ替えの2つのイベントに申請IDが付く。
        $this->assertCount(2, $this->swapAssignedEvents($requestId));
    }

    public function test_an_unresolvable_substitute_work_style_returns_422_and_leaves_nothing(): void
    {
        [$employee, $approver] = $this->people();
        $this->unresolvableSubstituteFixture($employee);
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-09-01');
        $events = $this->eventCount();

        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")
            ->assertUnprocessable()->assertJsonPath('message', '振替先の働き方を特定できないため承認できません。');

        $this->assertSame('submitted', ShiftSwapRequest::query()->findOrFail($requestId)->status);
        $this->assertSame('pending', $this->viewStatus($requestId));
        $this->assertNull($this->entryOn($employee, '2026-09-01'));
        $this->assertFalse((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
        $this->assertSame($events, $this->eventCount());
    }

    /**
     * 8月だけに働き方の月次割当があり、対象日の行の働き方は存在しないID(欠損データの再現)になっている
     * (9月の振替先日の働き方は特定できない)。
     */
    private function unresolvableSubstituteFixture(User $employee): void
    {
        // テストのトランザクションは確定しないため、外部キーの検査を確定まで遅らせて欠損を作る。
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $this->entryOn($employee, '2026-08-16')->update(['work_style_id' => (string) Str::uuid()]);
        UserWorkStyleMonthlyAssignment::query()->create([
            'user_id' => $employee->id, 'year_month' => '2026-08',
            'work_style_id' => \App\Models\WorkStyle::query()->firstOrFail()->id, 'assigned_by_user_id' => $employee->id,
        ]);
        $this->assertNull(SystemSetting::current()->defaultWorkStyle);
    }

    public function test_a_direct_request_without_approval_swaps_and_a_failing_attendance_side_cancels_the_whole_request(): void
    {
        SystemSetting::current()->update(['shift_swap_requires_approval' => false]);
        [$employee] = $this->people();

        $this->actingAs($employee)->postJson('/api/shift-swap/requests', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24',
        ])->assertSuccessful();
        $requestId = ShiftSwapRequest::query()->where('user_id', $employee->id)->value('id');
        $this->assertSame('approved', $this->viewStatus($requestId));
        $this->assertTrue((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
        $this->assertTrue((bool) $this->entryOn($employee, '2026-08-24')->is_legal_holiday);

        // 勤怠側が失敗する(振替先日の働き方を特定できない)直接の申請は、申請ごと取り消される。
        [$other] = $this->people();
        $this->unresolvableSubstituteFixture($other);
        $before = $this->eventCount();
        $requests = ShiftSwapRequest::query()->count();

        $this->actingAs($other)->postJson('/api/shift-swap/requests', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-09-01',
        ])->assertUnprocessable()->assertJsonPath('message', '振替先の働き方を特定できないため承認できません。');

        $this->assertSame($requests, ShiftSwapRequest::query()->count());
        $this->assertSame(0, AttendanceShiftSwapRequest::query()->where('employee_id', $other->id)->count());
        $this->assertSame($before, $this->eventCount());
        $this->assertNull($this->entryOn($other, '2026-09-01'));
    }

    public function test_applying_the_same_request_again_does_not_swap_twice(): void
    {
        [$employee, $approver] = $this->people();
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-24');
        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")->assertOk();
        $events = $this->eventCount();

        app(CommandBus::class)->dispatch(new SwapEmployeeSchedule(
            shiftSwapRequestId: $requestId,
            userId: $employee->id,
            targetDate: '2026-08-16',
            substituteDate: '2026-08-24',
            viaReactor: true,
            initiatedByUserId: $approver->id,
        ));

        $this->assertSame($events, $this->eventCount());
        $this->assertTrue((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
        $this->assertTrue((bool) $this->entryOn($employee, '2026-08-24')->is_legal_holiday);
        $this->assertCount(2, $this->swapAssignedEvents($requestId));
    }

    public function test_a_day_with_actual_work_recorded_after_the_request_blocks_the_approval(): void
    {
        [$employee, $approver] = $this->people();
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-12');

        // 申請後に振替先日(水曜)の勤務実績が入る。
        $this->actingAs($employee)->postJson('/api/attendance/days', [
            'user_id' => $employee->id,
            'work_date' => '2026-08-12',
            'actual_start_at' => '2026-08-12T09:00:00+09:00',
            'actual_end_at' => '2026-08-12T17:00:00+09:00',
            'breaks' => [],
            'reason' => 'テスト勤務',
        ])->assertCreated();
        $events = $this->eventCount();

        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")->assertUnprocessable();

        $this->assertSame('submitted', ShiftSwapRequest::query()->findOrFail($requestId)->status);
        $this->assertSame('pending', $this->viewStatus($requestId));
        $this->assertFalse((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
        $this->assertTrue((bool) $this->entryOn($employee, '2026-08-12')->is_working_day);
        $this->assertSame($events, $this->eventCount());
    }

    public function test_a_second_request_on_the_same_date_is_rejected_while_the_first_is_pending(): void
    {
        [$employee, $approver] = $this->people();
        $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-12');
        $events = $this->eventCount();

        // 同じ日付(振替先日が同じ)・日付の一部が重なる申請はどちらも拒む。
        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $approver->id,
        ])->assertUnprocessable();
        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-13', 'approver_user_id' => $approver->id,
        ])->assertUnprocessable();

        $this->assertSame(1, ShiftSwapRequest::query()->count());
        $this->assertSame($events, $this->eventCount());
    }

    public function test_a_new_request_on_the_same_date_is_allowed_after_the_first_is_cancelled(): void
    {
        [$employee, $approver] = $this->people();
        $first = $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-12');
        $this->actingAs($employee)->postJson("/api/shift-swap/requests/{$first}/cancel")->assertOk();

        $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-12');

        $this->assertSame(2, ShiftSwapRequest::query()->count());
    }

    public function test_a_locked_month_blocks_the_approval_and_the_requester_can_cancel(): void
    {
        [$employee, $approver] = $this->people();
        // 月をまたぐ振替(対象日 8月・振替先日 9月)。締めの運用は attendance_locks で表す(リリース前から残る申請中の想定)。
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-09-01');
        $events = $this->eventCount();

        foreach ([['2026-08-01', '2026-08-31'], ['2026-09-01', '2026-09-30']] as [$from, $to]) {
            $lock = AttendanceLock::query()->create([
                'scope_type' => AttendanceLock::SCOPE_MONTH,
                'period_start_date' => $from,
                'period_end_date' => $to,
                'user_id' => $employee->id,
                'locked_at' => Carbon::now(),
            ]);

            // 片方の月だけが締め済みでも422。勤務予定・申請・ビューは承認前のまま。
            $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")->assertUnprocessable();
            $this->assertSame('submitted', ShiftSwapRequest::query()->findOrFail($requestId)->status);
            $this->assertSame('pending', $this->viewStatus($requestId));
            $this->assertFalse((bool) $this->entryOn($employee, '2026-08-16')->is_working_day);
            $this->assertNull($this->entryOn($employee, '2026-09-01'));
            $this->assertSame($events, $this->eventCount());

            if ($from === '2026-08-01') {
                $lock->delete();
            }
        }

        // 申請者の取消で解消できる(勤務予定は未変更なので締め判定は不要)。
        $this->actingAs($employee)->postJson("/api/shift-swap/requests/{$requestId}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame('cancelled', $this->viewStatus($requestId));
    }

    public function test_an_assigned_event_stored_before_the_request_id_existed_reads_it_as_null(): void
    {
        $json = json_encode([
            'userId' => 'u', 'workDate' => '2026-08-16', 'workStyleId' => null, 'shiftPatternId' => null, 'dayType' => 'weekday',
            'isWorkingDay' => true, 'isLegalHoliday' => false, 'isCompanyHoliday' => false, 'plannedStartAt' => null,
            'plannedEndAt' => null, 'plannedBreakMinutes' => 0, 'plannedBreakStartAt' => null, 'plannedBreakEndAt' => null,
            'isPublished' => true, 'isManuallyOverridden' => false, 'assignedByUserId' => 'u',
            'scheduleState' => null, 'entryType' => null, 'sourceType' => null, 'bulkOperationId' => null,
        ]);

        $event = app(EventSerializer::class)->deserialize(EmployeeCalendarEntryAssigned::class, $json, 1);

        $this->assertInstanceOf(EmployeeCalendarEntryAssigned::class, $event);
        $this->assertNull($event->shiftSwapRequestId);
    }
}
