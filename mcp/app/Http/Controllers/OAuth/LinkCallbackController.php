<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Mcp\Support\AuthorizeIntent;
use App\Mcp\Support\BackendLinkExchange;
use App\Mcp\Support\IntegrationRevocationNotifier;
use App\Mcp\Support\LinkSession;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Bridge\User as BridgeUser;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * 承認ページからの戻り先 `/oauth/link/callback`。
 *
 * - `?code=`: セッションのnonce(クエリのnonceは使わない)でbackendの交換APIを呼び、(mcp_user, クライアント)の
 *   backend連携トークンを保存し、1回限りの同意フラグを立ててWebログインし、元の /oauth/authorize へ戻す。
 * - `?error=access_denied`: キャンセル。セッションの url.intended から client_id・redirect_uri を再検証し、
 *   検証済みredirect URIへOAuthの access_denied を返す(クエリのredirectは信用しない)。
 */
class LinkCallbackController extends Controller
{
    use ConvertsPsrResponses, HandlesOAuthErrors;

    public function __construct(
        private readonly AuthorizationServer $server,
        private readonly LinkSession $link,
        private readonly BackendLinkExchange $exchange,
        private readonly IntegrationRevocationNotifier $notifier,
    ) {}

    public function __invoke(Request $request): Response
    {
        $intent = AuthorizeIntent::from($this->link->intendedUrl());
        $nonce = $this->link->nonce();

        if ($intent === null || $nonce === null) {
            $this->link->clearPending();

            return $this->failure('連携の有効期限が切れたか、認可リクエストが見つかりません。', 400);
        }

        if ($request->query('error') === 'access_denied') {
            return $this->deny($request, $intent);
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->failure('承認ページからの応答が不正です。', 400);
        }

        // nonceはセッションの値を使う。クエリに付いたnonceは参照しない。
        $result = $this->exchange->exchange($code, $nonce);
        if ($result === null) {
            $this->link->clearPending();

            return $this->failure('flow-officeでの承認を確認できませんでした。', 400);
        }

        $user = McpUser::query()->updateOrCreate(
            ['email' => $result['email']],
            ['display_name' => $result['name'] !== '' ? $result['name'] : null],
        );

        // 上書きの前に、同じ(利用者, クライアント)の旧連携IDを退避する(再接続で旧連携を置き換えたことを通知する)。
        $previousIntegrationId = McpUserBackendToken::query()
            ->where('mcp_user_id', $user->getKey())
            ->where('passport_client_id', (string) $intent->client->getKey())
            ->value('integration_id');

        $backendToken = McpUserBackendToken::query()->firstOrNew([
            'mcp_user_id' => $user->getKey(),
            'passport_client_id' => (string) $intent->client->getKey(),
        ]);
        $backendToken->setPlainToken($result['token']);
        $backendToken->integration_id = $result['integration_id'];
        $backendToken->save();

        if ($previousIntegrationId !== null && (string) $previousIntegrationId !== $result['integration_id']) {
            $this->notifier->notify(
                (string) $previousIntegrationId,
                IntegrationRevocationNotifier::REASON_REPLACED,
                (string) $user->email,
                $result['integration_id'],
            );
        }

        // 承認ページを通った直後の、このクライアント・ユーザーに対する1回限りの同意。
        $request->session()->regenerate();
        Auth::guard('web')->login($user);
        $this->link->grantConsent((string) $intent->client->getKey(), $user->getKey());

        return redirect()->to($intent->url);
    }

    private function deny(Request $request, AuthorizeIntent $intent): Response
    {
        $this->link->clearPending();
        $request->session()->forget(LinkSession::INTENDED);

        $psrRequest = (new PsrHttpFactory)->createRequest(Request::create($intent->url, 'GET'));

        return $this->withErrorHandling(function () use ($psrRequest) {
            $authRequest = $this->server->validateAuthorizationRequest($psrRequest);
            $authRequest->setUser(new BridgeUser('0'));
            $authRequest->setAuthorizationApproved(false);

            return $this->convertResponse(
                $this->server->completeAuthorizationRequest($authRequest, app(ResponseInterface::class))
            );
        });
    }

    private function failure(string $message, int $status): Response
    {
        return response()->view('oauth.error', ['message' => $message], $status);
    }
}
