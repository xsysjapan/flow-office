<?php

namespace App\Domain\AuthenticationKey\Handlers;

use App\Domain\AuthenticationKey\Aggregates\AuthenticationKeyAggregate;
use App\Domain\AuthenticationKey\Commands\DeleteAuthenticationKey;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Models\AuthenticationKey;

/**
 * 認証キーを論理削除する(一覧・身元解決から除外。行・イベントは残す)。
 * 削除済みの再削除は集約が拒否する。
 *
 * @implements CommandHandler<DeleteAuthenticationKey>
 */
class DeleteAuthenticationKeyHandler implements CommandHandler
{
    public function handle(Command $command): AuthenticationKey
    {
        assert($command instanceof DeleteAuthenticationKey);

        $key = AuthenticationKey::query()->findOrFail($command->authenticationKeyId);

        AuthenticationKeyAggregate::retrieve($key->id)
            ->delete($command->deletedByUserId, now()->format('Y-m-d H:i:s'))
            ->persist();

        return $key->refresh();
    }
}
