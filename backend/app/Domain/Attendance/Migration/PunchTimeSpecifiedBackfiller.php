<?php

namespace App\Domain\Attendance\Migration;

use App\Domain\EventSourcing\Correction\StoredEventCorrectionPlan;
use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelRowDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 過去の打刻イベントに「時刻指定」の区別(isTimeSpecified)を、旧コードの書き手で決められる分だけ書き込む
 * (変更セット 20261224-punch-time-specified 決定3。.claude/skills/data-correction の部分的な書き換え)。
 *
 * - attendance_punch.corrected: 訂正は利用者が時刻を入力した操作でしか作られない → true。
 * - attendance_punch.recorded のうち source=web: 打刻ボタンか日次画面からの入力かを、payload の punchedAt の
 *   秒以下(ミリ秒・マイクロ秒を含む)が全て0かで決める。全て0なら true(日次画面は分単位で入力する)、
 *   0でなければ false(打刻ボタンは押した瞬間の秒を持つ)。小数部が無い値は秒まで、秒の無い値は00秒とみなす。
 *   タイムゾーン付きの文字列でも秒以下の判定は変わらない。判定できない形式の値は止める(problems)。
 * - attendance_punch.recorded のうち source が device:*・system・integration*: false(押した時刻)。
 * - それ以外の source(旧 POST /attendance-punches が申告値を保存していた時期の自由記述。mobile等):
 *   推測せず書き換えない(null のまま)。
 * - 既に isTimeSpecified の項目があるイベントは書き換えない(新しいコードで記録されたもの・書き換え済みのもの)。
 *   ただし、その値は ReadModel の期待値に含める。
 *
 * 訂正後の行の actor_user_id は、旧Projectorでは入っていなかったため、作り直しで訂正した利用者
 * (イベントの correctedByUserId)が入る。これは想定された変化として検証で許容する(それ以外の列は変えない)。
 * 作り直しの前後で比べる行の内容からは、created_at・updated_at を除く(Projector は updateOrCreate のため、
 * 作り直すと現在時刻になる。時刻が変わるのは想定された変化)。
 *
 * 手順: 計画(読み取りのみ)→ 試し実行(何も書かない。書き換えが無く ReadModel だけが食い違う場合は、
 * 食い違いを表示する。ReadModel の作り直しの差分を dry-run で確かめ、打刻以外が変わるなら行ごとの診断を出す)→
 * 本実行(書き換えがあるときだけバックアップ表を作ってから、stored_events を書き換え。補正ログに修正前の内容を残す)→
 * 1トランザクションで ReadModel を作り直し、検証(attendance_punches 以外のテーブルが変わらず、
 * 各行の is_time_specified がイベントの値どおりで、actor_user_id 以外の列は作り直し前と同じ)。検証が合わなければ例外にする。
 * バックアップ表は残る。イベントの書き換えは補正ログで冪等(再実行しても修正済みの行は触らない)。
 * 再実行で、イベントは設定済みだが ReadModel がイベントと食い違う(検証失敗後の状態)場合は、
 * 書き換えず ReadModel の作り直しと検証だけを行う。食い違いが無ければ何も変更しない。
 */
final class PunchTimeSpecifiedBackfiller
{
    public const CORRECTION_KEY = 'punch-time-specified-20261224';

    public const BACKUP_PREFIX = 'stored_events_backup_punch_time_';

    public const NON_PUNCH_WARNING = '本実行すると、打刻以外のテーブルが変わるため止まります。';

    /** 作り直しで現在時刻になる列(作り直しの前後の比較から除く)。 */
    private const TIMESTAMP_COLUMNS = ['created_at', 'updated_at'];

    public function __construct(
        private readonly ReadModelRebuilder $rebuilder,
        private readonly StoredEventCorrector $corrector,
    ) {}

