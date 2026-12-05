<?php

namespace App\Services\EventSourcing;

use App\Domain\EventSourcing\Rebuild\LegacyBooleanPropertyDetector;
use App\Domain\EventSourcing\Rebuild\LegacyGrantRuleDetector;
use App\Domain\EventSourcing\Rebuild\LegacyCalendarBulkOperationTargetIdDetector;
use App\Domain\EventSourcing\Rebuild\LegacyUserSettingsDetector;
use App\Domain\EventSourcing\Rebuild\LegacySpecialLeaveTypeDetector;
use App\Domain\EventSourcing\Rebuild\LegacyWorkflowDraftedDetector;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 「補正待ち」か(旧形式のイベントの検出器のどれかが陽性か)を返す
 * (docs/changesets/20261124-correction-pending-maintenance/spec.md 論点1)。
 * 全APIのミドルウェアとスケジューラーから呼ばれるため、結果を保存して走査の回数を抑える。
 * 補正のコマンドが終わったとき(成功・失敗とも)に`forget()`で消す(`AdminCommandRunner`・`ReadModelRebuildRunService`)。読むだけで、書かない。
 *
 * 保存の仕組み(既存のキャッシュ・既定は database ストア。消えても再判定されるだけで安全側に働く):
 * - 保留あり: `CACHE_KEY` に結果と判定時刻を置き、`TTL_SECONDS` の間は再走査しない。
 * - 全検出器が0: `COMPLETE_KEY` に検出器の一覧から作った版(署名)を永続化し、以後は版が変わらない限り走査しない。
 *   検出器を足した配備では版が変わるので、自動で再判定される。新しい保留が生まれうる契機(移行・補正コマンドの完了)は `forget()` で消す。
 *   手動の再判定は `php artisan tinker` で `forget()` を呼ぶ(docs/27)。
 * - 再計算は `Cache::lock` で1つに絞る。ロックを取れなかったリクエストは待たず、保存されている古い値で判定する(無ければ止めない)。
 * - 走査が例外を投げたら止めない(false。現状維持)。理由: 補正待ちは全APIを503にするため、検出器の障害(DB・キャッシュの一時的な障害を含む)で
 *   全体を止めない。旧形式の行による作り直しは `RebuildBlockers`(検出器)で別に拒否されるので、ここを止めなくても誤った作り直しは起きない。
 */
class CorrectionPendingService
{
    public const CACHE_KEY = 'correction-pending';

    /** 全検出器が0だった記録(検出器の一覧の版の署名を値に持つ。永続化)。 */
    public const COMPLETE_KEY = 'correction-pending:complete';

    public const LOCK_KEY = 'correction-pending:lock';

    public const TTL_SECONDS = 60;

    /** 再計算のロックの期限(プロセスが落ちたときの解放用。通常の走査はこれより短い)。 */
    public const LOCK_SECONDS = 300;

    public const MESSAGE = 'システムのメンテナンス(データの補正の待ち)中です。管理者が補正を実行するまで、しばらくお待ちください。';

    /** 旧形式のイベントの検出器の一覧。増減すると完了の記録の版が変わり、再判定される。 */
    private const DETECTORS = [
        LegacyBooleanPropertyDetector::class,
        LegacyUserSettingsDetector::class,
        LegacyCalendarBulkOperationTargetIdDetector::class,
        LegacyGrantRuleDetector::class,
        LegacyWorkflowDraftedDetector::class,
        LegacySpecialLeaveTypeDetector::class,
    ];

    public function isPending(): bool
    {
        try {
            if ($this->isCompleted()) {
                return false;
            }

            $fresh = $this->freshValue(Cache::get(self::CACHE_KEY));
            if ($fresh !== null) {
                return $fresh;
            }

            return $this->recalculate();
        } catch (Throwable) {
            // テーブルが無い環境(migrate前)・キャッシュの障害では、止めない。
            return false;
        }
    }

    /** 保存された判定の記録を消す(次の判定で全件を走査し直す)。補正・移行のコマンドの終了時に呼ぶ。 */
    public function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::COMPLETE_KEY);
        } catch (Throwable) {
            // キャッシュの障害で、補正の記録の更新を失敗させない。
        }
    }

    /** 再計算を1つに絞って走査する。ロックを取れなければ待たず、保存されている古い値で判定する。 */
    private function recalculate(): bool
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $stored = Cache::get(self::CACHE_KEY);

            return is_array($stored) && ($stored['pending'] ?? false) === true;
        }

        try {
            // ロックを待つ間に別のリクエストが判定を終えていれば、その結果を使う。
            if ($this->isCompleted()) {
                return false;
            }
            $fresh = $this->freshValue(Cache::get(self::CACHE_KEY));
            if ($fresh !== null) {
                return $fresh;
            }

            $pending = $this->detect();
            if ($pending) {
                Cache::forever(self::CACHE_KEY, ['pending' => true, 'checked_at' => now()->getTimestamp()]);
            } else {
                Cache::forever(self::COMPLETE_KEY, $this->signature());
                Cache::forget(self::CACHE_KEY);
            }

            return $pending;
        } finally {
            $lock->release();
        }
    }

    /** 完了の記録があり、その版が今の検出器の一覧と同じか。 */
    private function isCompleted(): bool
    {
        return Cache::get(self::COMPLETE_KEY) === $this->signature();
    }

    /** 保存された判定が TTL 以内なら、その結果(true/false)。古い・無いなら null。 */
    private function freshValue(mixed $stored): ?bool
    {
        if (! is_array($stored) || ! isset($stored['pending'], $stored['checked_at'])) {
            return null;
        }
        if (now()->getTimestamp() - (int) $stored['checked_at'] >= self::TTL_SECONDS) {
            return null;
        }

        return (bool) $stored['pending'];
    }

    private function signature(): string
    {
        return md5(implode('|', self::DETECTORS));
    }

    private function detect(): bool
    {
        foreach (self::DETECTORS as $detector) {
            if ((new $detector)->count() > 0) {
                return true;
            }
        }

        return false;
    }
}
