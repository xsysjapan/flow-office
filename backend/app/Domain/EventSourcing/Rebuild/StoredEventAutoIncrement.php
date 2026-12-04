<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;

/**
 * 番号を振り直した後の `stored_events` の AUTO_INCREMENT を、MAX(id)+1 に合わせる
 * (docs/changesets/20261204-release-migration-rehearsal-fixes の追加指摘・MySQL 5.7)。
 *
 * MySQL 5.7 の InnoDB は、UPDATE で id を最大より大きくしても採番値を進めない。振り直しの後、利用者の操作が書く
 * イベントが `Duplicate entry for key PRIMARY` で失敗するため、トランザクションの外(コミットの後)で合わせる。
 * ALTER は暗黙にコミットするため、必ずトランザクションの外で呼ぶ。SQLite では何もしない。
 */
final class StoredEventAutoIncrement
{
    public function __construct(private readonly string $driver) {}

    public static function forCurrentConnection(): self
    {
        return new self(DB::connection()->getDriverName());
    }

    /** MySQL のとき、AUTO_INCREMENT を MAX(id)+1 にする文。それ以外は null(何もしない)。 */
    public function statementFor(int $maxId): ?string
    {
        if ($this->driver !== 'mysql') {
            return null;
        }

        return 'ALTER TABLE `stored_events` AUTO_INCREMENT = '.($maxId + 1);
    }

    /** 実行した文(MySQL のときだけ。それ以外は null)。 */
    public function sync(): ?string
    {
        if ($this->driver !== 'mysql') {
            return null;
        }
        $statement = $this->statementFor((int) DB::table('stored_events')->max('id'));
        DB::statement($statement);

        return $statement;
    }
}
