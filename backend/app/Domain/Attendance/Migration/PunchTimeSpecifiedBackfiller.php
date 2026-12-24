<?php

namespace App\Domain\Attendance\Migration;

use App\Domain\EventSourcing\Correction\StoredEventCorrectionPlan;
use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 過去の打刻イベントに「時刻指定」の区別(isTimeSpecified)を、旧コードの書き手で決められる分だけ書き込む
 * (変更セット 20261224-punch-time-specified 決定3。.claude/skills/data-correction の部分的な書き換え)。
 *
 * - attendance_punch.corrected: 訂正は利用者が時刻を入力した操作でしか作られない → true。
 * - attendance_punch.recorded のうち source が device:*・system・integration* → false(押した瞬間の時刻。
 *   旧コードでも端末打刻は device:<種別> のみを書いていた)。
 * - source=web の recorded: 打刻ボタンか日次画面からの入力か決められないため書き換えない(null のまま)。
 * - それ以外の source(旧 POST /attendance-punches が申告値を保存していた時期の自由記述。ic_card・mobile等):
 *   端末経路では書かれていない値のため推測で false にせず、書き換えない(null のまま)。
 * - 既に isTimeSpecified の項目があるイベントは触らない(新しいコードで記録されたもの・2回目の実行)。
 *
 * 手順: 計画(読み取りのみ)→ 試し実行(何も書かない。ReadModelの作り直しの差分を dry-run で確かめる)→
 * 本実行(バックアップ表を作ってから、stored_events を書き換え。補正ログに修正前の内容を残す)→
 * 1トランザクションで ReadModel を作り直し、検証(attendance_punches 以外のテーブルが変わらず、
 * 各行の is_time_specified が意図した値で、それ以外の列は作り直し前と同じ)。検証が合わなければ例外にする。
 * バックアップ表は残る。イベントの書き換えは補正ログで冪等(再実行しても修正済みの行は触らない)。
 */
final class PunchTimeSpecifiedBackfiller
{
    public const CORRECTION_KEY = 'punch-time-specified-20261224';

    public const BACKUP_PREFIX = 'stored_events_backup_punch_time_';

    public function __construct(
        private readonly ReadModelRebuilder $rebuilder,
        private readonly StoredEventCorrector $corrector,
    ) {}

