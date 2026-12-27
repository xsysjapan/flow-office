<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * UC-I005: 管理者がMCPクライアントを組織として認定する。権限(`mcp_client.trust`)は本人の全社の権限で判定する。
 * 認定済みなら何もしない(冪等)。認定しても本人の権限範囲の検証(`McpLinkScopePolicy`)は緩めない。
 *
 * @implements CommandHandler<TrustMcpClient>
 */
class TrustMcpClientHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof TrustMcpClient);

        // Reactorからの認定は、連鎖の起点の操作者(承認者)を操作主体にする。
        $actorId = $command->viaReactor ? ($command->initiatedByUserId ?? $command->trustedByUserId) : $command->trustedByUserId;
        $actor = User::query()->findOrFail($actorId);
        if (! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('MCPクライアントを認定するには、管理権限が必要です。');
        }

        McpClientTrustAggregate::retrieve($command->clientId)
            ->trust($command->clientName, $command->redirectHost, $actor->id, (string) $actor->name, $command->redirectUris)
            ->persist();

        return $command->clientId;
    }
}
