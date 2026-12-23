<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Domain\Integration\Commands\RegisterMcpClient;
use App\Domain\Integration\Services\McpAdminClient;
use App\Domain\Integration\Services\McpAdminException;
use App\Domain\Integration\Services\McpClientManagePolicy;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 管理者がOAuth2クライアントを登録する。
 *
 * 外部副作用を持つCommand(docs/03-architecture.md 3.10の例外節。決定R5): 権限は**mcpを呼ぶ前に**検査し、足りなければ何も作らない(R2)。
 * mcpで登録(client_idの発番)→成功後に`mcp_client.registered`を記録する。記録が失敗したらmcpの登録を削除する補償を
 * best effortで試みて、元の例外を投げ直す(補償が失敗したらmcpの一覧に残るので、ログから確認する)。
 * 認定は`mcp_client.registered`のReactorが行う(同じ連鎖。1トランザクション)。
 *
 * 結果はクライアントのシークレットを含む(登録の応答にだけ使う。イベント・Commandには残さない)。
 *
 * @implements CommandHandler<RegisterMcpClient>
 */
class RegisterMcpClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly McpAdminClient $mcp,
    ) {}

    /**
     * @return array{client_id: string, client_secret: ?string, client: array<string, mixed>}
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof RegisterMcpClient);

        $actor = User::query()->findOrFail($command->registeredByUserId);
        if (! $this->access->hasGlobalPermission($actor, McpClientManagePolicy::PERMISSION)) {
            throw new AuthorizationException('OAuthアプリを登録するには、管理権限(mcp_client.manage)が必要です。');
        }
        // 認定の選択は業務のルール(受け入れ条件 §4: mcp_client.trust が無いと422)。mcpを呼ぶ前に拒否する。
        if ($command->certify && ! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new DomainRuleException('「認定アプリにする」を選ぶには、認定の権限(mcp_client.trust)が必要です。');
        }

        $created = $this->mcp->create($command->clientName, $command->redirectUris, $command->isConfidential);
        $clientId = (string) ($created['client_id'] ?? '');
        if ($clientId === '') {
            throw new McpAdminException('OAuthアプリの管理サーバー(MCP)に接続できませんでした。', McpAdminException::UNAVAILABLE);
        }

        try {
            McpClientTrustAggregate::retrieve($clientId)
                ->register(
                    clientName: $command->clientName,
                    redirectUris: $command->redirectUris,
                    isConfidential: $command->isConfidential,
                    certify: $command->certify,
                    registeredByUserId: $actor->id,
                    registeredAt: now()->format('Y-m-d H:i:s'),
                )
                ->persist();
        } catch (Throwable $e) {
            $this->compensate($clientId);

            throw $e;
        }

        return [
            'client_id' => $clientId,
            'client_secret' => isset($created['client_secret']) ? (string) $created['client_secret'] : null,
            'client' => $created,
        ];
    }

    /**
     * 記録に失敗したときのmcpの登録の取り消し(best effort)。失敗しても元の例外を優先する。
     * ログにはclient_idだけを書く(シークレット・応答本文・例外メッセージは書かない)。
     */
    private function compensate(string $clientId): void
    {
        try {
            $this->mcp->delete($clientId);
        } catch (Throwable) {
            Log::error('OAuthアプリの登録の取り消し(補償)に失敗しました。MCPの一覧に残っていないか確認してください。', ['client_id' => $clientId]);
        }
    }
}
