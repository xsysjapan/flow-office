<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Domain\Integration\Commands\UpdateMcpClient;
use App\Domain\Integration\Services\McpAdminClient;
use App\Domain\Integration\Services\McpAdminException;
use App\Domain\Integration\Services\McpClientManagePolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 管理者がOAuth2クライアントの名前・redirect URIを変更する。mcpのPATCHを先に行い、成功後に`mcp_client.updated`を記録する。
 * 削除済み・存在しないクライアントは変更できない(404・DomainRuleException。mcpは変えない)。
 * 認定のスナップショット(名前・接続先)は追随させない(決定R3)。
 *
 * @implements CommandHandler<UpdateMcpClient>
 */
class UpdateMcpClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly McpAdminClient $mcp,
    ) {}

    /**
     * @return array<string, mixed> mcpの応答(更新後のクライアント1件)
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof UpdateMcpClient);

        $actor = User::query()->findOrFail($command->updatedByUserId);
        if (! $this->access->hasGlobalPermission($actor, McpClientManagePolicy::PERMISSION)) {
            throw new AuthorizationException('OAuthアプリを変更するには、管理権限(mcp_client.manage)が必要です。');
        }

        $aggregate = McpClientTrustAggregate::retrieve($command->clientId);
        if ($aggregate->isDeleted()) {
            throw new DomainRuleException('このアプリは削除されているため、変更できません。');
        }

        try {
            $updated = $this->mcp->update($command->clientId, $command->clientName, $command->redirectUris);
        } catch (McpAdminException $e) {
            if ($e->errorCode === 'client_not_found') {
                throw new NotFoundHttpException('OAuthアプリが見つかりません。');
            }

            throw $e;
        }

        $aggregate->update($command->clientName, $command->redirectUris, $actor->id)->persist();

        return $updated;
    }
}
