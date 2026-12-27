<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_destination.untrusted。管理者が接続先の認定を解除した(docs/changesets/20261227-trusted-destination 決定2)。
 * 解除しても既存の連携は止まらない(次の更新から、この接続先による扱いが無くなる)。
 */
class McpDestinationUntrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $destinationId,
        public readonly string $redirectUri,
        public readonly string $label,
        public readonly string $untrustedByUserId,
        public readonly string $untrustedByUserName,
    ) {}
}
