<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Support\ApplicationClientState;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 連携の許可する操作(スコープ)の変更の判定(docs/changesets/20261220-integration-scope-edit 決定1・3・9・10)。
 *
 * - 縮小は常に許可する。拡大(新たに追加するスコープ)だけを検査する。
 * - 個人トークンの拡大は列挙値のみ(登録時と同じ)。
 * - mcp_clientの拡大は、要求範囲(claimScopes)・更新系の信頼(OAuth2クライアントの状態。ブロック中は不可)・所有者のFeature/Permissionを検査する。
 * - 管理者(本人以外)は縮小のみ。拡大を含む変更は全体を拒否する(assertActorMayChange)。
 */
class IntegrationScopeChangePolicy
{
    public function __construct(
        private readonly McpLinkScopePolicy $scopePolicy,
        private readonly ApplicationClientTrustPolicy $trustPolicy,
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

        // mcp_clientの拡大だけ、クライアントの要求範囲・更新系の信頼を検査する。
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
            $client = $clientId === null
                ? null
                : $this->trustPolicy->stateOf($clientId, $integration->redirectUris() ?? [], $integration->preRegistered() === true);
            if ($client !== null && $client->blocked) {
                $errors[] = 'ブロックされているOAuth2クライアントの連携は、許可する操作を広げられません。';
            } elseif ($writes !== [] && ! $this->clientMayGrantWrite($integration->clientType(), $client)) {
                $errors[] = '信頼していないOAuth2クライアントには更新系のスコープを許可できません: '.implode(', ', $writes);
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
     * 更新系のスコープを拡大できるクライアントか。個人トークンは常に可。mcp_clientは、OAuth2クライアントが信頼済みで、
     * ブロックされていない(`ApplicationClientState::mayGrantWrite`。許可の時点の判定と同じ`stateOf`)場合に可。
     * OAuth2クライアントを特定できない連携(`$client`がnull。旧い連携)は不可。
     */
    public function clientMayGrantWrite(string $clientType, ?ApplicationClientState $client): bool
    {
        if ($clientType !== IntegrationClientType::MCP_CLIENT) {
            return true;
        }

        return $client !== null && $client->mayGrantWrite();
    }
}
