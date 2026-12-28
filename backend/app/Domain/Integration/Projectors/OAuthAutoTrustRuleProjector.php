<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Events\OAuthAutoTrustRuleDeleted;
use App\Domain\Integration\Events\OAuthAutoTrustRuleInitialStateChanged;
use App\Domain\Integration\Events\OAuthAutoTrustRuleRegistered;
use App\Models\OAuthAutoTrustRule;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * oauth_auto_trust_rule.registered / initial_state_changed / deleted から`oauth_auto_trust_rules`(自動信頼ルールの一覧)を作る。
 * 行のキーはルールのキー(rule_id)。日時の列はイベントの発生日時(再生しても同じ値になる)。
 * 削除は行を消す(同じURLの再登録は行を作り直す)。初期設定の変更は行の列だけを変える(行が無ければ何もしない)。
 */
class OAuthAutoTrustRuleProjector extends Projector
{
    public function onOAuthAutoTrustRuleRegistered(OAuthAutoTrustRuleRegistered $event): void
    {
        OAuthAutoTrustRule::query()->updateOrCreate(
            ['rule_id' => $event->ruleId],
            [
                'redirect_url' => $event->redirectUrl,
                'label' => $event->label,
                'initial_trusted' => $event->initialTrusted,
                'initial_refresh_token_policy' => $event->initialRefreshTokenPolicy,
                'source' => $event->source,
                'created_by_user_id' => $event->createdByUserId,
                'created_by_user_name' => $event->createdByUserName,
                'first_client_id' => $event->firstClientId,
                'created_at' => $event->createdAt(),
                'initial_state_changed_by_user_id' => null,
                'initial_state_changed_by_user_name' => null,
                'initial_state_changed_at' => null,
            ],
        );
    }

    public function onOAuthAutoTrustRuleInitialStateChanged(OAuthAutoTrustRuleInitialStateChanged $event): void
    {
        OAuthAutoTrustRule::query()->whereKey($event->ruleId)->update([
            'initial_trusted' => $event->initialTrusted,
            'initial_refresh_token_policy' => $event->initialRefreshTokenPolicy,
            'initial_state_changed_by_user_id' => $event->changedByUserId,
            'initial_state_changed_by_user_name' => $event->changedByUserName,
            'initial_state_changed_at' => $event->createdAt(),
        ]);
    }

    public function onOAuthAutoTrustRuleDeleted(OAuthAutoTrustRuleDeleted $event): void
    {
        OAuthAutoTrustRule::query()->whereKey($event->ruleId)->delete();
    }
}
