<?php

namespace App\Domain\Attendance\Handlers;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use App\Domain\Attendance\Commands\SwapEmployeeSchedule;
use App\Domain\Attendance\Services\ShiftSwappableDayPolicy;
use App\Domain\Attendance\Services\WorkStyleFallbackResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\EmployeeCalendarEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 振替休日の承認を勤務予定へ反映する。対象日・振替先日それぞれのEmployeeCalendarEntryの休日区分・所定時刻を
 * 丸ごと入れ替える(旧ShiftSwapRequestApproverの処理を勤怠文脈へ移したもの)。
 *
 * 手順: (a) 同じ申請IDで適用済みなら何もしない(冪等)、(b) 両日の実績・締め判定(申請時と同じShiftSwappableDayPolicy)、
 * (c) 振替先日にまだ勤務予定行が展開されていない場合(固定勤務は将来日のシフト行が未展開のことが多い)は、
 * 働き方から通常の勤務日として作成(解決できなければ422)、(d) 入れ替え。作成と入れ替えは1つの
 * persistInTransactionで永続化し、各assignにshiftSwapRequestIdを付ける。
 *
 * @implements CommandHandler<SwapEmployeeSchedule>
 */
class SwapEmployeeScheduleHandler implements CommandHandler
{
    public function __construct(
        private readonly ShiftSwappableDayPolicy $swappable,
        private readonly WorkStyleFallbackResolver $workStyleFallbackResolver,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof SwapEmployeeSchedule);

        $targetAssignment = EmployeeCalendarEntry::query()
            ->where('user_id', $command->userId)
            ->whereDate('work_date', $command->targetDate)
            ->first();

        // (a) 冪等性: 対象日の行が同じ申請IDで入れ替え済みなら何もしない。
        if ($targetAssignment !== null
            && EmployeeCalendarEntryAggregate::retrieve($targetAssignment->id)->hasAppliedShiftSwap($command->shiftSwapRequestId)) {
            return null;
        }

        // (b) 申請から承認までの間に実績・締め・別の変更が入りうるため、両日を再検証する。
        $this->swappable->assertSwappable($command->userId, $command->targetDate);
        $this->swappable->assertSwappable($command->userId, $command->substituteDate);

        if ($targetAssignment === null) {
            throw new DomainRuleException('対象日の勤務予定が見つからないため承認できません。');
        }

        $assignedByUserId = $command->initiatedByUserId ?? $command->userId;
        $aggregates = [];

        $substituteAssignment = EmployeeCalendarEntry::query()
            ->where('user_id', $command->userId)
            ->whereDate('work_date', $command->substituteDate)
            ->first();

        $targetSnapshot = $this->snapshot($targetAssignment);

        if ($substituteAssignment !== null) {
            $substituteId = $substituteAssignment->id;
            $substituteSnapshot = $this->snapshot($substituteAssignment);
            $substituteAggregate = EmployeeCalendarEntryAggregate::retrieve($substituteId);
            $substituteWorkStyleId = $substituteAssignment->work_style_id;
            $substituteShiftPatternId = $substituteAssignment->shift_pattern_id;
            $substitutePublished = $substituteAssignment->is_published;
        } else {
            // (c) 振替先日が未展開: 働き方を解決して通常の勤務日として作成する。
            $substituteId = (string) Str::uuid();
            $substituteDate = Carbon::parse($command->substituteDate)->startOfDay();
            $workStyle = $this->workStyleFallbackResolver->resolveForUser($command->userId, $substituteDate->copy())
                ?? $targetAssignment->workStyle;

            if ($workStyle === null) {
                throw new DomainRuleException('振替先の働き方を特定できないため承認できません。');
            }

            $plannedStartAt = $workStyle->default_start_time !== null
                ? $substituteDate->copy()->setTimeFromTimeString($workStyle->default_start_time) : null;
            $plannedEndAt = $workStyle->default_end_time !== null
                ? $substituteDate->copy()->setTimeFromTimeString($workStyle->default_end_time) : null;

            $substituteAggregate = EmployeeCalendarEntryAggregate::retrieve($substituteId)->assign(
                userId: $command->userId,
                workDate: $substituteDate->toDateString(),
                workStyleId: $workStyle->id,
                shiftPatternId: null,
                dayType: 'weekday',
                isWorkingDay: true,
                isLegalHoliday: false,
                isCompanyHoliday: false,
                plannedStartAt: $plannedStartAt?->toIso8601String(),
                plannedEndAt: $plannedEndAt?->toIso8601String(),
                plannedBreakMinutes: $workStyle->default_break_minutes ?? 0,
                plannedBreakStartAt: null,
                plannedBreakEndAt: null,
                isPublished: true,
                isManuallyOverridden: false,
                assignedByUserId: $assignedByUserId,
            );
            $substituteSnapshot = [
                'day_type' => 'weekday',
                'is_working_day' => true,
                'is_legal_holiday' => false,
                'is_company_holiday' => false,
                'planned_start_time' => $plannedStartAt?->format('H:i:s'),
                'planned_end_time' => $plannedEndAt?->format('H:i:s'),
                'planned_break_minutes' => $workStyle->default_break_minutes ?? 0,
                'planned_break_start_time' => null,
                'planned_break_end_time' => null,
            ];
            $substituteWorkStyleId = $workStyle->id;
            $substituteShiftPatternId = null;
            $substitutePublished = true;
        }

