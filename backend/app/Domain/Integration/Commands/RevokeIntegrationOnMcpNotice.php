<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * mcpからの失効通知(`POST /integrations/mcp-link/revoke`)を連携の停止へ変える。
 *
 * `reason`は通知の値(`token_revoked`・`replaced`。Controllerで検証済み)。`ownerEmail`は照合だけに使い、
 * ログ・イベントには出さない。`replacedBy`は`replaced`のときだけ使う(新しい連携のID)。
 */
class RevokeIntegrationOnMcpNotice implements Command
{
    public function __construct(
        public readonly string $integrationId,
        public readonly string $reason,
        public readonly string $ownerEmail,
        public readonly ?string $replacedBy = null,
    ) {}
}
