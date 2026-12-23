<?php

namespace App\Models;

use App\Mcp\Support\LinkSession;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\Client;

/**
 * Passportのクライアント。
 *
 * - dynamically_registered: DCR(動的クライアント登録)で登録されたクライアントは承認ページで「未検証」とし、
 *   事前登録クライアント(php artisan mcp:register-client / passport:client)は「検証済み」とする。
 * - skipsAuthorization: Passportの同意画面は使わない(同意は backend の承認ページが担う)。承認ページを
 *   通った直後の1回限りのセッションフラグ(LinkSession::consentFor)がこのクライアント・ユーザーに
 *   立っているときだけ true。それ以外は常にfalseで、承認ページへ戻す(同意の使い回しをしない)。
 */
class McpClient extends Client
{
    protected static function booted(): void
    {
        static::creating(function (self $client): void {
            // DCRエンドポイント(mcp.oauth.register)経由の作成は常に「未検証」として記録する。
            if (request()->routeIs('mcp.oauth.register')) {
                $client->dynamically_registered = true;
            }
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
