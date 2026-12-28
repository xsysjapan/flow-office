<?php

namespace App\Models;

use App\Mcp\Support\LinkSession;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\Client;

/**
 * Passportのクライアント。
 *
 * - dynamically_registered: DCR(動的クライアント登録)で登録されたかを示す。信頼の状態はbackendが持つ(自動信頼ルールで決まる)。
 *   事前登録クライアント(php artisan mcp:register-client / passport:client)は、署名クレームの verified=true として
 *   backend に伝わり、初回の記録で信頼済みになる(表示用・初回の記録の入力。信頼の判定そのものには使わない)。
 * - skipsAuthorization: Passportの同意画面は使わない(同意は backend の承認ページが担う)。承認ページを
 *   通った直後の1回限りのセッションフラグ(LinkSession::consentFor)がこのクライアント・ユーザーに
 *   立っているときだけ true。それ以外は常にfalseで、承認ページへ戻す(同意の使い回しをしない)。
 */
class McpClient extends Client
{
    /** トークンエンドポイントの認証方式(oauth_clients.token_endpoint_auth_method)。 */
    public const AUTH_NONE = 'none';

    public const AUTH_CLIENT_SECRET_BASIC = 'client_secret_basic';

    public const AUTH_CLIENT_SECRET_POST = 'client_secret_post';

    protected static function booted(): void
    {
        static::creating(function (self $client): void {
            // DCRエンドポイント(mcp.oauth.register)経由の作成は常にDCR(dynamically_registered=true)・公開(none)として記録する(信頼するかはbackendの自動信頼ルールが決める)。
            if (request()->routeIs('mcp.oauth.register')) {
                $client->dynamically_registered = true;
                $client->token_endpoint_auth_method = self::AUTH_NONE;

                return;
            }

            // 管理画面・CLIの作成: 機密(secret あり)は client_secret_basic、公開は none(secret は Passport が作成時に設定する)。
            $client->token_endpoint_auth_method = $client->getAttribute('secret') !== null && $client->getAttribute('secret') !== ''
                ? self::AUTH_CLIENT_SECRET_BASIC
                : self::AUTH_NONE;
        });
    }

    protected function casts(): array
    {
        return ['dynamically_registered' => 'bool'];
    }

    /**
     * 管理APIが扱う対象: 失効していない認可コードグラントのクライアント(personal access等は含めない)。
     */
    public function scopeAdministrable(Builder $query): void
    {
        $query->where('revoked', false)->where('grant_types', 'like', '%"authorization_code"%');
    }

    public function verified(): bool
    {
        return ! (bool) $this->dynamically_registered;
    }

    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        return app(LinkSession::class)->consentFor((string) $this->getKey(), $user->getAuthIdentifier());
    }
}
