<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Domain\Attendance\Projectors\AttendanceDailyCalculationProjector;
use App\Domain\Attendance\Projectors\AttendanceWeeklyOvertimeAllocationProjector;
use App\Domain\Attendance\Projectors\WorkStyleProjector;
use App\Domain\EventSourcing\Rebuild\LegacyBooleanPropertyDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * 勤怠計算のProjection(勤務形態・日次計算・週40時間超配賦)だけを、表を消さずに再生で作り直す。
 *
 * 作り直しの拒否(`RebuildBlockers`)は付けない: 3つのProjectorが書くのは work_styles と勤怠の派生表(日次計算・週次配賦)だけで、
 * 旧形式の付与ルール・特別休暇の種別・ワークフローの起票の表もイベントも読まない(`ReadModelRebuilder::rebuild` が消す表とは重ならない)。
 * ただし勤務形態のイベント(`work_style.created`)は真偽値の項目名の改名の対象なので、旧項目名の真偽値が残る間は拒否する(`projections:rebuild` と同じ)。
 */
#[AdminExecutable(label: '勤怠計算Projection再構築')]
final class RebuildAttendanceCalculationProjectionsCommand extends Command
{
    protected $signature = 'attendance:rebuild-calculation-projections';

    protected $description = '履歴補正後に勤務形態・日次計算・週40時間超配賦のProjectionだけを再構築する';

    public function handle(LegacyBooleanPropertyDetector $booleanDetector): int
    {
        $booleanCount = $booleanDetector->count();
        if ($booleanCount > 0) {
            $this->error("旧項目名の真偽値のイベントが{$booleanCount}件あります。先に運用コマンド『真偽値のイベント項目名の書き換え』(events:rename-boolean-properties)を実行してください。");

            return self::FAILURE;
        }

        $projectors = [
            WorkStyleProjector::class,
            AttendanceDailyCalculationProjector::class,
            AttendanceWeeklyOvertimeAllocationProjector::class,
        ];

        foreach ($projectors as $projector) {
            $this->info("{$projector} を再構築します。");
            $exitCode = Artisan::call('event-sourcing:replay', [
                'projector' => [$projector],
                '--force' => true,
            ], $this->output);
            if ($exitCode !== self::SUCCESS) {
                $this->error("{$projector} の再構築に失敗しました。");

                return self::FAILURE;
            }
        }

        $this->info('勤怠計算Projectionの再構築が完了しました。');

        return self::SUCCESS;
    }
}
