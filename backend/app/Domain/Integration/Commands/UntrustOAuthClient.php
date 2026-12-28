<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * OAuth2クライアントの信頼を解除する(ログイン済みの全ユーザー。自分が関わるクライアントに限る=入口の検査)。未信頼なら何もしない(冪等)。
 * 解除しても既存の連携は止まらない(新しい許可・許可する操作の拡大で更新系を許可しなくなる)。
 */
class UntrustOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly OAuthClientContext $context,
    ) {}
}
