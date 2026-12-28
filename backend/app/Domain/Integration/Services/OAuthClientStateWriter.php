<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Support\OAuthClientContext;

/**
 * OAuth2クライアントの状態を変える書き込み(信頼・解除・ブロック・リフレッシュトークンの更新方式)。未記録のクライアントは、先に自動信頼ルールの評価結果で
 * 記録(`oauth_client.recorded`)してから操作する(記録と操作を1回の保存にする)。同時の要求の版の衝突は`AggregateWriter`が再取得する。
 */
class OAuthClientStateWriter
{
    public function __construct(
        private readonly AggregateWriter $writer,
        private readonly AutoTrustRulePolicy $rules,
    ) {}

    /**
     * @param  callable(OAuthClientAggregate): mixed  $mutate  記録済みの集約に対する操作
     */
    public function apply(string $clientId, OAuthClientContext $context, callable $mutate): OAuthClientAggregate
    {
        return $this->writer->apply(OAuthClientAggregate::class, $clientId, function (OAuthClientAggregate $aggregate) use ($context, $mutate) {
            $this->ensureRecorded($aggregate, $context);
            $mutate($aggregate);
        });
    }

    /**
     * 未記録なら、記録時点のルールの評価結果で記録する。記録済みなら何もしない。削除済みは DomainRuleException。
     */
    public function ensureRecorded(OAuthClientAggregate $aggregate, OAuthClientContext $context): void
    {
        if ($aggregate->isRecorded()) {
            return;
        }

        $initial = $this->rules->initialStateFor($context->redirectUris, $context->preRegistered);

        $aggregate->record(
            clientName: $context->clientName,
            redirectUris: $context->redirectUris,
            trusted: $initial->trusted,
            trustBasis: $initial->trustBasis,
            ruleIds: $initial->ruleIds,
            ruleSnapshots: $initial->ruleSnapshots,
            refreshTokenPolicy: $initial->refreshTokenPolicy,
        );
    }
}
