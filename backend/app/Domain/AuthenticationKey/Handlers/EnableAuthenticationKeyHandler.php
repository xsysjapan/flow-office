<?php

namespace App\Domain\AuthenticationKey\Handlers;

use App\Domain\AuthenticationKey\Aggregates\AuthenticationKeyAggregate;
use App\Domain\AuthenticationKey\Commands\EnableAuthenticationKey;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyStatus;

/**
 * 無効化した認証キーを有効に戻す。同じ(key_type, key_hash)で有効かつ削除されていない行が
 * 他にあれば拒否する(同じ値の有効な行を2つ作らないため)。既に有効な行は何もしない(冪等)。
 * 削除済みの行の判定は集約(AuthenticationKeyAggregate)が行う。
 *
 * @implements CommandHandler<EnableAuthenticationKey>
 */
class EnableAuthenticationKeyHandler implements CommandHandler
{
    public function handle(Command $command): AuthenticationKey
    {
        assert($command instanceof EnableAuthenticationKey);

        $key = AuthenticationKey::query()->findOrFail($command->authenticationKeyId);

        $isDisabledAndNotDeleted = $key->deleted_at === null
            && AuthenticationKeyStatus::normalize($key->status) === AuthenticationKeyStatus::DISABLED;

        if ($isDisabledAndNotDeleted) {
            $duplicated = AuthenticationKey::query()
                ->where('key_type', $key->key_type)
                ->where('key_hash', $key->key_hash)
                ->where('status', AuthenticationKeyStatus::ACTIVE)
                ->whereNull('deleted_at')
                ->whereKeyNot($key->id)
                ->exists();

            if ($duplicated) {
                throw new DomainRuleException('同じ認証キーが既に有効です。');
            }
        }

        AuthenticationKeyAggregate::retrieve($key->id)
            ->enable($command->enabledByUserId, now()->format('Y-m-d H:i:s'))
            ->persist();

        return $key->refresh();
    }
}
