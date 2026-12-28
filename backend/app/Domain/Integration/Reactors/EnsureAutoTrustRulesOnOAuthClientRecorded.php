<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\EnsureOAuthAutoTrustRule;
use App\Domain\Integration\Events\OAuthClientRecorded;
use App\Domain\Integration\Events\OAuthClientRegistered;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * OAuth2クライアントが記録・登録されたとき(`oauth_client.recorded`・`oauth_client.registered`)、そのリダイレクトURLの各々に自動信頼ルールが
 * 無ければ、未信頼(初期の信頼=未信頼・リフレッシュトークンの更新方式=毎回更新)のルールを自動作成する(`EnsureOAuthAutoTrustRule`。source=`auto`。
 * docs/changesets/20261227-oauth-client-trust 論点2)。同期・1トランザクション(原則15・17)。すでにルールのあるURLは何もしない(冪等)。
 *
 * ルールの名前はクライアントが名乗った名前(自己申告)。規則に合わないURL(検証に失敗するもの)はルールを作らず飛ばす
 * (1件の不正で連鎖全体を失敗させない)。評価(`AutoTrustRulePolicy`)はこの連鎖より前(記録の時点)に済んでいる。
 */
class EnsureAutoTrustRulesOnOAuthClientRecorded extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onOAuthClientRecorded(OAuthClientRecorded $event): void
    {
        $this->ensure($event->clientId, $event->clientName, $event->redirectUris);
    }

    public function onOAuthClientRegistered(OAuthClientRegistered $event): void
    {
        $this->ensure($event->clientId, $event->clientName, $event->redirectUris);
    }

    /**
     * @param  array<int, string>  $redirectUris
     */
    private function ensure(string $clientId, string $clientName, array $redirectUris): void
    {
        $done = [];
        foreach ($redirectUris as $uri) {
            $normalized = OAuthRedirectUrl::normalize($uri);
            if ($normalized === null || isset($done[$normalized])) {
                continue;
            }
            $done[$normalized] = true;

            $this->commandBus->dispatch(new EnsureOAuthAutoTrustRule(
                redirectUrl: $normalized,
                label: $clientName !== '' ? Str::limit($clientName, 255, '') : (string) parse_url($normalized, PHP_URL_HOST),
                firstClientId: $clientId,
            ));
        }
    }
}
