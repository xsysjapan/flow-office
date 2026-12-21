<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Domain\CompensatoryLeaveAccount\Commands\AllocateUnallocatedCompensatoryLeaveUsages;
use App\Domain\EventSourcing\CommandBus;
use App\Models\CompensatoryLeaveUsage;
use Illuminate\Console\Command;

/**
 * データ補正用(仕様 決定6): 確定済みの付与があるのに未充当の代休の消化が残っている口座を、確定済みの付与へ再計画する。
 * 本変更の前に取られた同月内の代休(仮付与の間に承認され未充当のまま残ったもの)を、付与の確定済みの口座から充当し直す。
 *
 * 既定は試し実行(何も記録しない。再計画されるはずの口座と件数を出す)。--execute で実行する。
 * 再計画は`AllocateUnallocatedCompensatoryLeaveUsages`(viaReactor=false)で口座ごとに行い、充当できるものが無い口座は何も記録しない(冪等)。
 * 過去のイベントは書き換えない(充当は実行時点の事実として新しいイベントに記録する)。
 */
#[AdminExecutable(
    label: '代休の未充当消化の再計画',
    rules: [
        'execute' => ['nullable', 'boolean'],
    ],
    ui: [
        'execute' => ['control' => 'checkbox'],
    ],
)]
class AllocateUnallocatedCompensatoryLeaveUsagesCommand extends Command
{
    protected $signature = 'compensatory-leave:allocate-unallocated-usages
        {--execute : 再計画を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '確定済みの付与へ充当できる未充当の代休の消化を、口座ごとに再計画する(既定は試し実行。--execute で実行。冪等)';

    public function handle(CommandBus $commandBus): int
    {
        $execute = (bool) $this->option('execute');

        $userIds = CompensatoryLeaveUsage::query()
            ->where('is_confirmed', true)
            ->where(fn ($query) => $query->where('unallocated_days', '>', 0)->orWhere('unallocated_minutes', '>', 0))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id');

        $targets = 0;
        $usages = 0;

        foreach ($userIds as $userId) {
            $userId = (string) $userId;

            // 試し実行と本実行の両方で、集約を読んで記録されるイベントの内容だけを数える(永続化はしない)。
            $recorded = CompensatoryLeaveAccountAggregate::retrieve(CompensatoryLeaveAccountAggregate::streamIdFor($userId))
                ->forUser($userId)
                ->allocateUnallocatedUsages()
                ->getRecordedEvents();

            if ($recorded === []) {
                continue;
            }

            $count = 0;
            foreach ($recorded as $event) {
                $count += count($event->usages);
            }

            $targets++;
            $usages += $count;
            $this->line("{$userId} の未充当の代休の消化 {$count} 件を再計画します。");

            if ($execute) {
                $commandBus->dispatch(new AllocateUnallocatedCompensatoryLeaveUsages(userId: $userId));
            }
        }

        $this->info($execute
            ? "{$targets} 口座・{$usages} 件の消化を再計画しました。"
            : "{$targets} 口座・{$usages} 件の消化が対象です(試し実行のため未変更)。");

        return self::SUCCESS;
    }
}
