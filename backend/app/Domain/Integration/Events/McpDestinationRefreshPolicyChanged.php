<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_destination.refresh_policy_changed。認定済みの接続先のリフレッシュトークンの扱いを変えた(docs/changesets/20261227-trusted-destination 決定2)。
 * 変更は次の更新(`/access/me`の導出)から効く。
 */
class McpDestinationRefreshPolicyChanged extends ShouldBeStored
{
    public function __construct(
        public readonly string $destinationId,
        public readonly string $redirectUri,
        public readonly string $label,
        public readonly string $previousRefreshTokenPolicy,
        public readonly string $refreshTokenPolicy,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
    ) {}
}
