<?php

namespace App\Domain\Attendance\Migration;

use App\Domain\EventSourcing\Correction\StoredEventCorrectionPlan;
use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelRowDiff;
use App\Domain\EventSourcing\Rebuild\StoredEventTimestampColumns;
use Illuminate\Support\Carbon;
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
 * - 重複して記録された打刻のイベント(変更セット 20261226-punch-duplicate-recorded-event): 訂正のあとに、訂正が作る
 *   打刻(correctedPunchId)の記録が version 1 で1件だけ付いたもの。利用者・打刻種別・打刻日時が訂正後の値と同じ場合だけ
 *   取り除く(削除)。条件の一部だけ合うものは取り除かず、止める(problems)。訂正より前にある記録は通常の記録。
 *
 * 訂正後の行の actor_user_id は、旧Projectorでは入っていなかったため、作り直しで訂正した利用者
 * (イベントの correctedByUserId)が入る。これは想定された変化として検証で許容する(それ以外の列は変えない)。
 * 作り直しの前後で比べる行の内容からは、created_at・updated_at を除く(Projector は updateOrCreate のため、
 * 作り直すと現在時刻になる。時刻が変わるのは想定された変化)。取り除いた重複の記録が作っていた行は、
 * 訂正のイベントから作り直されるため、行の内容の比較から除く(actor と is_time_specified の検査は行う)。
 *
 * 手順: 計画(読み取りのみ)→ 試し実行(何も残さない。補正後のイベント構成を仮定し、トランザクションの中で
 * 書き換え・削除を当てて作り直し、打刻以外の差分と打刻の actor_user_id を見てロールバックする)→
 * 本実行(書き換えがあるときだけバックアップ表を作ってから、stored_events を書き換え・削除。補正ログに修正前の内容を残す)→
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

    public const ACTOR_WARNING = '本実行すると、操作した利用者が想定と違う打刻があるため止まります。';

    /** 作り直しで現在時刻になる列(作り直しの前後の比較から除く)。 */
    private const TIMESTAMP_COLUMNS = ['created_at', 'updated_at'];

    public function __construct(
        private readonly ReadModelRebuilder $rebuilder,
        private readonly StoredEventCorrector $corrector,
    ) {}

    /**
     * @return array<string, mixed> 要約。status は blocked(問題あり。何も書いていない)・nothing(対象なし)・
     *                              mismatch(書き換えは無いが ReadModel がイベントと食い違う。試し実行では何も書いていない)・done。
     *                              warnings・diagnostics・actor_mismatches は試し実行で、作り直しの結果に問題が出る場合に載る(本実行は例外メッセージに載せる)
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
            'duplicates' => $plan['duplicates'],
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
            'mismatch_count' => count($mismatched),
            'warnings' => [],
            'diagnostics' => [],
            'actor_mismatches' => [],
        ];
        if ($status === 'blocked' || $status === 'nothing') {
            return $summary;
        }

        if ($dryRun) {
            // 補正後のイベント構成を仮定して作り直し、差分だけを確かめる(何も残さない)。
            $rebuild = $this->dryRunRebuild($plan['rewrites'], $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];
            $summary['diagnostics'] = $rebuild['diagnostics'];
            $summary['actor_mismatches'] = $this->actorMismatches($plan['actors'], $rebuild['actors']);
            if ($rebuild['diagnostics'] !== []) {
                $summary['warnings'][] = self::NON_PUNCH_WARNING;
            }

            return $summary;
        }

        $before = $this->punchSnapshot($plan['removed_punch_ids']);
        $beforeActors = $this->punchActors();

        if ($plan['rewrites'] !== []) {
            $backupTable = self::BACKUP_PREFIX.now()->format('YmdHis');
            $summary['backup_table'] = $backupTable;
            $this->corrector->apply(
                new StoredEventCorrectionPlan(self::CORRECTION_KEY, '過去の打刻イベントに isTimeSpecified を書き込む(時刻指定の区別)。重複して記録された打刻のイベントを取り除く', $plan['rewrites']),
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

            $this->verify($before, $beforeActors, $plan['expectations'], $plan['actors'], $rebuild['tables'], $rebuild['diagnostics'], $plan['removed_punch_ids']);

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
     * rewrites には、重複して記録された打刻のイベントの削除(StoredEventRewrite::DELETE)も含む。
     *
     * @return array{problems: list<string>, counts: array<string, int>, by_source: array<string, array<string, int>>, unchanged_sources: array<string, int>, rewrites: list<StoredEventRewrite>, expectations: array<string, bool|null>, actors: array<string, string>, preview: list<array<string, mixed>>, duplicates: list<array{stored_event_id: int, punch_id: string, corrected_event_id: int, source: mixed}>, removed_punch_ids: list<string>}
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
        // 訂正後の行ID => それを作った訂正イベント(id 順。この時点より前に読んだものだけ入る)
        $corrections = [];
        $duplicates = [];

        DB::table('stored_events')
            ->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])
            ->orderBy('id')
            ->select(['id', 'event_class', 'aggregate_uuid', 'aggregate_version', 'event_properties'])
            ->chunkById(500, function ($events) use (&$problems, &$counts, &$bySource, &$unchanged, &$rewrites, &$expectations, &$actors, &$preview, &$corrections, &$duplicates): void {
                foreach ($events as $event) {
                    $properties = json_decode((string) $event->event_properties, true);
                    if (! is_array($properties)) {
                        $problems[] = "stored_events.id={$event->id} の payload を読めません。";

                        continue;
                    }
                    $isCorrection = $event->event_class === 'attendance_punch.corrected';

                    if ($isCorrection) {
                        $correctedRowId = (string) ($properties['correctedPunchId'] ?? '');
                        $corrections[$correctedRowId][] = [
                            'stored_event_id' => (int) $event->id,
                            'user_id' => (string) ($properties['userId'] ?? ''),
                            'punch_type' => (string) ($properties['punchType'] ?? ''),
                            'punched_at' => (string) ($properties['punchedAt'] ?? ''),
                        ];
                    } elseif (isset($corrections[(string) $event->aggregate_uuid])) {
                        // 訂正が作る打刻(訂正の後の記録)。重複して記録されたものなら取り除き、条件を満たさなければ止める。
                        $punchId = (string) $event->aggregate_uuid;
                        $problem = $this->duplicateProblem(
                            (int) $event->id,
                            $punchId,
                            (int) $event->aggregate_version,
                            $properties,
                            $corrections[$punchId],
                            DB::table('stored_events')->where('aggregate_uuid', $punchId)->count(),
                        );
                        if ($problem !== null) {
                            $problems[] = $problem;

                            continue;
                        }
                        $duplicates[] = [
                            'stored_event_id' => (int) $event->id,
                            'punch_id' => $punchId,
                            'corrected_event_id' => $corrections[$punchId][0]['stored_event_id'],
                            'source' => $properties['source'] ?? null,
                        ];
                        $rewrites[] = StoredEventRewrite::delete((int) $event->id);

                        continue;
                    }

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
            'duplicates' => $duplicates,
            'removed_punch_ids' => array_values(array_unique(array_column($duplicates, 'punch_id'))),
        ];
    }

    /**
     * 訂正が作る打刻に後から付いた記録が、重複して記録された打刻として取り除いてよいかの判定(変更セット 20261226 決定2)。
     * 次を全て満たすときだけ null(取り除く)。1つでも外れれば理由を付けた問題文を返す(止める)。
     * 版が1・同じ行を作る訂正が1件・利用者/打刻種別/打刻日時が訂正後の値と同じ・その行のイベントがこの1件だけ。
     *
     * @param  array<string, mixed>  $properties  記録イベントの payload
     * @param  list<array{stored_event_id: int, user_id: string, punch_type: string, punched_at: string}>  $corrections  同じ行を作った訂正(この記録より前)
     */
    private function duplicateProblem(int $recordedId, string $punchId, int $version, array $properties, array $corrections, int $eventsOfPunch): ?string
    {
        $reasons = [];
        if ($version !== 1) {
            $reasons[] = "版が1ではありません(版 {$version})";
        }
        if (count($corrections) !== 1) {
            $reasons[] = '同じ打刻を作る訂正が'.count($corrections).'件あります';
        } else {
            $correction = $corrections[0];
            if ((string) ($properties['userId'] ?? '') !== $correction['user_id']) {
                $reasons[] = '利用者が訂正後の値と違います';
            }
            if ((string) ($properties['punchType'] ?? '') !== $correction['punch_type']) {
                $reasons[] = '打刻種別が訂正後の値と違います';
            }
            if (! self::sameInstant((string) ($properties['punchedAt'] ?? ''), $correction['punched_at'])) {
                $reasons[] = '打刻日時が訂正後の値と違います';
            }
        }
        if ($eventsOfPunch !== 1) {
            $reasons[] = '同じ打刻のイベントが他にも'.max(0, $eventsOfPunch - 1).'件あります';
        }
        if ($reasons === []) {
            return null;
        }

        $correctedIds = implode(', ', array_map(fn (array $correction) => (string) $correction['stored_event_id'], $corrections));

        return "stored_events.id={$recordedId} の記録(打刻 {$punchId})は、訂正(stored_events.id={$correctedIds})が作る打刻と重複して記録されたものに見えますが、取り除く条件を満たさないため止めました: ".implode('、', $reasons).'。';
    }

    /** 同じ時刻(瞬間)を指すか。読めない文字列は違うものとみなす。 */
    private static function sameInstant(string $a, string $b): bool
    {
        try {
            return Carbon::parse($a)->equalTo(Carbon::parse($b));
        } catch (Throwable) {
            return false;
        }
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
     * 試し実行の作り直し。補正後のイベント構成(書き換えと削除)をトランザクションの中で仮に当て、作り直して
     * 打刻以外の差分と打刻の actor_user_id を取ってから、ロールバックする(何も残さない。バックアップ表は作らない)。
     *
     * @param  list<StoredEventRewrite>  $rewrites
     * @return array{tables: list<array{table: string, before: int, after: int, changed: bool}>, changed_tables: int, diagnostics: list<string>, actors: array<string, string|null>}
     */
    private function dryRunRebuild(array $rewrites, float $startedAt): array
    {
        // 外部キーの切り替えはトランザクションの外で行う(本実行と同じ。作り直しの中でも切り替える)。
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $this->applyRewritesInTransaction($rewrites);
            $rebuild = $this->rebuildWithDiagnostics(true, $startedAt);

            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }

            return $rebuild;
        } catch (Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * 補正の書き換え・削除を、トランザクションの中で直接当てる(試し実行専用。補正ログ・バックアップ表は作らない。
     * 本実行は StoredEventCorrector::apply を使う)。
     *
     * @param  list<StoredEventRewrite>  $rewrites
     */
    private function applyRewritesInTransaction(array $rewrites): void
    {
        foreach ($rewrites as $index => $rewrite) {
            if ($rewrite->operation === StoredEventRewrite::DELETE) {
                DB::table('stored_events')->where('id', $rewrite->storedEventId)->delete();
            } else {
                DB::table('stored_events')->where('id', $rewrite->storedEventId)->update([
                    'event_properties' => json_encode($rewrite->eventProperties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ...StoredEventTimestampColumns::keepCurrent('stored_events'),
                ]);
            }
            if ($index % 500 === 499) {
                ReadModelRebuilder::heartbeat();
            }
        }
    }

    /**
     * 想定した actor_user_id(訂正した利用者)と、作り直しの結果が食い違う打刻(試し実行の警告用)。
     *
     * @param  array<string, string>  $expected  訂正後の行ID => 想定する actor_user_id
     * @param  array<string, string|null>  $actual  作り直しの結果(行ID => actor_user_id)
     * @return list<array{punch_id: string, expected: string, actual: ?string, row_exists: bool}>
     */
    private function actorMismatches(array $expected, array $actual): array
    {
        $mismatches = [];
        foreach ($expected as $punchId => $value) {
            $exists = array_key_exists($punchId, $actual);
            $got = $exists ? $actual[$punchId] : null;
            if (! $exists || $got !== $value) {
                $mismatches[] = ['punch_id' => (string) $punchId, 'expected' => $value, 'actual' => $got, 'row_exists' => $exists];
            }
        }

        return $mismatches;
    }

    /**
     * 作り直しを行い、打刻以外で変わったテーブルの違いの診断を、作り直しの中(戻す・確定する前)で取る。
     * 作り直しの前に、打刻以外の全テーブルの行の指紋を取っておく(前の行の値は保持しない)。
     * 試し実行(dryRun)では、作り直しの結果の打刻の actor_user_id も取る(戻す前に読む)。
     *
     * @return array{tables: list<array{table: string, before: int, after: int, changed: bool}>, changed_tables: int, diagnostics: list<string>, actors: array<string, string|null>}
     */
    private function rebuildWithDiagnostics(bool $dryRun, float $startedAt): array
    {
        $beforeRows = $this->snapshotNonPunchTables();
        $diagnostics = [];
        $actors = [];
        $rebuild = $this->rebuilder->rebuild($dryRun, $startedAt, function (array $changedTables) use ($beforeRows, $dryRun, &$diagnostics, &$actors): void {
            $diagnostics = $this->diagnose($beforeRows, $changedTables);
            if ($dryRun) {
                $actors = $this->punchActors();
            }
        });

        return ['tables' => $rebuild['tables'], 'changed_tables' => $rebuild['changed_tables'], 'diagnostics' => $diagnostics, 'actors' => $actors];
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
     * @param  list<string>  $exceptIds  比較から除く行ID(取り除いた重複の記録が作っていた行。訂正のイベントから作り直される)
     * @return list<string>
     */
    private function punchSnapshot(array $exceptIds = []): array
    {
        $lines = DB::table('attendance_punches')->get()
            ->reject(fn ($row) => in_array((string) $row->id, $exceptIds, true))
            ->map(function ($row): string {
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
     * @param  list<string>  $removedPunchIds  取り除いた重複の記録が作っていた行ID(行の内容の比較から除く)
     */
    private function verify(array $before, array $beforeActors, array $expectations, array $actors, array $tables, array $diagnostics, array $removedPunchIds): void
    {
        $changed = array_values(array_map(
            fn (array $row) => $row['table'],
            array_filter($tables, fn (array $row) => $row['changed']),
        ));
        if (array_diff($changed, ['attendance_punches']) !== []) {
            $suffix = $diagnostics === [] ? '' : ' 診断: '.implode(' / ', $diagnostics);
            throw new RuntimeException('作り直しで打刻以外のReadModelが変わりました('.implode(', ', $changed).')。ReadModelを戻せないため、作り直しを止めて原因を確認してください。'.$suffix);
        }

        if ($this->punchSnapshot($removedPunchIds) !== $before) {
            throw new RuntimeException('作り直しで打刻の行の内容(is_time_specified・actor_user_id・created_at・updated_at 以外)が変わりました。');
        }

        $afterActors = $this->punchActors();
        // 訂正後の行は、想定した利用者(訂正した利用者)になっていなければならない(行が無い・利用者が違う、の2つに分ける)。
        foreach ($actors as $rowId => $expected) {
            if (! array_key_exists($rowId, $afterActors)) {
                throw new RuntimeException("打刻 {$rowId} が作り直し後に見つかりません");
            }
            if ($afterActors[$rowId] !== $expected) {
                $actual = $afterActors[$rowId] ?? '空';
                throw new RuntimeException("打刻 {$rowId} の actor_user_id が想定と違います(期待: {$expected}、実際: {$actual})");
            }
        }
        // actor_user_id は、訂正後の行で「空から訂正した利用者へ」変わることだけを許容する。
        foreach ($afterActors as $rowId => $actual) {
            if ($actual === ($beforeActors[$rowId] ?? null)) {
                continue;
            }
            if (($beforeActors[$rowId] ?? null) !== null || ($actors[$rowId] ?? null) !== $actual) {
                throw new RuntimeException("打刻 {$rowId} の actor_user_id が想定外に変わりました。");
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
