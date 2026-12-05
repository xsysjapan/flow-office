<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 旧項目名で記録された stored_events を新しい項目名へ書き換える段の口(リリース移行の段(1))
 * (docs/changesets/20261123-boolean-column-naming/spec.md 論点5・7。変換表は`BooleanPropertyConverter::RULES`)。
 *
 * 試し実行・本実行・バックアップ・作り直し・検証の手順は、統括役(`ReleaseMigrator`・`events:migrate-release`)が1つのトランザクションで行う。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 *
 * 書き換えるのは event_properties だけ。id・集約ID・aggregate_version・created_at・meta_data は変えない。補正ログ(stored_event_corrections)には書かない。
 * ReadModelの列名の改名は先に migration で済んでいる前提なので、ReadModelRebuilder の比較(同名の列どうし)をそのまま使う。
 */
final class BooleanPropertyMigrator
{
    private const CHUNK = 500;

    public function __construct(
        private readonly BooleanPropertyConverter $converter,
        private readonly LegacyBooleanPropertyDetector $detector,
        private readonly ReadModelRebuilder $rebuilder,
    ) {}

    /**
     * 対象の行を数える(読み取りのみ)。旧キーと新キーが両方ある行があれば例外。
     *
     * @return array{unfillable: list<array{id: int, event_class: string, reason: string}>, target_count: int, filled_count: int, events: array<string, array{target: int, filled: int, example: array{id: int, changes: list<string>}|null, filled_example: array{id: int, changes: list<string>}|null}>}
     */
    private function scan(): array
    {
        $events = [];
        $target = 0;
        $filled = 0;
        $conflicts = [];
        $unfillable = [];
        DB::table('stored_events')
            ->whereIn('event_class', BooleanPropertyConverter::eventClasses())
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($chunk) use (&$events, &$target, &$filled, &$conflicts, &$unfillable): void {
                foreach ($chunk as $row) {
                    $class = (string) $row->event_class;
                    $conversion = $this->converter->convert($class, (string) $row->event_properties);
                    if ($conversion->conflict !== null) {
                        $conflicts[] = "id={$row->id} {$class}: {$conversion->conflict}";

                        continue;
                    }
                    if ($conversion->unfillable !== null) {
                        $unfillable[] = ['id' => (int) $row->id, 'event_class' => $class, 'reason' => $conversion->unfillable];

                        continue;
                    }
                    if ($conversion->newJson === null) {
                        continue;
                    }
                    $events[$class] ??= ['target' => 0, 'filled' => 0, 'example' => null, 'filled_example' => null];
                    $events[$class]['target']++;
                    $target++;
                    $events[$class]['example'] ??= ['id' => (int) $row->id, 'changes' => $conversion->changes];
                    if ($conversion->filled) {
                        $events[$class]['filled']++;
                        $filled++;
                        $events[$class]['filled_example'] ??= ['id' => (int) $row->id, 'changes' => $conversion->changes];
                    }
                }
                ReadModelRebuilder::heartbeat();
            });

        if ($conflicts !== []) {
            throw new RuntimeException('旧キーと新キーが両方ある行があります(原因を確かめてから実行してください): '.implode(' / ', array_slice($conflicts, 0, 10)).(count($conflicts) > 10 ? ' ほか'.(count($conflicts) - 10).'件' : ''));
        }
        ksort($events);

        return ['unfillable' => $unfillable, 'target_count' => $target, 'filled_count' => $filled, 'events' => $events];
    }

    /** @param  list<array{id: int, event_class: string, reason: string}>  $unfillable */
    private function unfillableMessage(array $unfillable): string
    {
        $items = array_map(fn (array $row) => "id={$row['id']} {$row['event_class']}: {$row['reason']}", array_slice($unfillable, 0, 10));

        return '補えない行が'.count($unfillable).'件あります(過去の事実が決められないため、人が確認してから実行してください): '
            .implode(' / ', $items).(count($unfillable) > 10 ? ' ほか'.(count($unfillable) - 10).'件' : '');
    }

    /** トランザクションの中で、対象の行の event_properties だけを書き換える。書き換えた行数を返す。 */
    private function rewrite(float $startedAt, int $limitSeconds): int
    {
        $updated = 0;
        DB::table('stored_events')
            ->whereIn('event_class', BooleanPropertyConverter::eventClasses())
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($chunk) use (&$updated, $startedAt, $limitSeconds): void {
                foreach ($chunk as $row) {
                    $conversion = $this->converter->convert((string) $row->event_class, (string) $row->event_properties);
                    if ($conversion->conflict !== null || $conversion->unfillable !== null) {
                        throw new RuntimeException("id={$row->id}: ".($conversion->conflict ?? $conversion->unfillable));
                    }
                    if ($conversion->newJson === null) {
                        continue;
                    }
                    DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => $conversion->newJson, ...StoredEventTimestampColumns::keepCurrent('stored_events')]);
                    $updated++;
                }
                ReadModelRebuilder::heartbeat();
                $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);
            });

        return $updated;
    }

    /**
     * リリース移行の段(1): 計画(読み取りのみ)。書き換える行と補う行の件数・例。
     *
     * @return array{unfillable: list<array{id: int, event_class: string, reason: string}>, target_count: int, filled_count: int, events: array<string, mixed>}
     */
    public function plan(): array
    {
        return $this->scan();
    }

    /**
     * 段の要約(試し実行の出力・実行の記録に使う)。
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function summarize(array $plan, bool $dryRun): array
    {
        return [
            'status' => $plan['target_count'] === 0 && $plan['unfillable'] === [] ? 'nothing' : 'done',
            'unfillable' => $plan['unfillable'],
            'dry_run' => $dryRun,
            'target_count' => $plan['target_count'],
            'filled_count' => $plan['filled_count'],
            'events' => $plan['events'],
        ];
    }

    /** 補えない行があれば止める(本実行の前に呼ぶ)。 */
    public function assertExecutable(array $plan): void
    {
        if ($plan['unfillable'] !== []) {
            throw new RuntimeException($this->unfillableMessage($plan['unfillable']));
        }
    }

    /**
     * リリース移行の段(1): トランザクションの中で、計画の行を書き換える(呼び出し側がトランザクションを開く)。
     * 書き換えた行数・残りの旧キーを確かめる。ReadModelの作り直しは統括役が1回だけ行う。
     *
     * @param  array<string, mixed>  $plan
     */
    public function rewriteAll(array $plan, float $startedAt): void
    {
        $limitSeconds = (int) config('read_model_rebuild.time_limit_minutes', 180) * 60;
        $updated = $this->rewrite($startedAt, $limitSeconds);
        if ($updated !== $plan['target_count']) {
            throw new RuntimeException("書き換えた行数({$updated})が対象の件数({$plan['target_count']})と一致しません。");
        }
        $remaining = $this->detector->count();
        if ($remaining !== 0) {
            throw new RuntimeException("書き換え後も旧キーを持つ行が{$remaining}件残っています。");
        }
    }
}
