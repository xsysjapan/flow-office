<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\DeleteOAuthClient;
use App\Domain\Integration\Services\McpAdminClient;
use App\Domain\Integration\Services\OAuthClientManagePolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 管理者がOAuth2クライアントを削除する。mcpのDELETE(冪等。mcpに無くても204)を先に行い、成功後に`oauth_client.deleted`を記録する。
 * mcpに無くてもbackendに連携が残っていれば、記録したイベントのReactorが掃除する(孤児の掃除。決定R10)。
 * 2回目以降は、mcpの呼び出しだけを行い、イベントは重ねない(冪等)。
 *
 * @implements CommandHandler<DeleteOAuthClient>
 */
class DeleteOAuthClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly McpAdminClient $mcp,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof DeleteOAuthClient);

        $actor = User::query()->findOrFail($command->deletedByUserId);
        if (! $this->access->hasGlobalPermission($actor, OAuthClientManagePolicy::PERMISSION)) {
            throw new AuthorizationException('OAuth2クライアントを削除するには、管理権限(oauth_client.manage)が必要です。');
        }

        $aggregate = OAuthClientAggregate::retrieve($command->clientId);

        $this->mcp->delete($command->clientId);

        $aggregate->delete($actor->id)->persist();

        return $command->clientId;
    }
}
