<?php

namespace App\Console\Commands;

use App\Domain\EventSourcing\Rebuild\RebuildBlockers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\EventSourcing\Projectionist;

/** Backward-compatible entry point backed by Spatie's replay command. */
final class RebuildProjectionsCommand extends Command
{
    protected $signature = 'projections:rebuild {projector? : Projector short or fully-qualified class name}';

    protected $description = 'Replay stored_events to Spatie projectors';

    public function handle(Projectionist $projectionist): int
    {
        // 作り直しと同じ拒否(`RebuildBlockers`)。旧形式のイベント(真偽値・利用者の設定値・一括操作・付与ルール・特別休暇の種別・ワークフローの起票)が
        // 残っている間は、再生が例外になる・旧形式の表を書き換えるため拒否する(docs/27 の「作り直しは拒否」)。文言はリリース移行を案内する。
        try {
            RebuildBlockers::preservedTables([]);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $requested = $this->argument('projector');
        $arguments = ['--force' => true];

        if ($requested !== null) {
            $projector = $projectionist->getProjectors()->first(
                fn ($projector) => get_class($projector) === ltrim($requested, '\\')
                    || Str::afterLast(get_class($projector), '\\') === $requested,
            );
            if ($projector === null) {
                $this->error("Projector [{$requested}] is not registered.");

                return self::FAILURE;
            }
            $arguments['projector'] = [get_class($projector)];
        }

        $exitCode = Artisan::call('event-sourcing:replay', $arguments, $this->output);

        return $exitCode === 0 ? self::SUCCESS : self::FAILURE;
    }
}
