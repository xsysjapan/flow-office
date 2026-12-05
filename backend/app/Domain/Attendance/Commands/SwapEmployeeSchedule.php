<?php

namespace App\Domain\Attendance\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 振替休日の承認を勤怠の勤務予定へ反映する(対象日と振替先日の勤務予定を入れ替える。
 * 振替休日申請文脈の承認イベントから発行するReactorのCommand)。
 *
 * 社員・対象日・振替先日はReactorが勤怠の振替休日ビュー(attendance_shift_swap_requests)から渡す。
 * 処理内容: (a) 両日の締め判定・実績判定、(b) 振替先日の勤務予定が未展開なら働き方から作成、(c) 入れ替え。
 * 同じ申請ID(shiftSwapRequestId)の再実行は何もしない。
 */
class SwapEmployeeSchedule implements Command
{
    public function __construct(
        public readonly string $shiftSwapRequestId,
        public readonly string $userId,
        public readonly string $targetDate,
        public readonly string $substituteDate,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
