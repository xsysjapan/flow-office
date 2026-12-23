<?php

namespace App\Domain\AuthenticationKey\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 認証キーを一覧から削除する(論理削除)。削除済みの認証キーは有効化できず、再び使うときは新しく登録する。
 */
class DeleteAuthenticationKey implements Command
{
    public function __construct(
        public readonly string $authenticationKeyId,
        public readonly string $deletedByUserId,
    ) {}
}