        $targetDate = $targetAssignment->work_date;
        $substituteWorkDate = Carbon::parse($command->substituteDate)->startOfDay();

        // (d) 入れ替え。
        $aggregates[] = EmployeeCalendarEntryAggregate::retrieve($targetAssignment->id)->assign(
            userId: $targetAssignment->user_id,
            workDate: $targetDate->toDateString(),
            workStyleId: $targetAssignment->work_style_id,
            shiftPatternId: $targetAssignment->shift_pattern_id,
            dayType: $substituteSnapshot['day_type'],
            isWorkingDay: $substituteSnapshot['is_working_day'],
            isLegalHoliday: $substituteSnapshot['is_legal_holiday'],
            isCompanyHoliday: $substituteSnapshot['is_company_holiday'],
            plannedStartAt: $this->combineDateWithTime($targetDate, $substituteSnapshot['planned_start_time']),
            plannedEndAt: $this->combineDateWithTime($targetDate, $substituteSnapshot['planned_end_time']),
            plannedBreakMinutes: $substituteSnapshot['planned_break_minutes'],
            plannedBreakStartAt: $this->combineDateWithTime($targetDate, $substituteSnapshot['planned_break_start_time']),
            plannedBreakEndAt: $this->combineDateWithTime($targetDate, $substituteSnapshot['planned_break_end_time']),
            isPublished: $targetAssignment->is_published,
            isManuallyOverridden: true,
            assignedByUserId: $assignedByUserId,
            shiftSwapRequestId: $command->shiftSwapRequestId,
        );
        $aggregates[] = $substituteAggregate->assign(
            userId: $command->userId,
            workDate: $substituteWorkDate->toDateString(),
            workStyleId: $substituteWorkStyleId,
            shiftPatternId: $substituteShiftPatternId,
            dayType: $targetSnapshot['day_type'],
            isWorkingDay: $targetSnapshot['is_working_day'],
            isLegalHoliday: $targetSnapshot['is_legal_holiday'],
            isCompanyHoliday: $targetSnapshot['is_company_holiday'],
            plannedStartAt: $this->combineDateWithTime($substituteWorkDate, $targetSnapshot['planned_start_time']),
            plannedEndAt: $this->combineDateWithTime($substituteWorkDate, $targetSnapshot['planned_end_time']),
            plannedBreakMinutes: $targetSnapshot['planned_break_minutes'],
            plannedBreakStartAt: $this->combineDateWithTime($substituteWorkDate, $targetSnapshot['planned_break_start_time']),
            plannedBreakEndAt: $this->combineDateWithTime($substituteWorkDate, $targetSnapshot['planned_break_end_time']),
            isPublished: $substitutePublished,
            isManuallyOverridden: true,
            assignedByUserId: $assignedByUserId,
            shiftSwapRequestId: $command->shiftSwapRequestId,
        );

        AggregateRoot::persistInTransaction(...$aggregates);

        return null;
    }

    /**
     * 休日区分・所定時刻を、日付に依存しない形(時刻のみ)でスナップショットする。入れ替え先の行自身のwork_dateと
     * 組み合わせて再構成する(combineDateWithTime参照)。
     *
     * @return array{day_type: string, is_working_day: bool, is_legal_holiday: bool, is_company_holiday: bool, planned_start_time: ?string, planned_end_time: ?string, planned_break_minutes: int, planned_break_start_time: ?string, planned_break_end_time: ?string}
     */
    private function snapshot(EmployeeCalendarEntry $assignment): array
    {
        return [
            'day_type' => $assignment->day_type,
            'is_working_day' => $assignment->is_working_day,
            'is_legal_holiday' => $assignment->is_legal_holiday,
            'is_company_holiday' => $assignment->is_company_holiday,
            'planned_start_time' => $assignment->planned_start_at?->format('H:i:s'),
            'planned_end_time' => $assignment->planned_end_at?->format('H:i:s'),
            'planned_break_minutes' => $assignment->planned_break_minutes,
            'planned_break_start_time' => $assignment->planned_break_start_at?->format('H:i:s'),
            'planned_break_end_time' => $assignment->planned_break_end_at?->format('H:i:s'),
        ];
    }

    private function combineDateWithTime(Carbon $date, ?string $time): ?string
    {
        if ($time === null) {
            return null;
        }

        return $date->copy()->setTimeFromTimeString($time)->toIso8601String();
    }
}
