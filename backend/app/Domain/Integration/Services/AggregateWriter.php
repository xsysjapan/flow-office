<?php

namespace App\Domain\Integration\Services;

use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;

/**
 * 同じ集約への同時の要求(docs/changesets/20261227-oauth-client-trust 仕様確定事項A.3・レビュー指摘M1)で、版の衝突を捕捉して再取得する書き込み。
 *
 * 集約を取得して`$mutate`で状態を変え、保存する。他の要求が先に同じ集約へ書いていて保存が衝突したとき
 * (`stored_events`の`aggregate_uuid, aggregate_version`の一意制約違反・版の不一致。`CouldNotPersistAggregate`)は、集約を取り直して
 * `$mutate`をもう一度行う。`$mutate`は最新の状態に対して「記録済み・同じ状態なら何もしない」と判断するため、二重に記録されず、
 * 呼び出し元(許可の連鎖全体)が500で巻き戻らない。再試行しても衝突が続くときだけ例外を投げる。
 *
 * テストでは、`retrieve`を差し替えて版の衝突を決定的に起こす。
 */
class AggregateWriter
{
    private const MAX_ATTEMPTS = 3;

    /**
     * @template T of AggregateRoot
     *
     * @param  class-string<T>  $aggregateClass
     * @param  callable(T): mixed  $mutate
     * @return T
     */
    public function apply(string $aggregateClass, string $uuid, callable $mutate): AggregateRoot
    {
        $attempt = 0;

        while (true) {
            $aggregate = $this->retrieve($aggregateClass, $uuid);

            try {
                $mutate($aggregate);
                $aggregate->persist();

                return $aggregate;
            } catch (CouldNotPersistAggregate $exception) {
                if (++$attempt >= self::MAX_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @template T of AggregateRoot
     *
     * @param  class-string<T>  $aggregateClass
     * @return T
     */
    protected function retrieve(string $aggregateClass, string $uuid): AggregateRoot
    {
        return $aggregateClass::retrieve($uuid);
    }
}
