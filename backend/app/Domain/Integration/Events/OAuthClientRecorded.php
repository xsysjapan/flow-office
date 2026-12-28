<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.recorded。DCRのOAuth2クライアントを、backendが初めて知った事実と初期状態(docs/changesets/20261227-oauth-client-trust 仕様確定事項A.2)。
 * 集約の単位はmcpが発番した`client_id`(aggregateRootUuid())。初期の信頼・根拠・リフレッシュトークンの更新方式は、記録の時点の自動信頼ルールの評価結果
 * (`AutoTrustRulePolicy::initialStateFor`)。`ruleIds`・`ruleSnapshots`は評価に使ったルール(キー・URLと名前の写し。ルールを後から
 * 削除・変更しても「信頼の根拠」を表示できる)。事前登録のクライアントは`trustBasis=pre_registered`で、ルールは使わない。
 */
class OAuthClientRecorded extends ShouldBeStored
{
    /**
     * @param  array<int, string>  $redirectUris
     * @param  array<int, string>  $ruleIds
     * @param  array<int, array{redirect_url: string, label: string}>  $ruleSnapshots
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $trusted,
        public readonly string $trustBasis,
        public readonly array $ruleIds,
        public readonly array $ruleSnapshots,
        public readonly string $refreshTokenPolicy,
    ) {}
}
