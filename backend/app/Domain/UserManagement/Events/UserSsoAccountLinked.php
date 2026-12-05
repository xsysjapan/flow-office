<?php

namespace App\Domain\UserManagement\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * user.sso_account_linked (UC-004: ローカルユーザーがMicrosoft 365アカウントと連携する)
 */
class UserSsoAccountLinked extends ShouldBeStored
{
    public function __construct(
        public readonly string $entraUserId,
        /** Entra IDのテナントID(記録時のsystem_settings.m365_tenant_id)。旧イベントはキーが無くnull(リリース移行で補正済みで、今は新しく生まれない。Projectorは設定値を読まず、そのまま使う)。 */
        public readonly ?string $externalTenantId = null,
    ) {}
}
