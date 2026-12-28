<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者が自動信頼ルールを削除する(権限`oauth_client.trust`)。すでに記録されたOAuth2クライアントには影響しない。
 */
class DeleteOAuthAutoTrustRule implements Command
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $deletedByUserId,
    ) {}
}