    /**
     * @return array<string, mixed> 要約。status は blocked(問題あり。何も書いていない)・nothing(対象なし)・done
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $plan = $this->plan();
        ReadModelRebuilder::heartbeat();

        $status = $plan['problems'] !== [] ? 'blocked' : ($plan['rewrites'] === [] ? 'nothing' : 'done');
        $summary = [
            'status' => $status,
            'dry_run' => $dryRun,
            'problems' => $plan['problems'],
            'counts' => $plan['counts'],
            'unchanged_sources' => $plan['unchanged_sources'],
            'rewrites' => $plan['preview'],
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
        ];
        if ($status !== 'done') {
            return $summary;
        }

        if ($dryRun) {
            // 作り直しの差分だけを確かめる(何も残さない)。
            $rebuild = $this->rebuilder->rebuild(true, $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];

            return $summary;
        }

        $before = $this->punchSnapshot();

        $backupTable = self::BACKUP_PREFIX.now()->format('YmdHis');
        $summary['backup_table'] = $backupTable;
        $this->corrector->apply(
            new StoredEventCorrectionPlan(self::CORRECTION_KEY, '過去の打刻イベントに isTimeSpecified を書き込む(時刻指定の区別)', $plan['rewrites']),
            $backupTable,
        );
        ReadModelRebuilder::heartbeat();

        // 外部キーの切り替えはトランザクションの外で行う(SQLiteはトランザクション内で変えられない。RequestTypeEventMigratorと同じ)。
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $rebuild = $this->rebuilder->rebuild(false, $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];

            $this->verify($before, $plan['expectations'], $rebuild['tables']);

            DB::commit();
        } catch (Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        return $summary;
    }

    /**
     * 読み取りのみ。問題があれば problems に積む(呼び出し側は何も書かない)。
     *
     * @return array{problems: list<string>, counts: array<string, int>, unchanged_sources: array<string, int>, rewrites: list<StoredEventRewrite>, expectations: array<string, bool>, preview: list<array<string, mixed>>}
     */
    public function plan(): array
    {
        $problems = [];
        $counts = ['corrected_true' => 0, 'recorded_false' => 0, 'recorded_web_untouched' => 0, 'recorded_unknown_untouched' => 0, 'already_set' => 0];
        $unchanged = [];
        $rewrites = [];
        $expectations = [];
        $preview = [];

        DB::table('stored_events')
            ->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])
            ->orderBy('id')
            ->select(['id', 'event_class', 'aggregate_uuid', 'event_properties'])
            ->chunkById(500, function ($events) use (&$problems, &$counts, &$unchanged, &$rewrites, &$expectations, &$preview): void {
                foreach ($events as $event) {
                    $properties = json_decode((string) $event->event_properties, true);
                    if (! is_array($properties)) {
                        $problems[] = "stored_events.id={$event->id} の payload を読めません。";

                        continue;
                    }
                    if (array_key_exists('isTimeSpecified', $properties)) {
                        $counts['already_set']++;

                        continue;
                    }

                    if ($event->event_class === 'attendance_punch.corrected') {
                        $value = true;
                        $counts['corrected_true']++;
                        $rowId = (string) ($properties['correctedPunchId'] ?? '');
                    } else {
                        $source = (string) ($properties['source'] ?? '');
                        $rowId = (string) $event->aggregate_uuid;
                        if ($source === 'web') {
                            $counts['recorded_web_untouched']++;

                            continue;
                        }
                        if (str_starts_with($source, 'device:') || $source === 'system' || str_starts_with($source, 'integration')) {
                            $value = false;
                            $counts['recorded_false']++;
                        } else {
                            $counts['recorded_unknown_untouched']++;
                            $unchanged[$source] = ($unchanged[$source] ?? 0) + 1;

                            continue;
                        }
                    }

                    $properties['isTimeSpecified'] = $value;
                    $rewrites[] = StoredEventRewrite::rewrite((int) $event->id, $properties);
                    $expectations[$rowId] = $value;
                    if (count($preview) < 50) {
                        $preview[] = ['stored_event_id' => (int) $event->id, 'event_class' => $event->event_class, 'source' => $properties['source'] ?? null, 'is_time_specified' => $value];
                    }
                }
            });

        return [
            'problems' => $problems,
            'counts' => $counts,
            'unchanged_sources' => $unchanged,
            'rewrites' => $rewrites,
            'expectations' => $expectations,
            'preview' => $preview,
        ];
    }

    /**
     * 打刻の行の内容(is_time_specified を除く)。作り直しの前後で比べる。
     *
     * @return list<string>
     */
    private function punchSnapshot(): array
    {
        $lines = DB::table('attendance_punches')->get()->map(function ($row): string {
            $values = collect((array) $row)->except('is_time_specified')->sortKeys()->all();

            return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        })->all();
        sort($lines, SORT_STRING);

        return $lines;
    }

    /**
     * @param  list<string>  $before
     * @param  array<string, bool>  $expectations  打刻の行ID => 意図した is_time_specified
     * @param  list<array{table: string, before: int, after: int, changed: bool}>  $tables
     */
    private function verify(array $before, array $expectations, array $tables): void
    {
        $changed = array_values(array_map(
            fn (array $row) => $row['table'],
            array_filter($tables, fn (array $row) => $row['changed']),
        ));
        if (array_diff($changed, ['attendance_punches']) !== []) {
            throw new RuntimeException('作り直しで打刻以外のReadModelが変わりました('.implode(', ', $changed).')。ReadModelを戻せないため、作り直しを止めて原因を確認してください。');
        }

        if ($this->punchSnapshot() !== $before) {
            throw new RuntimeException('作り直しで打刻の行の内容(is_time_specified 以外)が変わりました。');
        }

        foreach ($expectations as $rowId => $expected) {
            $actual = DB::table('attendance_punches')->where('id', $rowId)->value('is_time_specified');
            if ($actual === null || (bool) $actual !== $expected) {
                throw new RuntimeException("打刻 {$rowId} の is_time_specified が意図した値になりません(期待 ".($expected ? 'true' : 'false').')。');
            }
        }
    }
}
