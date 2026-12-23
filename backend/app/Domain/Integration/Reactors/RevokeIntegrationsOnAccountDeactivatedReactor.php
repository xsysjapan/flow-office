<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Domain\UserManagement\Events\ExternalHrImportApplied;
use App\Domain\UserManagement\Events\UserProfileUpdated;
use App\Models\ApplicationIntegration;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 利用者が退職・無効化されたら(`account_status`が active・leave 以外になったら)、その利用者の未削除の連携
 * (有効・無効化中のどちらも。client_typeを問わない)を全て停止する(原則15。同期・1トランザクション)。
 *
 * - 判定は、イベントが`account_status`を許容外の値へ設定したかだけで行う(遷移は見ない)。`UserProfileUpdated.after`・
 *   `ExternalHrImportApplied.rows[].changes`は変更されたキーだけを持つ。
 * - 自文脈の`application_integrations`だけを読む(User文脈のテーブルは読まない)。対象は`status != 'revoked'`(有効・無効化中)の行だけなので、
 *   既に停止済みの連携には何もしない(冪等)。無効化中の連携も、退職後に残さないため停止する(changeset 20261224 決定10)。
 * - 例外を投げない: 対象の条件を満たす行だけを`RevokeIntegration`へ渡す。`RevokeIntegrationHandler`は読んだ行に対して
 *   動くため、`findOrFail`で失敗することはない。
 * - 復帰(active・leaveへの変更)では連携を復活させない(再接続が必要。決定2)。
 */
class RevokeIntegrationsOnAccountDeactivatedReactor extends Reactor
{
    /** 利用者が利用できる状態(この値以外は連携を停止する)。 */
    private const ACTIVE_ACCOUNT_STATUSES = ['active', 'leave'];

    public function __construct(private readonly CommandBus $commandBus) {}

    public function onUserProfileUpdated(UserProfileUpdated $event): void
    {
        if (! array_key_exists('account_status', $event->after) || self::isActiveAccountStatus($event->after['account_status'])) {
            return;
        }

        $this->revokeActiveIntegrations($event->aggregateRootUuid(), $event->changedByUserId);
    }

    public function onExternalHrImportApplied(ExternalHrImportApplied $event): void
    {
        foreach ($event->rows as $row) {
            $changes = $row['changes'] ?? [];
            if (! array_key_exists('account_status', $changes) || self::isActiveAccountStatus($changes['account_status'])) {
                continue;
            }

            $this->revokeActiveIntegrations((string) $row['user_id'], $event->actorUserId);
        }
    }

    private static function isActiveAccountStatus(mixed $status): bool
    {
        return in_array($status, self::ACTIVE_ACCOUNT_STATUSES, true);
    }

    /**
     * 利用者の未削除(`status != 'revoked'`)の連携を全て停止する。`revokedByUserId`は起点の操作者(無ければ連携の持ち主)。
     */
    private function revokeActiveIntegrations(string $userId, ?string $actorUserId): void
    {
        $integrations = ApplicationIntegration::query()
            ->where('owner_user_id', $userId)
            ->where('status', '!=', 'revoked')
            ->orderBy('id')
            ->get();

        foreach ($integrations as $integration) {
            $this->commandBus->dispatch(new RevokeIntegration(
                integrationId: $integration->id,
                revokedByUserId: $actorUserId ?? $integration->owner_user_id,
                reason: IntegrationRevocationReason::ACCOUNT_INACTIVE,
            ));
        }
    }
}