    /**
     * @return array<string, mixed> 要約。status は blocked(問題あり。何も書いていない)・nothing(対象なし)・
     *                              mismatch(書き換えは無いが ReadModel がイベントと食い違う。試し実行では何も書いていない)・done。
     *                              warnings・diagnostics は試し実行で、打刻以外のテーブルが変わる場合に載る(本実行は例外メッセージに載せる)
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $plan = $this->plan();
        ReadModelRebuilder::heartbeat();

        $mismatched = $plan['problems'] === [] ? $this->mismatchedRows($plan['expectations']) : [];
        $status = match (true) {
            $plan['problems'] !== [] => 'blocked',
            $plan['rewrites'] !== [] => 'done',
            $mismatched !== [] => 'mismatch',
            default => 'nothing',
        };
        $summary = [
            'status' => $status,
            'dry_run' => $dryRun,
            'problems' => $plan['problems'],
            'counts' => $plan['counts'],
            'by_source' => $plan['by_source'],
            'unchanged_sources' => $plan['unchanged_sources'],
            'rewrites' => $plan['preview'],
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
            'mismatch_count' => count($mismatched),
            'warnings' => [],
            'diagnostics' => [],
        ];
        if ($status === 'blocked' || $status === 'nothing') {
            return $summary;
        }

        if ($dryRun) {
            // 作り直しの差分だけを確かめる(何も残さない)。mismatch の試し実行もここで、打刻以外の診断を出す。
            $rebuild = $this->rebuildWithDiagnostics(true, $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];
            $summary['diagnostics'] = $rebuild['diagnostics'];
            if ($rebuild['diagnostics'] !== []) {
                $summary['warnings'][] = self::NON_PUNCH_WARNING;
            }

            return $summary;
        }

        $before = $this->punchSnapshot();
        $beforeActors = $this->punchActors();

        if ($plan['rewrites'] !== []) {
            $backupTable = self::BACKUP_PREFIX.now()->format('YmdHis');
            $summary['backup_table'] = $backupTable;
            $this->corrector->apply(
                new StoredEventCorrectionPlan(self::CORRECTION_KEY, '過去の打刻イベントに isTimeSpecified を書き込む(時刻指定の区別)', $plan['rewrites']),
                $backupTable,
            );
            ReadModelRebuilder::heartbeat();
        }
        // 書き換えが無い(イベントは設定済み)場合は、ReadModel の作り直しと検証だけを行う。
        $summary['status'] = 'done';

        // 外部キーの切り替えはトランザクションの外で行う(SQLiteはトランザクション内で変えられない。RequestTypeEventMigratorと同じ)。
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $rebuild = $this->rebuildWithDiagnostics(false, $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];

            $this->verify($before, $beforeActors, $plan['expectations'], $plan['actors'], $rebuild['tables'], $rebuild['diagnostics']);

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
     * expectations は、書き換えた後(または既に設定済みの)イベントから見た打刻の is_time_specified の期待値
     * (書き換え対象外の旧い自由記述は null)。
     *
     * @return array{problems: list<string>, counts: array<string, int>, by_source: array<string, array<string, int>>, unchanged_sources: array<string, int>, rewrites: list<StoredEventRewrite>, expectations: array<string, bool|null>, actors: array<string, string>, preview: list<array<string, mixed>>}
     */
    public function plan(): array
    {
        $problems = [];
        $counts = [
            'corrected_true' => 0,
            'recorded_true' => 0,
            'recorded_false' => 0,
            'recorded_untouched' => 0,
            'already_set' => 0,
            'web_zero_seconds' => 0,
            'web_nonzero_seconds' => 0,
        ];
        $bySource = [];
        $unchanged = [];
        $rewrites = [];
        $expectations = [];
        $actors = [];
        $preview = [];

        DB::table('stored_events')
            ->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])
            ->orderBy('id')
            ->select(['id', 'event_class', 'aggregate_uuid', 'event_properties'])
            ->chunkById(500, function ($events) use (&$problems, &$counts, &$bySource, &$unchanged, &$rewrites, &$expectations, &$actors, &$preview): void {
                foreach ($events as $event) {
                    $properties = json_decode((string) $event->event_properties, true);
                    if (! is_array($properties)) {
                        $problems[] = "stored_events.id={$event->id} の payload を読めません。";

                        continue;
                    }
                    $isCorrection = $event->event_class === 'attendance_punch.corrected';

                    if (array_key_exists('isTimeSpecified', $properties)) {
                        $counts['already_set']++;
                        $rowId = $isCorrection ? (string) ($properties['correctedPunchId'] ?? '') : (string) $event->aggregate_uuid;
                        $expectations[$rowId] = self::flag($properties['isTimeSpecified']);
                        if ($isCorrection && is_string($properties['correctedByUserId'] ?? null) && $properties['correctedByUserId'] !== '') {
                            $actors[$rowId] = $properties['correctedByUserId'];
                        }

                        continue;
                    }

                    $source = is_string($properties['source'] ?? null) ? $properties['source'] : '';
                    $sourceKey = $source === '' ? '(空)' : $source;

                    if ($isCorrection) {
                        $value = true;
                        $counts['corrected_true']++;
                        $rowId = (string) ($properties['correctedPunchId'] ?? '');
                        $correctedBy = $properties['correctedByUserId'] ?? null;
                        if (! is_string($correctedBy) || $correctedBy === '') {
                            $problems[] = "stored_events.id={$event->id} の correctedByUserId がありません。";

                            continue;
                        }
                        $actors[$rowId] = $correctedBy;
                    } else {
                        $rowId = (string) $event->aggregate_uuid;
                        if ($source === 'web') {
                            $zero = self::isZeroSecond((string) ($properties['punchedAt'] ?? ''));
                            if ($zero === null) {
                                $problems[] = "stored_events.id={$event->id} の punchedAt の形式を読めません。";

                                continue;
                            }
                            $value = $zero;
                            $counts[$zero ? 'web_zero_seconds' : 'web_nonzero_seconds']++;
                        } elseif (str_starts_with($source, 'device:') || $source === 'system' || str_starts_with($source, 'integration')) {
                            $value = false;
                        } else {
                            $counts['recorded_untouched']++;
                            $unchanged[$source] = ($unchanged[$source] ?? 0) + 1;
                            $bySource[$sourceKey]['untouched'] = ($bySource[$sourceKey]['untouched'] ?? 0) + 1;
                            $expectations[$rowId] = null;

                            continue;
                        }
                    }

                    $counts[$value ? 'recorded_true' : 'recorded_false'] += $isCorrection ? 0 : 1;
                    $bySource[$sourceKey][$value ? 'true' : 'false'] = ($bySource[$sourceKey][$value ? 'true' : 'false'] ?? 0) + 1;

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
            'by_source' => $bySource,
            'unchanged_sources' => $unchanged,
            'rewrites' => $rewrites,
            'expectations' => $expectations,
            'actors' => $actors,
            'preview' => $preview,
        ];
    }

    /**
     * punchedAt(YYYY-MM-DDTHH:MM[:SS[.小数部]][オフセット])の秒以下(小数部を含む)が全て0かを判定する。
     * 秒の無い値は00秒とみなす。形式を読めない場合は null(呼び出し側が止める)。
     */
    public static function isZeroSecond(string $punchedAt): ?bool
    {
        if (preg_match('/T\d{2}:\d{2}(?::(\d{2})(?:\.(\d+))?)?/', $punchedAt, $matches) !== 1) {
            return null;
        }

        $seconds = $matches[1] ?? '00';
        $fraction = $matches[2] ?? '';

        return $seconds === '00' && trim($fraction, '0') === '';
    }

    /** ReadModel の is_time_specified(SQLiteでは 0/1/null)を bool|null にそろえる。 */
    private static function flag(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    private static function label(?bool $value): string
    {
        return $value === null ? 'null' : ($value ? 'true' : 'false');
    }

    /**
     * ReadModel の is_time_specified がイベントの期待値と食い違う打刻の行ID(読み取りのみ)。
     *
     * @param  array<string, bool|null>  $expectations
     * @return list<string>
     */
    private function mismatchedRows(array $expectations): array
    {
        $actual = DB::table('attendance_punches')->pluck('is_time_specified', 'id')->all();

        $mismatched = [];
        foreach ($expectations as $rowId => $expected) {
            if (! array_key_exists($rowId, $actual) || self::flag($actual[$rowId]) !== $expected) {
                $mismatched[] = (string) $rowId;
            }
        }

        return $mismatched;
    }

    /**
     * 作り直しを行い、打刻以外で変わったテーブルの違いの診断を、作り直しの中(戻す・確定する前)で取る。
     * 作り直しの前に、打刻以外の全テーブルの行の指紋を取っておく(前の行の値は保持しない)。
     *
     * @return array{tables: list<array{table: string, before: int, after: int, changed: bool}>, changed_tables: int, diagnostics: list<string>}
     */
    private function rebuildWithDiagnostics(bool $dryRun, float $startedAt): array
    {
        $beforeRows = $this->snapshotNonPunchTables();
        $diagnostics = [];
        $rebuild = $this->rebuilder->rebuild($dryRun, $startedAt, function (array $changedTables) use ($beforeRows, &$diagnostics): void {
            $diagnostics = $this->diagnose($beforeRows, $changedTables);
        });

        return ['tables' => $rebuild['tables'], 'changed_tables' => $rebuild['changed_tables'], 'diagnostics' => $diagnostics];
    }

    /**
     * 打刻以外の全テーブルの行の指紋(作り直しの前)。
     *
     * @return array<string, array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}>
     */
    private function snapshotNonPunchTables(): array
    {
        $fingerprinter = new ReadModelFingerprinter;
        $snapshots = [];
        foreach ($this->rebuilder->existingTables() as $table) {
            if ($table === 'attendance_punches') {
                continue;
            }
            $snapshots[$table] = ReadModelRowDiff::snapshot($fingerprinter, $table);
            ReadModelRebuilder::heartbeat();
        }

        return $snapshots;
    }

    /**
     * 変わったテーブルごとに、作り直しの前後の行の違いを1行ずつにする(作り直しの中の再生結果と比べる)。
     *
     * @param  array<string, array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}>  $beforeRows
     * @param  list<string>  $changedTables
     * @return list<string>
     */
    private function diagnose(array $beforeRows, array $changedTables): array
    {
        // 作り直しの前後で別のインスタンス(内容のキャッシュを前後で共有しない。ReadModelRebuilderと同じ)。
        $fingerprinter = new ReadModelFingerprinter;
        $lines = [];
        foreach ($changedTables as $table) {
            if ($table === 'attendance_punches') {
                continue;
            }
            $before = $beforeRows[$table] ?? ['count' => 0, 'keyed' => false, 'rows' => []];
            $lines[] = ReadModelRowDiff::describe(ReadModelRowDiff::diff($table, $before, ReadModelRowDiff::snapshot($fingerprinter, $table)));
            ReadModelRebuilder::heartbeat();
        }

        return $lines;
    }

    /**
     * 打刻の行の内容(is_time_specified・actor_user_id・created_at・updated_at を除く)。作り直しの前後で比べる。
     *
     * @return list<string>
     */
    private function punchSnapshot(): array
    {
        $lines = DB::table('attendance_punches')->get()->map(function ($row): string {
            $values = collect((array) $row)->except(array_merge(['is_time_specified', 'actor_user_id'], self::TIMESTAMP_COLUMNS))->sortKeys()->all();

            return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        })->all();
        sort($lines, SORT_STRING);

        return $lines;
    }

    /**
     * 打刻の行ID => actor_user_id。
     *
     * @return array<string, string|null>
     */
    private function punchActors(): array
    {
        return DB::table('attendance_punches')->pluck('actor_user_id', 'id')
            ->map(fn ($value) => $value === null ? null : (string) $value)
            ->all();
    }

    /**
     * @param  list<string>  $before
     * @param  array<string, string|null>  $beforeActors
     * @param  array<string, bool|null>  $expectations  打刻の行ID => イベントから見た is_time_specified
     * @param  array<string, string>  $actors  訂正後の行ID => 想定する actor_user_id(訂正した利用者)
     * @param  list<array{table: string, before: int, after: int, changed: bool}>  $tables
     * @param  list<string>  $diagnostics  打刻以外のテーブルごとの違い(作り直しの中で取った診断)
     */
    private function verify(array $before, array $beforeActors, array $expectations, array $actors, array $tables, array $diagnostics): void
    {
        $changed = array_values(array_map(
            fn (array $row) => $row['table'],
            array_filter($tables, fn (array $row) => $row['changed']),
        ));
        if (array_diff($changed, ['attendance_punches']) !== []) {
            $suffix = $diagnostics === [] ? '' : ' 診断: '.implode(' / ', $diagnostics);
            throw new RuntimeException('作り直しで打刻以外のReadModelが変わりました('.implode(', ', $changed).')。ReadModelを戻せないため、作り直しを止めて原因を確認してください。'.$suffix);
        }

        if ($this->punchSnapshot() !== $before) {
            throw new RuntimeException('作り直しで打刻の行の内容(is_time_specified・actor_user_id・created_at・updated_at 以外)が変わりました。');
        }

        // actor_user_id は、訂正後の行で「空から訂正した利用者へ」変わることだけを許容する。
        $afterActors = $this->punchActors();
        foreach ($afterActors as $rowId => $actual) {
            if ($actual === ($beforeActors[$rowId] ?? null)) {
                continue;
            }
            if (($beforeActors[$rowId] ?? null) !== null || ($actors[$rowId] ?? null) !== $actual) {
                throw new RuntimeException("打刻 {$rowId} の actor_user_id が想定外に変わりました。");
            }
        }
        foreach ($actors as $rowId => $expected) {
            if (($afterActors[$rowId] ?? null) !== $expected) {
                throw new RuntimeException("打刻 {$rowId} の actor_user_id が訂正した利用者になりません。");
            }
        }

        foreach ($expectations as $rowId => $expected) {
            $row = DB::table('attendance_punches')->where('id', $rowId)->first(['is_time_specified']);
            if ($row === null) {
                throw new RuntimeException("打刻 {$rowId} が作り直し後のReadModelにありません。");
            }
            if (self::flag($row->is_time_specified) !== $expected) {
                throw new RuntimeException("打刻 {$rowId} の is_time_specified が意図した値になりません(期待 ".self::label($expected).')。');
            }
        }
    }
}
