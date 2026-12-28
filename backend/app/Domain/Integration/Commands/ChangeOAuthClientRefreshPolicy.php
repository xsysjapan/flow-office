<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * OAuth2クライアントの更新用の鍵(リフレッシュトークン)の扱いを変える(ログイン済みの全ユーザー。自分が関わるクライアントに限る=入口の検査)。
 * 同じ値なら何もしない(冪等)。
 */
class ChangeOAuthClientRefreshPolicy implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $refreshTokenPolicy,
        public readonly string $changedByUserId,
        public readonly OAuthClientContext $context,
    ) {}
}
