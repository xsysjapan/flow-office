<?php

namespace App\OAuth\Grants;

use App\Http\Middleware\AuditRefreshGrant;
use App\Mcp\Support\BackendLinkChecker;
use App\OAuth\ResponseTypes\PresentedRefreshTokenBearerResponse;
use Carbon\Carbon;
use DateInterval;
use DateTimeImmutable;
use Exception;
use LogicException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestAccessTokenEvent;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\RequestRefreshTokenEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * リフレッシュトークンの更新。次の3点を拡張する(docs/changesets/20261226-refresh-token-reuse-detection)。
 *
 * 1. バックエンド連携の確認: そのユーザー・クライアントの連携が今も有効かを確かめる(BackendLinkChecker)。
 *    backendが失効条件(401、または403+account_inactive、または/access/meの403)を返したら、Passportのトークンを
 *    失効(TokenRevoker)して invalid_grant で拒否する。5xx・タイムアウトでは拒否しない。
 * 2. 系列(family)とローテーション: 更新で旧トークンを使用済み(used_at・revoked_reason='rotated')にし、
 *    同じ系列の後継(family_id を引き継ぎ、parent_id=親)を発行する。
 * 3. 再利用検知(猶予なし): 使用済みのトークンが再び提示されたら、同じ系列の全てのリフレッシュトークンと
 *    そのアクセストークンを失効し(revoked_reason='reuse_detected')、invalid_grant で拒否する。
 *
 * 更新の順序:
 * - 検証(復号・クライアント・期限)と状態の判定(使用済み・失効・存在しない)はロックを取らずに行う。
 *   使用済みなら系列を失効する(このときは失効をコミットしてから拒否する)。
 * - バックエンドの確認(HTTP)はロックを保持せずに行う。
 * - 新旧の発行・失効は1つのDBトランザクションで、対象の行を lockForUpdate で排他しながら行う。
 *   ロックを待った後続は、先行のコミット後の状態(使用済み)を見て再利用として扱う。
 * - 拒否のための例外は、トランザクションの外で投げる(失効のコミットをロールバックさせない)。
 *   トランザクション内の失敗は例外のまま全体をロールバックし、旧トークンは失効しない。
 *
 * 機密クライアント(isConfidential。client_secret を持つ)は、リフレッシュトークンを入れ替えない
 * (docs/changesets/20261227-confidential-client-refresh)。更新は次のとおり:
 * - 行を排他ロックして新しいアクセストークンを発行し、行の access_token_id を新しいものへ更新する。
 *   旧アクセストークンは失効させず、有効期限まで有効のまま(並行・連続の更新で先の応答のトークンを失効させないため)。
 *   行の使用・失効・有効期限は変えず、応答の refresh_token は受け取った文字列をそのまま返す(後継は作らない)。
 *   連携の失効・クライアントの削除は、user+client の全アクセストークンを失効するので取りこぼさない。
 * - 入れ替え前の旧行(使用済み)を再送しても、系列は失効しない(拒否のみ)。
 * 公開クライアントは従来どおり(入れ替え・系列・再利用検知)。ただし接続先が認定され `reuse`(backendの /access/me の
 * refresh_token_policy。docs/changesets/20261227-trusted-destination)の公開クライアントは、機密と同じく入れ替えない
 * (クライアント認証はなし。再利用検知もしない)。入れ替え済みの初代の行を提示された場合は、従来どおり公開の再利用検知(系列の失効)。
 * 理由: RFC 9700 §4.14.2 は、公開クライアントに入れ替えか送信者の制約を求める。機密クライアントは、クライアント認証が保護にあたる。
 *
 * 拒否の理由(監査の理由コード)は AuditRefreshGrant::remember で残す。応答(エラーの種類)は従来どおり。
 */
class BackendCheckedRefreshTokenGrant extends RefreshTokenGrant
{
    use RejectsClientSecretForPublicClient;

    private const STATE_ACTIVE = 'active';

    private const STATE_MISSING = 'missing';

    private const STATE_REVOKED = 'revoked';

    private const STATE_REUSED = 'reused';

    /** 同じトークンの処理中の要求を数えるキーの接頭辞(キャッシュ・TTL 60秒)。 */
    private const INFLIGHT_PREFIX = 'refresh-inflight:';

    private const INFLIGHT_TTL_SECONDS = 60;

