<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Commands\RevokeIntegrationOnMcpNotice;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Domain\UserManagement\Queries\UserEmailQuery;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;

/**
 * mcpからの失効通知を、該当する連携の停止へ変える(changesets/20261223-integration-revocation-sync 決定4'・5')。
 *
 * 停止するのは次をすべて満たすときだけ。満たさなければ何もしない(存在しない・失効済み・別の持ち主・メール不一致などは
 * 呼び出し側に区別して返さない。通知の応答は常に正常)。
 * (a) 連携が存在する (b) `mcp_client` (c) 削除済みでない(有効・無効化中) (d) 持ち主のメールが`ownerEmail`と大文字小文字を無視して一致する。
 * `replaced`はさらに、`replacedBy`の連携が存在し、同じ持ち主かつ`mcp_client`のときだけ停止する。
 *
 * 通知の`reason`は保存せず、`token_revoked`→`mcp_token_revoked`、`replaced`→`replaced`へ写像する。
 *
 * @implements CommandHandler<RevokeIntegrationOnMcpNotice>
 */
class RevokeIntegrationOnMcpNoticeHandler implements CommandHandler
{
    public function __construct(
        private readonly RevokeIntegrationHandler $revokeHandler,
        private readonly UserEmailQuery $emails,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof RevokeIntegrationOnMcpNotice);

        $integration = ApplicationIntegration::query()->find($command->integrationId);
        if ($integration === null || ! $this->isStoppable($integration, $command)) {
            return null;
        }

        $this->revokeHandler->handle(new RevokeIntegration(
            integrationId: $integration->id,
            revokedByUserId: $integration->owner_user_id,
            reason: $command->reason === 'replaced'
                ? IntegrationRevocationReason::REPLACED
                : IntegrationRevocationReason::MCP_TOKEN_REVOKED,
        ));

        return null;
    }

    private function isStoppable(ApplicationIntegration $integration, RevokeIntegrationOnMcpNotice $command): bool
    {
        // 無効化中の連携にも通知は効く(changeset 20261224 決定6・7。削除済みだけを対象外にする)。
        if ($integration->client_type !== IntegrationClientType::MCP_CLIENT || $integration->status === 'revoked') {
            return false;
        }

        if (! $this->ownerEmailMatches($integration->owner_user_id, $command->ownerEmail)) {
            return false;
        }

        if ($command->reason !== 'replaced') {
            return true;
        }

        if ($command->replacedBy === null) {
            return false;
        }

        $replacement = ApplicationIntegration::query()->find($command->replacedBy);

        return $replacement !== null
            && $replacement->id !== $integration->id
            && $replacement->owner_user_id === $integration->owner_user_id
            && $replacement->client_type === IntegrationClientType::MCP_CLIENT;
    }

    private function ownerEmailMatches(string $ownerUserId, string $ownerEmail): bool
    {
        $email = $this->emails->emailOf($ownerUserId);

        return $email !== null && mb_strtolower($email) === mb_strtolower($ownerEmail);
    }
}
