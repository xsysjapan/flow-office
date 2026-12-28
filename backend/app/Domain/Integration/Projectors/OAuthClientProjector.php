<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Events\OAuthClientBlocked;
use App\Domain\Integration\Events\OAuthClientDeleted;
use App\Domain\Integration\Events\OAuthClientRecorded;
use App\Domain\Integration\Events\OAuthClientRefreshPolicyChanged;
use App\Domain\Integration\Events\OAuthClientRegistered;
use App\Domain\Integration\Events\OAuthClientTrusted;
use App\Domain\Integration\Events\OAuthClientUnblocked;
use App\Domain\Integration\Events\OAuthClientUntrusted;
use App\Domain\Integration\Events\OAuthClientUpdated;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use App\Models\OAuthClientState;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * oauth_client.* から`oauth_client_states`(OAuth2クライアントの状態)を作る。行のキーは`client_id`。
 * 日時の列はイベントの発生日時(`createdAt()`。再生しても同じ値になる)。削除は行を消す。
 * 変更系(信頼・ブロック等)は行の列だけを変える(行が無ければ何もしない。記録・登録のイベントが先に行を作る)。
 */
class OAuthClientProjector extends Projector
{
    public function onOAuthClientRecorded(OAuthClientRecorded $event): void
    {
        OAuthClientState::query()->updateOrCreate(
            ['client_id' => $event->clientId],
            [
                'client_name' => $event->clientName,
                'redirect_uris' => $event->redirectUris,
                'trusted' => $event->trusted,
                'trust_basis' => $event->trustBasis,
                'rule_snapshots' => $event->ruleSnapshots,
                'blocked' => false,
                'refresh_token_policy' => $event->refreshTokenPolicy,
                'is_confidential' => null,
                'recorded_at' => $event->createdAt(),
                'trusted_changed_by_user_id' => null,
                'trusted_changed_by_user_name' => null,
                'trusted_changed_at' => $event->trusted ? $event->createdAt() : null,
                'blocked_changed_by_user_id' => null,
                'blocked_changed_by_user_name' => null,
                'blocked_changed_at' => null,
            ],
        );
    }

    public function onOAuthClientRegistered(OAuthClientRegistered $event): void
    {
        OAuthClientState::query()->updateOrCreate(
            ['client_id' => $event->clientId],
            [
                'client_name' => $event->clientName,
                'redirect_uris' => $event->redirectUris,
                'trusted' => $event->trusted,
                'trust_basis' => $event->trusted ? OAuthClientTrustBasis::ADMIN_REGISTERED : OAuthClientTrustBasis::NONE,
                'rule_snapshots' => [],
                'blocked' => false,
                'refresh_token_policy' => $event->refreshTokenPolicy,
                'is_confidential' => $event->isConfidential,
                'registered_by_user_id' => $event->registeredByUserId,
                'recorded_at' => $event->createdAt(),
                'trusted_changed_by_user_id' => $event->trusted ? $event->registeredByUserId : null,
                'trusted_changed_by_user_name' => $event->trusted ? $event->registeredByUserName : null,
                'trusted_changed_at' => $event->trusted ? $event->createdAt() : null,
                'blocked_changed_by_user_id' => null,
                'blocked_changed_by_user_name' => null,
                'blocked_changed_at' => null,
            ],
        );
    }

    public function onOAuthClientUpdated(OAuthClientUpdated $event): void
    {
        OAuthClientState::query()->whereKey($event->clientId)->update([
            'client_name' => $event->clientName,
            'redirect_uris' => json_encode($event->redirectUris),
        ]);
    }

    public function onOAuthClientDeleted(OAuthClientDeleted $event): void
    {
        OAuthClientState::query()->whereKey($event->clientId)->delete();
    }

    public function onOAuthClientTrusted(OAuthClientTrusted $event): void
    {
        $this->changeTrust($event->clientId, true, $event->trustBasis, $event->changedByUserId, $event->changedByUserName, $event);
    }

    public function onOAuthClientUntrusted(OAuthClientUntrusted $event): void
    {
        $this->changeTrust($event->clientId, false, $event->trustBasis, $event->changedByUserId, $event->changedByUserName, $event);
    }

    public function onOAuthClientBlocked(OAuthClientBlocked $event): void
    {
        $this->changeBlock($event->clientId, true, $event->changedByUserId, $event->changedByUserName, $event);
    }

    public function onOAuthClientUnblocked(OAuthClientUnblocked $event): void
    {
        $this->changeBlock($event->clientId, false, $event->changedByUserId, $event->changedByUserName, $event);
    }

    public function onOAuthClientRefreshPolicyChanged(OAuthClientRefreshPolicyChanged $event): void
    {
        OAuthClientState::query()->whereKey($event->clientId)->update(['refresh_token_policy' => $event->refreshTokenPolicy]);
    }

    private function changeTrust(string $clientId, bool $trusted, string $basis, string $byId, string $byName, object $event): void
    {
        OAuthClientState::query()->whereKey($clientId)->update([
            'trusted' => $trusted,
            'trust_basis' => $basis,
            'trusted_changed_by_user_id' => $byId,
            'trusted_changed_by_user_name' => $byName,
            'trusted_changed_at' => $event->createdAt(),
        ]);
    }

    private function changeBlock(string $clientId, bool $blocked, string $byId, string $byName, object $event): void
    {
        OAuthClientState::query()->whereKey($clientId)->update([
            'blocked' => $blocked,
            'blocked_changed_by_user_id' => $byId,
            'blocked_changed_by_user_name' => $byName,
            'blocked_changed_at' => $event->createdAt(),
        ]);
    }
}
