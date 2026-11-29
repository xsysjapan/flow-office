<?php

namespace App\Domain\SpecialLeave\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\SpecialLeave\Aggregates\SpecialLeaveGrantRuleAggregate;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRule;
use Illuminate\Support\Str;

/**
 * 特別休暇の付与ルールを作成する。ルールのIDはここで発番する(UUID。イベントに書いてProjectorはそれを使う)。
 * 省略された項目の既定値はここで決め、イベントに全項目を書く(後のマイグレーションで列の既定値を変えても作り直しの結果が変わらない)。
 *
 * 入力の形式の検査(存在・範囲)は入口(SpecialLeaveController)が行う。このHandlerには業務の検査は無い。
 *
 * @implements CommandHandler<CreateSpecialLeaveGrantRule>
 */
class CreateSpecialLeaveGrantRuleHandler implements CommandHandler
{
    public const DEFAULT_MIN_ATTENDANCE_RATE = 80;

    public const DEFAULT_FIRST_GRANT_AFTER_MONTHS = 0;

    public const DEFAULT_GRANT_CYCLE_MONTHS = 12;

    public const DEFAULT_IS_ACTIVE = true;

    public function handle(Command $command): SpecialLeaveGrantRule
    {
        assert($command instanceof CreateSpecialLeaveGrantRule);

        $ruleId = (string) Str::uuid();

        SpecialLeaveGrantRuleAggregate::retrieve($ruleId)->recordCreated(
            specialLeaveTypeId: $command->specialLeaveTypeId,
            name: $command->name,
            workStyleId: $command->workStyleId,
            minAttendanceRate: $command->minAttendanceRate ?? self::DEFAULT_MIN_ATTENDANCE_RATE,
            firstGrantAfterMonths: $command->firstGrantAfterMonths ?? self::DEFAULT_FIRST_GRANT_AFTER_MONTHS,
            grantCycleMonths: $command->grantCycleMonths ?? self::DEFAULT_GRANT_CYCLE_MONTHS,
            expiresAfterMonths: $command->expiresAfterMonths,
            isActive: $command->isActive ?? self::DEFAULT_IS_ACTIVE,
            steps: array_map(
                fn (array $step): array => [
                    'continuous_service_months' => (int) $step['continuous_service_months'],
                    'grant_days' => (int) $step['grant_days'],
                ],
                array_values($command->steps),
            ),
            actorUserId: $command->actorUserId,
        )->persist();

        return SpecialLeaveGrantRule::query()->with('steps', 'specialLeaveType')->findOrFail($ruleId);
    }
}
