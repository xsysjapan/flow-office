<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * OAuth2クライアントを信頼する(ログイン済みの全ユーザー。自分が関わるクライアントに限る=入口の検査)。信頼済みなら何もしない(冪等)。
 * 未記録なら、`context`(署名クレーム・連携・mcpの一覧から入口が作る)で先に記録する。
 */
class TrustOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly OAuthClientContext $context,
    ) {}
}
