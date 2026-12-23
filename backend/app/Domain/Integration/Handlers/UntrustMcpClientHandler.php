<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Domain\Integration\Commands\UntrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * UC-I005: 管理者がMCPクライアントの認定を解除する。未認定なら何もしない(冪等。422にしない)。
 * 解除しても既存の連携は止まらない(新しい許可の判定にだけ効く。停止は「API・MCP連携」で行う)。
 * `viaReactor=true`(クライアントの削除の連鎖)は、操作者の`mcp_client.trust`を要求しない(決定R3)。
 *
 * @implements CommandHandler<UntrustMcpClient>
 */
class UntrustMcpClientHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof UntrustMcpClient);

        $actor = User::query()->findOrFail($command->untrustedByUserId);
        if (! $command->viaReactor && ! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('MCPクライアントの認定を解除するには、管理権限が必要です。');
        }

        McpClientTrustAggregate::retrieve($command->clientId)
            ->untrust($actor->id, (string) $actor->name)
            ->persist();

        return $command->clientId;
    }
}
