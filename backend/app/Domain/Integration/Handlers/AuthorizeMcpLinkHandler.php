<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Commands\AuthorizeMcpLink;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Exceptions\OAuthClientBlockedException;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\McpLinkRequestVerifier;
use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Models\IntegrationClientType;
use App\Models\McpLinkCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * UC-I004: 承認ページからのMCP連携。OAuth2クライアントの信頼・ブロックは ApplicationClientTrustPolicy::stateOf(記録済みはその状態、未記録は自動信頼ルールの評価の予測)で判定する。署名付き`request`・callback許可リスト・nonce・スコープを検証し、
 * 既存の登録処理(`RegisterIntegrationHandler`。Sanctumトークン・application_integrations・
 * `application_integration.registered`)を1回だけ行い、同一トランザクションでワンタイムコード
 * (`mcp_link_codes`。認証手続きの保持領域)を作る。許可の正は`registered`(docs/changesets/20261220-ai-connector-mcp/spec.md)。
 * 未記録のOAuth2クライアントの記録と、新しいリダイレクトURLの自動信頼ルールの作成は、`registered`を受ける同期Reactorの連鎖で行う
 * (`RecordOAuthClientOnIntegrationRegistered`→`EnsureAutoTrustRulesOnOAuthClientRecorded`。docs/changesets/20261227-oauth-client-trust)。
 * ブロック中のOAuth2クライアントの許可は422(`client_blocked`)。
 *
 * @implements CommandHandler<AuthorizeMcpLink>
 */
class AuthorizeMcpLinkHandler implements CommandHandler
{
    public function __construct(
        private readonly McpLinkRequestVerifier $verifier,
        private readonly McpLinkScopePolicy $scopePolicy,
        private readonly ApplicationClientTrustPolicy $trustPolicy,
        private readonly RegisterIntegrationHandler $registerHandler,
    ) {}

    /**
     * @return array{redirect_url: string}
     */
    public function handle(Command $command): array
    {
        assert($command instanceof AuthorizeMcpLink);

        // 署名・期限・iss・claimsの形が不正なら422(DomainRuleException)。
        $claims = $this->verifier->verify($command->request);

        if (! $this->verifier->isCallbackAllowed($claims['callback'])) {
            throw ValidationException::withMessages(['request' => '許可されていない戻り先です。']);
        }

        if (McpLinkCode::query()->where('nonce', $claims['nonce'])->exists()) {
            throw ValidationException::withMessages(['request' => 'この許可の要求は既に使用されています。']);
        }

        $user = User::query()->findOrFail($command->userId);
        $scopes = array_values(array_unique($command->scopes));
        // 信頼・ブロックの判定は ApplicationClientTrustPolicy::stateOf の1か所(表示・許可・記録が同じ判定)。
        $client = $this->trustPolicy->stateOf($claims['client_id'], $claims['redirect_uris'], $claims['verified'], $claims['client_name']);
        if ($client->blocked) {
            throw new OAuthClientBlockedException;
        }
        $violations = $this->scopePolicy->violations($user, $scopes, $claims['scopes'], $client);
        if ($violations !== []) {
            throw ValidationException::withMessages(['scopes' => $violations]);
        }

        $result = $this->registerHandler->handle(new RegisterIntegration(
            ownerUserId: $user->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: $claims['client_name'],
            purpose: null,
            scopes: $scopes,
            registeredByUserId: $user->id,
            operationRoute: 'mcp',
            clientId: $claims['client_id'],
            preRegistered: $claims['verified'],
            claimScopes: $claims['scopes'],
            redirectUris: $claims['redirect_uris'],
        ));

        $code = Str::random(64);

        try {
            McpLinkCode::query()->create([
                'code_hash' => hash('sha256', $code),
                'nonce' => $claims['nonce'],
                'integration_id' => $result['integration']->id,
                'encrypted_token' => Crypt::encryptString($result['plainTextToken']),
                'expires_at' => now()->addSeconds((int) config('mcp_link.code_ttl_seconds', 120)),
                'used_at' => null,
                'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // 同じnonceの並行承認。例外はトランザクション全体を巻き戻す(連携も作らない)。
            throw ValidationException::withMessages(['request' => 'この許可の要求は既に使用されています。']);
        }

        return ['redirect_url' => McpLinkRequestVerifier::appendQuery($claims['callback'], 'code='.$code)];
    }
}
