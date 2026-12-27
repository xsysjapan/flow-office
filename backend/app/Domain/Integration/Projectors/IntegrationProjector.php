<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Events\ApplicationIntegrationDisabled;
use App\Domain\Integration\Events\ApplicationIntegrationEnabled;
use App\Domain\Integration\Events\ApplicationIntegrationRegistered;
use App\Domain\Integration\Events\ApplicationIntegrationRevoked;
use App\Domain\Integration\Events\ApplicationIntegrationScopesChanged;
use App\Domain\Integration\Events\ApplicationIntegrationTokenReissued;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationScope;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * application_integration.* イベントから application_integrations / integration_scopes を
 * 作成・更新する。主キーがコマンド側生成のUUID(event->aggregateRootUuid())のため、行の
 * 新規作成自体もこのProjectorが担う(docs/29-event-sourcing-framework-migration.md参照)。
 */
class IntegrationProjector extends Projector
{
    public function onApplicationIntegrationRegistered(ApplicationIntegrationRegistered $event): void
    {
        $integration = ApplicationIntegration::query()->updateOrCreate(
            ['id' => $event->aggregateRootUuid()],
            [
                'owner_type' => $event->ownerType,
                'owner_user_id' => $event->ownerUserId,
                'client_type' => $event->clientType,
                'client_name' => $event->clientName,
                'purpose' => $event->purpose,
                'personal_access_token_id' => $event->personalAccessTokenId,
                'status' => 'active',
                'registered_by_user_id' => $event->registeredByUserId,
                'client_id' => $event->clientId,
                'is_client_verified' => $event->isClientVerified,
                'claim_scopes' => $event->claimScopes,
                'redirect_uris' => $event->redirectUris,
            ],
        );

        foreach ($event->scopes as $scope) {
            $integration->scopes()->create(['scope' => $scope]);
        }
    }

    /**
     * integration_scopesを置き換える(削除して作り直すため、何度処理しても同じ結果になる)。
     */
    public function onApplicationIntegrationScopesChanged(ApplicationIntegrationScopesChanged $event): void
    {
        $integration = ApplicationIntegration::query()->whereKey($event->aggregateRootUuid())->first();
        if ($integration === null) {
            return;
        }

        $integration->scopes()->delete();
        foreach ($event->scopes as $scope) {
            $integration->scopes()->create(['scope' => $scope]);
        }
    }

    public function onApplicationIntegrationTokenReissued(ApplicationIntegrationTokenReissued $event): void
    {
        ApplicationIntegration::query()
            ->whereKey($event->aggregateRootUuid())
            ->update(['personal_access_token_id' => $event->personalAccessTokenId]);
    }

    /**
     * 失効。失効時にトークンは削除されるため、`personal_access_token_id`もNULLにする(ライブでは外部キーの
     * nullOnDeleteでNULLになるが、そのイベントは残らないので、作り直しでもこのイベントから再現する)。
     */
    public function onApplicationIntegrationRevoked(ApplicationIntegrationRevoked $event): void
    {
        ApplicationIntegration::query()
            ->whereKey($event->aggregateRootUuid())
            ->update([
                'status' => 'revoked',
                'revoked_reason' => $event->reason,
                'personal_access_token_id' => null,
            ]);
    }

    /**
     * 無効化。`revoked_reason`は触らない(無効化は削除ではない)。
     */
    public function onApplicationIntegrationDisabled(ApplicationIntegrationDisabled $event): void
    {
        ApplicationIntegration::query()
            ->whereKey($event->aggregateRootUuid())
            ->update(['status' => 'disabled']);
    }

    /**
     * 有効化(無効化の取り消し)。`revoked_reason`は触らない。
     */
    public function onApplicationIntegrationEnabled(ApplicationIntegrationEnabled $event): void
    {
        ApplicationIntegration::query()
            ->whereKey($event->aggregateRootUuid())
            ->update(['status' => 'active']);
    }
}
