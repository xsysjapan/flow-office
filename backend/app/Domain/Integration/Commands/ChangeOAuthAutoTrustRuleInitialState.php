<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者が自動信頼ルールの初期設定(初期の信頼・初期のリフレッシュトークンの更新方式)を変える(権限`oauth_client.trust`)。nullの項目は変えない。
 * 以後そのURLで新しく記録されるOAuth2クライアントに効く(すでに記録されたクライアントには影響しない)。
 */
class ChangeOAuthAutoTrustRuleInitialState implements Command
{
    public function __construct(
        public readonly string $ruleId,
        public readonly ?bool $initialTrusted,
        public readonly ?string $initialRefreshTokenPolicy,
        public readonly string $changedByUserId,
    ) {}
}
