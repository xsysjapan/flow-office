<?php

namespace App\OAuth\Repositories;

use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Passport標準のリフレッシュトークンの保存に、系列(family_id)の初期値を足す
 * (docs/changesets/20261226-refresh-token-reuse-detection 決定1)。
 *
 * 認可コード交換で発行する最初のリフレッシュトークンは、自分のIDを family_id に持つ。
 * 更新で発行する後継は、この保存のあとに BackendCheckedRefreshTokenGrant が親の family_id と parent_id を設定する。
 */
class FamilyRefreshTokenRepository extends PassportRefreshTokenRepository
{
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        DB::transaction(function () use ($refreshTokenEntity): void {
            parent::persistNewRefreshToken($refreshTokenEntity);

            Passport::refreshToken()->newQuery()
                ->whereKey($refreshTokenEntity->getIdentifier())
                ->whereNull('family_id')
                ->update(['family_id' => $refreshTokenEntity->getIdentifier()]);
        });
    }
}
