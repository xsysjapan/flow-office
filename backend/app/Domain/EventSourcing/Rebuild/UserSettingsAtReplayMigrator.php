<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 利用者の作成系イベントにタイムゾーン・テナントIDを書き足す段の口(リリース移行の段(2)。
 * docs/changesets/20261124-user-projection-settings-at-replay/spec.md 論点2。`data-correction`の安全手順)。
 *
 * 試し実行・本実行・バックアップ・作り直し・検証の手順は、統括役(`ReleaseMigrator`・`events:migrate-release`)が1つのトランザクションで行う。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 書き換えるのは event_properties だけ。イベントは消さない。
 */
final class UserSettingsAtReplayMigrator
{
    public const CORRECTION_KEY = 'user_settings_at_replay';

    private ?string $backupTable = null;

    public function __construct(
        private readonly UserSettingsAtReplayPlanner $planner,
    ) {}

    /** リリース移行の統括役が、補正ログに書くバックアップ表の名前を渡す(試し実行では '(試し実行)')。 */
    public function useBackupTable(string $name): void
    {
        $this->backupTable = $name;
    }

    /**
     * 補正の計画を作る(読み取りのみ)。
     *
     * @return array<string, mixed>
     */
    public function plan(): array
    {
        $plan = $this->planner->plan();
        ReadModelRebuilder::heartbeat();

        return $plan;
    }

    /**
     * 補えないイベントがあれば止める。
     *
     * @param  array<string, mixed>  $plan
     */
    public function assertExecutable(array $plan): void
    {
        if ($plan['unresolved'] !== []) {
            $items = array_map(fn (array $row) => "stored_events.id={$row['event_id']} {$row['event_class']}: {$row['reason']}", array_slice($plan['unresolved'], 0, 10));

            throw new RuntimeException('補えない値が'.count($plan['unresolved']).'件あります(過去の事実が決められないため、人が確認してください): '
                .implode(' / ', $items).(count($plan['unresolved']) > 10 ? ' ほか'.(count($plan['unresolved']) - 10).'件' : ''));
        }
    }

    /**
     * 計画のイベントをすべて書き換える(補正ログも書く。トランザクションの中で呼ぶ)。
     *
     * @param  array<string, mixed>  $plan
     */
    public function rewriteAll(array $plan): void
    {
        foreach ($plan['events'] as $event) {
            $this->rewrite($event);
        }
        ReadModelRebuilder::heartbeat();
    }

    /**
     * リリース移行の統括役から呼ぶ: 作り直した後も、利用者・外部の認証の表が書き換え前のライブと変わっていないことを確かめる
     * (他の段の表の変化は統括役が一括で確かめるため、ここでは利用者の表だけを見る)。
     *
     * @param  array{tables: list<array{table: string, changed: bool}>}  $readModels
     */
    public function assertAccountsUnchanged(array $readModels): void
    {
        $changed = array_values(array_column(array_filter($readModels['tables'], fn (array $row) => $row['changed']), 'table'));
        foreach (['users', 'external_identities'] as $table) {
            if (in_array($table, $changed, true)) {
                throw new RuntimeException("検証に失敗しました: 作り直した後の {$table} が、書き換え前のライブと一致しません。");
            }
        }
    }

    /** @param  array<string, mixed>  $event */
    private function rewrite(array $event): void
    {
        $current = DB::table('stored_events')->where('id', $event['id'])->lockForUpdate()->first();
        if ($current === null || (string) $current->event_properties !== $event['raw']) {
            throw new RuntimeException("stored_events.id={$event['id']} が試し実行の後に変更されました。");
        }

        $afterJson = json_encode($event['after'], JSON_THROW_ON_ERROR);
        DB::table('stored_events')->where('id', $event['id'])->update(['event_properties' => $afterJson, ...StoredEventTimestampColumns::keepCurrent('stored_events')]);
        DB::table(StoredEventCorrector::LOG_TABLE)->insert([
            'correction_key' => self::CORRECTION_KEY,
            'stored_event_id' => $event['id'],
            'operation' => StoredEventRewrite::REWRITE,
            'aggregate_uuid' => $current->aggregate_uuid,
            'aggregate_version' => $current->aggregate_version,
            'event_class' => $current->event_class,
            'before_event_properties' => $current->event_properties,
            'after_event_properties' => $afterJson,
            'backup_table' => $this->backupTable,
            'applied_at' => now(),
        ]);
    }
}
