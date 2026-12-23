<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I003: 連携を停止・削除する。`reason`は`IntegrationRevocationReason`の許可値(必須。付与漏れをコンパイル時に検出する)。
 */
class RevokeIntegration implements Command
{
    public function __construct(
        public readonly string $integrationId,
        public readonly string $revokedByUserId,
        public readonly string $reason,
    ) {}
}
