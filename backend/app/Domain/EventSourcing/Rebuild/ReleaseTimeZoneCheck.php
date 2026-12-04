<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;

/**
 * リリース移行の事前検査: タイムゾーンの設定の出力と警告(docs/changesets/20261204-release-migration-rehearsal-fixes 論点4)。
 *
 * 作り直しは stored_events.created_at を Carbon(アプリのタイムゾーン)で読み、`timestamp` 列へ文字列で書く。`timestamp` は
 * MySQL のセッションのタイムゾーンで解釈・保存されるため、運用時と作り直し時のセッションが違うと一律にずれる。
 * ここでは値を出力し、セッションとグローバルのタイムゾーンが異なれば警告する(止めない)。
 */
final class ReleaseTimeZoneCheck
{
    /**
     * 実際の値を読んで判定する(MySQL のときだけ問い合わせる)。
     *
     * @return array{lines: list<string>, warnings: list<string>}
     */
    public static function check(): array
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $mysql = null;
        if ($driver === 'mysql') {
            $row = (array) DB::selectOne('SELECT @@global.time_zone AS global_time_zone, @@session.time_zone AS session_time_zone, NOW() AS now_local, UTC_TIMESTAMP() AS now_utc');
            $mysql = [
                'global' => (string) $row['global_time_zone'],
                'session' => (string) $row['session_time_zone'],
                'now' => (string) $row['now_local'],
                'utc' => (string) $row['now_utc'],
            ];
        }

        return self::evaluate(
            $driver,
            (string) config('app.timezone'),
            config('database.connections.'.$connection->getName().'.timezone'),
            $mysql,
        );
    }

    /**
     * 出力する行と警告を決める(DBに問い合わせない。テストで直接呼べる)。
     *
     * @param  array{global: string, session: string, now: string, utc: string}|null  $mysql  MySQL のときの値(それ以外は null)
     * @return array{lines: list<string>, warnings: list<string>}
     */
    public static function evaluate(string $driver, string $appTimezone, ?string $connectionTimezone, ?array $mysql): array
    {
        $lines = [
            "アプリのタイムゾーン(config app.timezone): {$appTimezone}",
            '接続の timezone 設定(config database): '.($connectionTimezone ?? '(指定なし。DBサーバーの既定)'),
            "DB: {$driver}",
        ];
        $warnings = [];

        if ($mysql === null) {
            $lines[] = '該当なし(MySQL 以外のためセッションのタイムゾーンは確認しない)';

            return ['lines' => $lines, 'warnings' => $warnings];
        }

        $lines[] = "MySQL のグローバル(@@global.time_zone): {$mysql['global']}";
        $lines[] = "MySQL のセッション(@@session.time_zone): {$mysql['session']}";
        $lines[] = "NOW(): {$mysql['now']} / UTC_TIMESTAMP(): {$mysql['utc']}";
        if ($mysql['session'] !== $mysql['global']) {
            $warnings[] = "MySQL のセッションのタイムゾーン({$mysql['session']})とグローバル({$mysql['global']})が異なります。"
                .'本番の運用と同じセッションのタイムゾーンで実行しないと、timestamp 列が一律にずれます(docs/27 3.15)。';
        }

        return ['lines' => $lines, 'warnings' => $warnings];
    }
}