    /** 処理中の要求として数えたキャッシュのキー(finally で減らす)。 */
    private ?string $inflightKey = null;

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        try {
            return $this->respond($request, $responseType, $accessTokenTTL);
        } finally {
            $this->leaveInflight();
        }
    }

    private function respond(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        // 機密クライアントの更新は、受け取った文字列を応答に載せる(PresentedRefreshTokenBearerResponse。McpPassportServiceProvider で設定)。
        if (! $responseType instanceof PresentedRefreshTokenBearerResponse) {
            throw new LogicException('The response type must be PresentedRefreshTokenBearerResponse.');
        }

        $client = $this->validateClient($request);
        $oldRefreshToken = $this->validateOldRefreshToken($request, $client->getIdentifier());

        $scopes = $this->validateScopes(
            $this->getRequestParameter(
                'scope',
                $request,
                implode(self::SCOPE_DELIMITER_STRING, $oldRefreshToken['scopes'])
            )
        );

        // 元のスコープを超える更新は拒否する(従来どおり)。
        foreach ($scopes as $scope) {
            if (in_array($scope->getIdentifier(), $oldRefreshToken['scopes'], true) === false) {
                throw OAuthServerException::invalidScope($scope->getIdentifier());
            }
        }

        $userId = $oldRefreshToken['user_id'];
        if (is_int($userId)) {
            $userId = (string) $userId;
        }

        $scopes = $this->scopeRepository->finalizeScopes($scopes, $this->getIdentifier(), $client, $userId);

        // 機密クライアント、または接続先が reuse(backendの /access/me の refresh_token_policy)のときは入れ替えない。
        $withoutRotation = $client->isConfidential() || $oldRefreshToken['refresh_token_policy'] === 'reuse';
        $result = $withoutRotation
            ? $this->refreshWithoutRotation($oldRefreshToken, $client, $userId, $scopes, $accessTokenTTL)
            : $this->rotate($oldRefreshToken, $client, $userId, $scopes, $accessTokenTTL);

        if ($result['state'] === self::STATE_REUSED) {
            AuditRefreshGrant::remember(['reason' => 'refresh_token_reuse_detected', 'revoked_rows' => $result['revoked_rows']]);

            throw OAuthServerException::invalidRefreshToken('The refresh token has already been used.');
        }

        if ($result['state'] !== self::STATE_ACTIVE) {
            AuditRefreshGrant::remember(['reason' => $this->reasonOf($result['state'])]);

            throw OAuthServerException::invalidRefreshToken('The refresh token is no longer valid.');
        }

        $accessToken = $result['access_token'];
        $this->getEmitter()->emit(new RequestAccessTokenEvent(RequestEvent::ACCESS_TOKEN_ISSUED, $request, $accessToken));
        $responseType->setAccessToken($accessToken);

        $refreshToken = $result['refresh_token'];
        if ($withoutRotation) {
            // 入れ替えないので、新しいリフレッシュトークンは発行しない(発行イベント・new_token_ref は無い)。
            // 応答の refresh_token は受け取った文字列と同じ値にする。
            $responseType->setRefreshToken($refreshToken);
            $responseType->setPresentedRefreshToken((string) $this->getRequestParameter('refresh_token', $request));

            return $responseType;
        }

        if ($refreshToken !== null) {
            AuditRefreshGrant::remember(['new_token_ref' => $this->tokenRefOf($refreshToken->getIdentifier())]);
            $this->getEmitter()->emit(new RequestRefreshTokenEvent(RequestEvent::REFRESH_TOKEN_ISSUED, $request, $refreshToken));
            $responseType->setRefreshToken($refreshToken);
        }

        return $responseType;
    }

    /**
     * 検証(復号・クライアント・期限・状態)とバックエンドの連携の確認。ロックは取らない。
     * 使用済みのトークンは系列を失効してから拒否する(失効はコミットされる)。
     *
     * @throws OAuthServerException
     *
     * @return array<string, mixed>
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        $encryptedRefreshToken = $this->getRequestParameter('refresh_token', $request)
            ?? throw OAuthServerException::invalidRequest('refresh_token');

        try {
            $refreshToken = $this->decrypt($encryptedRefreshToken);
        } catch (Exception $e) {
            AuditRefreshGrant::remember(['reason' => 'refresh_token_malformed']);

            throw OAuthServerException::invalidRefreshToken('Cannot decrypt the refresh token', $e);
        }

        $data = json_decode($refreshToken, true);
        if (! is_array($data) || ! isset($data['refresh_token_id'], $data['access_token_id'], $data['client_id'], $data['expire_time'], $data['scopes'])) {
            AuditRefreshGrant::remember(['reason' => 'refresh_token_malformed']);

            throw OAuthServerException::invalidRefreshToken('The refresh token is malformed.');
        }

        if ($data['client_id'] !== $clientId) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::REFRESH_TOKEN_CLIENT_FAILED, $request));
            AuditRefreshGrant::remember(['reason' => 'refresh_token_client_mismatch']);

            throw OAuthServerException::invalidRefreshToken('Token is not linked to client');
        }

        $userId = $data['user_id'] ?? null;
        if ($userId !== null) {
            AuditRefreshGrant::remember(['user_id' => (int) $userId]);
        }

        // 入れ替えの判定に使う接続先の扱い(backendの確認の結果。確認しなければ null=入れ替える)。
        $data['refresh_token_policy'] = null;

        // 同じトークンの処理中の要求を数える(受信時の件数を監査に残す。減らすのは respondToAccessTokenRequest の finally)。
        $tokenRef = $this->tokenRefOf((string) $data['refresh_token_id']);
        AuditRefreshGrant::remember(['token_ref' => $tokenRef, 'inflight_same_token' => $this->enterInflight($tokenRef)]);

        if ($data['expire_time'] < time()) {
            AuditRefreshGrant::remember(['reason' => 'refresh_token_expired', 'presented_state' => 'expired']);

            throw OAuthServerException::invalidRefreshToken('Token has expired');
        }

        $row = Passport::refreshToken()->newQuery()->whereKey($data['refresh_token_id'])->first();
        $state = $this->stateOf($row);
        $this->rememberRow($state, $row);

        if ($state === self::STATE_REUSED && $this->isConfidentialClient($clientId)) {
            // 機密クライアントは入れ替えないので、使用済みの行は入れ替えを止める前のもの。系列は失効せず拒否のみ(決定8)。
            AuditRefreshGrant::remember(['reason' => 'refresh_token_revoked']);

            throw OAuthServerException::invalidRefreshToken('The refresh token is no longer valid.');
        }

        if ($state === self::STATE_REUSED) {
            $revokedRows = $this->revokeFamilyOf((string) $data['refresh_token_id']);
            AuditRefreshGrant::remember(['reason' => 'refresh_token_reuse_detected', 'revoked_rows' => $revokedRows]);

            throw OAuthServerException::invalidRefreshToken('The refresh token has already been used.');
        }

        if ($state !== self::STATE_ACTIVE) {
            AuditRefreshGrant::remember(['reason' => $this->reasonOf($state)]);

            throw OAuthServerException::invalidRefreshToken('The refresh token is no longer valid.');
        }

        // バックエンドの確認はロックを保持せずに行う。確定時のロック内で状態を再検査する。
        if ($userId !== null) {
            $checkStartedAt = microtime(true);
            $check = app(BackendLinkChecker::class)->check((int) $userId, $clientId);
            AuditRefreshGrant::remember(['backend_check_ms' => (int) round((microtime(true) - $checkStartedAt) * 1000)]);
            if (! $check['valid']) {
                AuditRefreshGrant::remember(['reason' => $check['reason'], 'status' => $check['status'], 'path' => $check['path']]);

                throw OAuthServerException::invalidRefreshToken('The backend integration is no longer active.');
            }

            $data['refresh_token_policy'] = $check['refresh_token_policy'];
        }

        return $data;
    }

    /**
     * 機密クライアントの更新(リフレッシュトークンを入れ替えない。決定1)。
     * 対象の行を排他ロックし、状態を再検査してから、新しいアクセストークンを発行し、行の access_token_id を新しいものへ更新する。
     * 旧アクセストークンは失効させない(有効期限まで有効)。行の使用・失効・有効期限は変えない。
     * 同時の要求は、ロックを待った後続も有効なままの行を見て、どちらも成功する。
     * 使用済みの行(入れ替え前の旧行)は再利用として扱わず、拒否のみ(決定8: 状態を revoked として返す)。
     *
     * @param  array<string, mixed>  $oldRefreshToken
     * @param  array<int, \League\OAuth2\Server\Entities\ScopeEntityInterface>  $scopes
     *
     * @return array{state: string, access_token?: \League\OAuth2\Server\Entities\AccessTokenEntityInterface, refresh_token?: \League\OAuth2\Server\Entities\RefreshTokenEntityInterface}
     */
    private function refreshWithoutRotation(array $oldRefreshToken, ClientEntityInterface $client, ?string $userId, array $scopes, DateInterval $accessTokenTTL): array
    {
        return DB::transaction(function () use ($oldRefreshToken, $client, $userId, $scopes, $accessTokenTTL): array {
            $row = Passport::refreshToken()->newQuery()
                ->whereKey($oldRefreshToken['refresh_token_id'])
                ->lockForUpdate()
                ->first();

            $state = $this->stateOf($row);

            if ($state !== self::STATE_ACTIVE) {
                return ['state' => $state === self::STATE_REUSED ? self::STATE_REVOKED : $state];
            }

            // 旧アクセストークンは失効させない(有効期限まで有効のまま)。並行・連続の更新で先の応答のトークンを失効させると、
            // 利用者側が401になり再更新の連鎖になるため。連携の失効・クライアントの削除は user+client の全アクセストークンを失効する。
            $accessToken = $this->issueAccessToken($accessTokenTTL, $client, $userId, $scopes);
            Passport::refreshToken()->newQuery()->whereKey($row->id)->update(['access_token_id' => $accessToken->getIdentifier()]);

            // 応答の型だけに使う entity(同じID・同じ有効期限)。永続化はしない。
            $refreshToken = $this->refreshTokenRepository->getNewRefreshToken()
                ?? throw new LogicException('The refresh token repository did not create an entity.');
            $refreshToken->setIdentifier((string) $row->id);
            $refreshToken->setExpiryDateTime(DateTimeImmutable::createFromInterface($row->expires_at));
            $refreshToken->setAccessToken($accessToken);

            return ['state' => self::STATE_ACTIVE, 'access_token' => $accessToken, 'refresh_token' => $refreshToken];
        });
    }

    /** クライアントが機密か(client_secret を持つ)。validateClient の後に呼ぶ。 */
    private function isConfidentialClient(string $clientId): bool
    {
        return $this->clientRepository->getClientEntity($clientId)?->isConfidential() === true;
    }

    /**
     * 更新を1つのトランザクションで確定する。対象の行を排他ロックし、状態を再検査してから
     * 旧トークンの使用済み化・新しいアクセストークン・後継のリフレッシュトークンを行う。
     * 再利用(ロックを待った後続を含む)は、系列の失効をコミットしたうえで結果を返す(例外は投げない)。
     *
     * @param  array<string, mixed>  $oldRefreshToken
     * @param  array<int, \League\OAuth2\Server\Entities\ScopeEntityInterface>  $scopes
     *
     * @return array{state: string, revoked_rows?: int, access_token?: \League\OAuth2\Server\Entities\AccessTokenEntityInterface, refresh_token?: ?\League\OAuth2\Server\Entities\RefreshTokenEntityInterface}
     */
    private function rotate(array $oldRefreshToken, ClientEntityInterface $client, ?string $userId, array $scopes, DateInterval $accessTokenTTL): array
    {
        return DB::transaction(function () use ($oldRefreshToken, $client, $userId, $scopes, $accessTokenTTL): array {
            $row = Passport::refreshToken()->newQuery()
                ->whereKey($oldRefreshToken['refresh_token_id'])
                ->lockForUpdate()
                ->first();

            $state = $this->stateOf($row);

            if ($state === self::STATE_REUSED) {
                $this->rememberRow($state, $row);

                return ['state' => $state, 'revoked_rows' => $this->revokeFamily($row->family_id ?? $row->id)];
            }

            if ($state !== self::STATE_ACTIVE) {
                return ['state' => $state];
            }

            // 系列のない既存の行は、初めての更新で自分のIDを系列にする(決定7)。
            $familyId = $row->family_id ?? $row->id;

            $this->accessTokenRepository->revokeAccessToken($row->access_token_id);
            Passport::refreshToken()->newQuery()->whereKey($row->id)->update([
                'family_id' => $familyId,
                'revoked' => true,
                'used_at' => now(),
                'revoked_reason' => 'rotated',
            ]);

            $accessToken = $this->issueAccessToken($accessTokenTTL, $client, $userId, $scopes);
            $refreshToken = $this->issueRefreshToken($accessToken);

            if ($refreshToken !== null) {
                Passport::refreshToken()->newQuery()->whereKey($refreshToken->getIdentifier())->update([
                    'family_id' => $familyId,
                    'parent_id' => $row->id,
                ]);
            }

            return ['state' => self::STATE_ACTIVE, 'access_token' => $accessToken, 'refresh_token' => $refreshToken];
        });
    }

    /**
     * リフレッシュトークンIDの一方向の短い印(sha256の先頭16桁)。値そのものは監査に残さない。
     */
    private function tokenRefOf(string $refreshTokenId): string
    {
        return substr(hash('sha256', $refreshTokenId), 0, 16);
    }

    /**
     * 提示された行の状態を監査の presented_state に写し、系列・世代・使用からの秒数を残す(調査用の詳細記録)。
     * 行が無い(missing)ときは unknown。
     */
    private function rememberRow(string $state, ?object $row): void
    {
        $presented = match ($state) {
            self::STATE_ACTIVE => 'active',
            self::STATE_REUSED => 'rotated',
            self::STATE_REVOKED => 'revoked',
            default => 'unknown',
        };

        $attributes = ['presented_state' => $presented];

        if ($row !== null) {
            $attributes['family_id'] = $row->family_id;
            $attributes['generation'] = $this->generationOf($row);

            if ($presented === 'rotated' && $row->used_at !== null) {
                $usedAt = Carbon::parse($row->used_at);
                $attributes['seconds_since_used'] = round((now()->getTimestampMs() - $usedAt->getTimestampMs()) / 1000, 3);
            }
        }

        AuditRefreshGrant::remember($attributes);
    }

    /**
     * 行の世代: 系列の初代からの親の数(初代=0)。系列のない旧行は null。
     * 系列の行を1回の問い合わせで取り、親をたどる。
     */
    private function generationOf(object $row): ?int
    {
        if ($row->family_id === null) {
            return null;
        }

        $parents = Passport::refreshToken()->newQuery()
            ->where('family_id', $row->family_id)
            ->pluck('parent_id', 'id');

        $generation = 0;
        $id = $row->id;
        $seen = [];
        while (! isset($seen[$id]) && ($parents[$id] ?? null) !== null) {
            $seen[$id] = true;
            $generation++;
            $id = $parents[$id];
        }

        return $generation;
    }

    /**
     * 同じトークンの処理中の要求を数える(受信時の件数を返す。自分は数えない)。
     * キャッシュが使えないときは null(要求は止めない)。
     */
    private function enterInflight(string $tokenRef): ?int
    {
        try {
            $key = self::INFLIGHT_PREFIX.$tokenRef;
            Cache::add($key, 0, self::INFLIGHT_TTL_SECONDS);
            $count = Cache::increment($key);

            if (! is_int($count)) {
                return null;
            }

            $this->inflightKey = $key;

            return $count - 1;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function leaveInflight(): void
    {
        if ($this->inflightKey === null) {
            return;
        }

        $key = $this->inflightKey;
        $this->inflightKey = null;

        try {
            $count = Cache::decrement($key);
            if (! is_int($count) || $count <= 0) {
                Cache::forget($key);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 行の状態。使用済み(used_at あり)を失効より先に判定する(ローテーションで失効した行は再利用とみなす)。
     * アクセストークンが無い行は、リフレッシュできないので失効扱いにする(League の isRefreshTokenRevoked と同じ)。
     */
    private function stateOf(?object $row): string
    {
        if ($row === null) {
            return self::STATE_MISSING;
        }

        if ($row->used_at !== null) {
            return self::STATE_REUSED;
        }

        if ($row->revoked || ! Passport::token()->newQuery()->whereKey($row->access_token_id)->exists()) {
            return self::STATE_REVOKED;
        }

        return self::STATE_ACTIVE;
    }

    private function reasonOf(string $state): string
    {
        return match ($state) {
            self::STATE_REUSED => 'refresh_token_reuse_detected',
            self::STATE_REVOKED => 'refresh_token_revoked',
            default => 'refresh_token_invalid',
        };
    }

    /** 使用済みのトークンの系列を、ロックを取ってから失効する(トランザクションの中で呼ぶ・コミットする)。 */
    private function revokeFamilyOf(string $refreshTokenId): int
    {
        return DB::transaction(function () use ($refreshTokenId): int {
            $row = Passport::refreshToken()->newQuery()->whereKey($refreshTokenId)->lockForUpdate()->first();

            return $row === null ? 0 : $this->revokeFamily($row->family_id ?? $row->id);
        });
    }

    /**
     * 系列の未失効のリフレッシュトークンと、そのアクセストークンを失効する(revoked_reason='reuse_detected')。
     * 使用済み(rotated)の行はそのまま残す。戻り値は失効した行数(リフレッシュ・アクセストークンの合計)。
     */
    private function revokeFamily(string $familyId): int
    {
        $rows = Passport::refreshToken()->newQuery()
            ->where('family_id', $familyId)
            ->where('revoked', false)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'access_token_id']);

        if ($rows->isEmpty()) {
            return 0;
        }

        $refreshRows = Passport::refreshToken()->newQuery()
            ->whereIn('id', $rows->pluck('id'))
            ->update(['revoked' => true, 'revoked_reason' => 'reuse_detected']);

        $accessRows = Passport::token()->newQuery()
            ->whereIn('id', $rows->pluck('access_token_id'))
            ->where('revoked', false)
            ->update(['revoked' => true]);

        return $refreshRows + $accessRows;
    }
}
