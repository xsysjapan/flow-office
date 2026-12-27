<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\McpTrustedClient;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 連携の許可する操作(スコープ)の変更の判定(docs/changesets/20261220-integration-scope-edit 決定1・3・9・10)。
 *
 * - 縮小は常に許可する。拡大(新たに追加するスコープ)だけを検査する。
 * - 個人トークンの拡大は列挙値のみ(登録時と同じ)。
 * - mcp_clientの拡大は、要求範囲(claimScopes)・更新系の検証/認定・所有者のFeature/Permissionを検査する。
 * - 管理者(本人以外)は縮小のみ。拡大を含む変更は全体を拒否する(assertActorMayChange)。
 */
class IntegrationScopeChangePolicy
{
    public function __construct(
        private readonly McpLinkScopePolicy $scopePolicy,
        private readonly McpClientTrustPolicy $trustPolicy,
    ) {}

    /**
     * 本人以外(管理者)の拡大を拒否する。拡大を含むなら、混在の変更も全体を拒否する。
     *
     * @param  array<int, string>  $previous
     * @param  array<int, string>  $requested
     *
     * @throws AuthorizationException
     */
    public function assertActorMayChange(array $previous, array $requested, bool $actorIsOwner): void
    {
        if ($actorIsOwner) {
            return;
        }

        if (array_diff($requested, $previous) !== []) {
            throw new AuthorizationException('許可する操作を広げられるのは連携の本人だけです。管理者は縮小のみできます。');
        }
    }

    /**
     * 変更後の要求(正規化済み・profile込み)の違反を`[メッセージ]`で返す(違反が無ければ空)。
     *
     * @param  array<int, string>  $requested
     * @return array<int, string>
     */
    public function violations(ApplicationIntegrationAggregate $integration, ?User $owner, array $requested): array
    {
        $errors = [];

        if ($integration->status() !== 'active') {
            $errors[] = '停止済みの連携は変更できません。';
        }

        $unknown = array_diff($requested, IntegrationScopeType::values());
        if ($unknown !== []) {
            $errors[] = '許可されていないスコープが含まれています: '.implode(', ', $unknown);
        }

        if ($errors !== []) {
            return $errors;
        }

        $added = array_values(array_diff($requested, $integration->scopes()));
        if ($added === []) {
            return [];
        }

        // mcp_clientの拡大だけ、クライアントの要求範囲・更新系の検証/認定を検査する。
        if ($integration->clientType() === IntegrationClientType::MCP_CLIENT) {
            $claimScopes = $integration->claimScopes();
            if ($claimScopes === null) {
                return ['この連携は範囲の情報が無い旧方式で登録されているため、許可する操作を広げられません。AIアプリを再接続してください。'];
            }

            $outOfClaims = array_diff($added, $claimScopes);
            if ($outOfClaims !== []) {
                $errors[] = '要求の範囲外のスコープが含まれています: '.implode(', ', $outOfClaims);
            }

            $writes = array_values(array_filter($added, fn (string $scope) => McpLinkScopePolicy::isWrite($scope)));
            $clientId = $integration->clientId();
            $certified = $clientId !== null && $this->certifiedClientIds([$clientId]) !== [];
            if ($writes !== [] && ! $this->clientMayGrantWrite($integration->clientType(), $integration->isClientVerified(), $clientId, $certified, $integration->redirectUris())) {
                $errors[] = '未検証のクライアントには更新系のスコープを許可できません: '.implode(', ', $writes);
            }
        }

        // 個人トークン・mcp_client共通: 所有者本人のFeature・Permissionの範囲外の拡大は拒否する(登録時と同じ判定)。
        if ($owner === null) {
            $errors[] = '連携の所有者を確認できないため、許可する操作を広げられません。';
        } else {
            $errors = [...$errors, ...$this->scopePolicy->accessViolations($owner, $added)];
        }

        return $errors;
    }

    /**
     * 更新系のスコープを拡大できるクライアントか。個人トークンは常に可。mcp_clientは、mcpが検証済みと署名した
     * (`isClientVerified`)か、組織が認定している(`certified`。編集時点の判定)か、連携のリダイレクトURIが
     * 認定済みの接続先に全て一致する(`McpClientTrustPolicy::isDestinationTrusted`。許可の時点の判定と同じ式)場合に可。
     * `redirectUris`がnull・空の連携(旧い連携)は接続先では判定しない。
     *
     * @param  array<int, string>|null  $redirectUris
     */
    public function clientMayGrantWrite(string $clientType, ?bool $isClientVerified, ?string $clientId, bool $certified, ?array $redirectUris = null): bool
    {
        if ($clientType !== IntegrationClientType::MCP_CLIENT) {
            return true;
        }

        return $isClientVerified === true
            || ($clientId !== null && $certified)
            || $this->trustPolicy->isDestinationTrusted($redirectUris ?? []);
    }

    /**
     * 組織が認定しているclient_idのうち、渡されたものを返す(1回のクエリ)。
     *
     * @param  array<int, string>  $clientIds
     * @return array<int, string>
     */
    public function certifiedClientIds(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        return McpTrustedClient::query()->whereIn('client_id', $clientIds)->pluck('client_id')->values()->all();
    }
}
