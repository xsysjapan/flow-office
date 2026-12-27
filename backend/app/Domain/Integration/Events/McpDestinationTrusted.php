<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_destination.trusted。管理者が接続先(リダイレクトURI)を組織として認定した(docs/changesets/20261227-trusted-destination 決定2)。
 * 集約の単位は接続先のキー(aggregateRootUuid()= destinationId)。McpDestinationTrustProjectorが`mcp_trusted_destinations`へ書く。
 */
class McpDestinationTrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $destinationId,
        public readonly string $redirectUri,
        public readonly string $label,
        public readonly string $refreshTokenPolicy,
        public readonly string $trustedByUserId,
        public readonly string $trustedByUserName,
    ) {}
}
