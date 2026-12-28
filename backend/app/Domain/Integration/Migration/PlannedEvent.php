<?php

namespace App\Domain\Integration\Migration;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 移行(`OAuthClientTrustMigrator`)で`stored_events`に新しく入れる1件。
 * 並びは(`sortId`, `order`)の昇順(`sortId`は元になった旧イベントの`stored_events.id`)。`createdAt`・`metaCreatedAt`は元の旧イベントの値を引き継ぐ。
 */
final class PlannedEvent
{
    public function __construct(
        public readonly int $sortId,
        public readonly int $order,
        public readonly string $aggregateUuid,
        public readonly ShouldBeStored $event,
        public readonly string $createdAt,
        public readonly string $metaCreatedAt,
    ) {}
}
