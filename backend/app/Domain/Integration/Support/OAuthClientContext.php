<?php

namespace App\Domain\Integration\Support;

/**
 * OAuth2クライアントがまだ記録されていないとき、記録(`oauth_client.recorded`)に使う名前・リダイレクトURL・事前登録の別。
 * 署名付きの許可リクエスト(クレーム)・本人の連携・mcpの一覧のいずれかから、入口(Controller)が作る。
 */
final class OAuthClientContext
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $preRegistered,
    ) {}
}
