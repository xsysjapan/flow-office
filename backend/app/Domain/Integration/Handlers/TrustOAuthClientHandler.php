<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\TrustOAuthClient;
use App\Domain\Integration\Services\OAuthClientStateWriter;
use App\Models\User;

/**
 * OAuth2クライアントを信頼する。権限は要らない(ログイン済みの全ユーザー。自分が関わるクライアントに限る検査は入口で行う)。
 * 信頼済みなら何もしない(冪等)。未記録なら先に記録する(記録と信頼を1回の保存にする)。同時の要求の版の衝突は再取得する。
 * 信頼しても本人の権限範囲の検証(`McpLinkScopePolicy`)は緩めない。
 *
 * @implements CommandHandler<TrustOAuthClient>
 */
class TrustOAuthClientHandler implements CommandHandler
{
    public function __construct(private readonly OAuthClientStateWriter $writer) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof TrustOAuthClient);

        $actor = User::query()->findOrFail($command->changedByUserId);

        $this->writer->apply(
            $command->clientId,
            $command->context,
            fn (OAuthClientAggregate $aggregate) => $aggregate->trust($actor->id, (string) $actor->name),
        );

        return $command->clientId;
    }
}
