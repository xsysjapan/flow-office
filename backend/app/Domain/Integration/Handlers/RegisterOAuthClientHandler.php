<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\RegisterOAuthClient;
use App\Domain\Integration\Services\AggregateWriter;
use App\Domain\Integration\Services\McpAdminClient;
use App\Domain\Integration\Services\McpAdminException;
use App\Domain\Integration\Services\OAuthClientManagePolicy;
use App\Domain\Integration\Services\AutoTrustRulePolicy;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 管理者がOAuth2クライアントを登録する。
 *
 * 外部副作用を持つCommand(docs/03-architecture.md 3.10の例外節。決定R5): 権限は**mcpを呼ぶ前に**検査し、足りなければ何も作らない(R2)。
 * mcpで登録(client_idの発番)→成功後に`oauth_client.registered`を記録する。記録が失敗したらmcpの登録を削除する補償を
 * best effortで試みて、元の例外を投げ直す(補償が失敗したらmcpの一覧に残るので、ログから確認する)。
 * 登録時の信頼(`trusted`)・リフレッシュトークンの更新方式は、そのまま`oauth_client.registered`に記録する(信頼の根拠は`admin_registered`)。
 * 新しいリダイレクトURLの未信頼ルールの自動作成は、`oauth_client.registered`のReactor(`EnsureAutoTrustRulesOnOAuthClientRecorded`)が行う(同じ連鎖)。
 *
 * 結果はクライアントのシークレットを含む(登録の応答にだけ使う。イベント・Commandには残さない)。
 *
 * @implements CommandHandler<RegisterOAuthClient>
 */
class RegisterOAuthClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly McpAdminClient $mcp,
        private readonly AutoTrustRulePolicy $rules,
        private readonly AggregateWriter $writer,
    ) {}

    /**
     * @return array{client_id: string, client_secret: ?string, client: array<string, mixed>}
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof RegisterOAuthClient);

        $actor = User::query()->findOrFail($command->registeredByUserId);
        if (! $this->access->hasGlobalPermission($actor, OAuthClientManagePolicy::PERMISSION)) {
            throw new AuthorizationException('OAuth2クライアントを登録するには、管理権限(oauth_client.manage)が必要です。');
        }
        // 信頼は全ユーザーが変更できるため、登録時の信頼の選択に追加の権限は要らない(docs/changesets/20261227-oauth-client-trust 論点4)。
        // リフレッシュトークンの更新方式は、指定が無ければ自動信頼ルールの評価の値(ルールの初期のリフレッシュトークンの更新方式)。
        $refreshTokenPolicy = $command->refreshTokenPolicy
            ?? $this->rules->initialStateFor($command->redirectUris, false)->refreshTokenPolicy;
        McpRefreshTokenPolicy::assertValid($refreshTokenPolicy);

        $created = $this->mcp->create($command->clientName, $command->redirectUris, $command->isConfidential);
        $clientId = (string) ($created['client_id'] ?? '');
        if ($clientId === '') {
            throw new McpAdminException('OAuthアプリの管理サーバー(MCP)に接続できませんでした。', McpAdminException::UNAVAILABLE);
        }

        try {
            $this->writer->apply(OAuthClientAggregate::class, $clientId, fn (OAuthClientAggregate $aggregate) => $aggregate->register(
                clientName: $command->clientName,
                redirectUris: $command->redirectUris,
                isConfidential: $command->isConfidential,
                trusted: $command->trusted,
                refreshTokenPolicy: $refreshTokenPolicy,
                registeredByUserId: $actor->id,
                registeredByUserName: (string) $actor->name,
                registeredAt: now()->format('Y-m-d H:i:s'),
            ));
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
