<?php

namespace App\Domain\Integration\Services;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Support\OAuthClientContext;
use App\Models\ApplicationIntegration;
use App\Models\OAuthClientState;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 「自分が関わるOAuth2クライアント」の判定と、未記録のクライアントを記録するときの名前・リダイレクトURLの取得元
 * (docs/changesets/20261227-oauth-client-trust 論点4-2・レビュー指摘H3)。入口(Controller)が使う。
 *
 * 一般ユーザーが信頼・解除・リフレッシュトークンの更新方式の変更を行える範囲は、(i) 署名付きの許可リクエスト(`request`。client_idが一致するもの。名前・URLはクレーム)、
 * (ii) 本人の失効していない連携のclient_id(名前は連携の名前。記録済みならその状態)に限る。無関係な・存在しないclient_idは404
 * (ボディでclient_idを受けない・任意のclient_idでイベントを作らせない)。管理者(全社の`oauth_client.manage`または`oauth_client.trust`)は、
 * 全てのclient_idを操作でき、未記録のクライアントの名前・URLはmcpの一覧から取る。
 */
class OAuthClientAccessResolver
{
    public function __construct(
        private readonly McpLinkRequestVerifier $verifier,
        private readonly EffectiveAccessResolver $access,
        private readonly McpAdminClient $mcp,
    ) {}

    /**
     * @throws NotFoundHttpException 関わりのない・存在しないclient_id
     * @throws ValidationException 署名付きrequestが不正
     */
    public function resolveForUser(User $user, string $clientId, ?string $signedRequest): OAuthClientContext
    {
        if ($signedRequest !== null && $signedRequest !== '') {
            return $this->fromSignedRequest($clientId, $signedRequest);
        }

        $own = ApplicationIntegration::query()
            ->where('owner_user_id', $user->id)
            ->where('client_id', $clientId)
            ->whereIn('status', ['active', 'disabled'])
            ->orderBy('id')
            ->first(['client_name']);
        if ($own !== null) {
            return $this->fromRecordedOr($clientId, new OAuthClientContext((string) $own->client_name, [], false));
        }

        if ($this->isAdmin($user)) {
            return $this->resolveForAdmin($clientId);
        }

        throw new NotFoundHttpException('OAuth2クライアントが見つかりません。');
    }

    /**
     * 管理者の操作(全てのclient_id)。記録済みならその状態の名前・URL、未記録ならmcpの一覧から取る(無ければ404)。
     *
     * @throws NotFoundHttpException
     */
    public function resolveForAdmin(string $clientId): OAuthClientContext
    {
        $row = OAuthClientState::query()->find($clientId);
        if ($row !== null) {
            return new OAuthClientContext((string) $row->client_name, array_values((array) $row->redirect_uris), false);
        }

        foreach ($this->mcp->list() as $client) {
            if ((string) ($client['client_id'] ?? '') === $clientId) {
                return new OAuthClientContext(
                    (string) ($client['name'] ?? ''),
                    array_values((array) ($client['redirect_uris'] ?? [])),
                    ($client['registration_type'] ?? null) === 'pre_registered',
                );
            }
        }

        throw new NotFoundHttpException('OAuth2クライアントが見つかりません。');
    }

    public function isAdmin(User $user): bool
    {
        return $this->access->hasGlobalPermission($user, OAuthClientManagePolicy::PERMISSION)
            || $this->access->hasGlobalPermission($user, ApplicationClientTrustPolicy::PERMISSION);
    }

    private function fromSignedRequest(string $clientId, string $jwt): OAuthClientContext
    {
        try {
            $claims = $this->verifier->verify($jwt);
        } catch (DomainRuleException $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }
        if (! $this->verifier->isCallbackAllowed($claims['callback'])) {
            throw ValidationException::withMessages(['request' => '許可されていない戻り先です。']);
        }
        if ($claims['client_id'] !== $clientId) {
            throw new NotFoundHttpException('OAuth2クライアントが見つかりません。');
        }

        return new OAuthClientContext($claims['client_name'], $claims['redirect_uris'], $claims['verified']);
    }

    private function fromRecordedOr(string $clientId, OAuthClientContext $fallback): OAuthClientContext
    {
        $row = OAuthClientState::query()->find($clientId);
        if ($row === null) {
            return $fallback;
        }

        return new OAuthClientContext((string) $row->client_name, array_values((array) $row->redirect_uris), false);
    }
}
