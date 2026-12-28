<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者がOAuth2クライアントを登録する(docs/changesets/20261224-admin-oauth-client-management)。
 * `trusted`が真なら登録と同時に信頼済みにする(信頼の根拠は`admin_registered`)。`refreshTokenPolicy`がnullなら、自動信頼ルールの評価の値
 * (リダイレクトURLのルールの初期のリフレッシュトークンの更新方式)を使う。
 * シークレットは入力にも永続の項目にも含めない(Handlerの結果としてだけ返す)。
 */
class RegisterOAuthClient implements Command
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $isConfidential,
        public readonly bool $trusted,
        public readonly string $registeredByUserId,
        public readonly ?string $refreshTokenPolicy = null,
    ) {}
}
