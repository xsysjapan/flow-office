<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_client.untrusted。管理者が認定を解除した(docs/25 UC-I005)。
 * 解除の操作主体は`untrustedByUserId`(認定時の`trustedByUserId`とは別の項目)。
 * 解除済みでも既存の連携は残る(解除は新しい許可の判定にのみ効く。docs/changesets/20261220-trusted-mcp-clients 決定3)。
 */
class McpClientUntrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $redirectHost,
        public readonly string $untrustedByUserId,
        public readonly string $untrustedByUserName,
    ) {}
}
