<?php

namespace App\Console\Commands;

use App\Services\EventSourcing\CorrectionPendingService;
use Illuminate\Console\Command;

/**
 * 補正待ちの判定の記録(全検出器が0だった完了の記録)を消し、次の判定で全件を走査し直す
 * (`CorrectionPendingService`。配備後・移行の外での書き込みで新しい保留が生まれた疑いがあるときに使う)。
 * データは書き換えない。
 */
class RecheckCorrectionPendingCommand extends Command
{
    protected $signature = 'correction-pending:recheck';

    protected $description = '補正待ちの判定の記録を消し、旧形式のイベントの検出器で全件を走査し直して結果を表示する(データは書き換えない)。';

    public function handle(CorrectionPendingService $service): int
    {
        $service->forget();
        $pending = $service->isPending();
        $this->info($pending ? '補正待ちです(旧形式のイベントが残っています)。' : '補正待ちではありません。');

        return self::SUCCESS;
    }
}
