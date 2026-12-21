<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 連携の許可する操作(スコープ)を変更する(docs/25-usecases-integrations-mcp.md UC-I002)。
 * 変更後の全体の集合を渡す(差分ではない)。
 */
class ChangeIntegrationScopes implements Command
{
    /**
     * @param  array<int, string>  $scopes
     */
    public function __construct(
        public readonly string $integrationId,
        public readonly array $scopes,
        public readonly string $changedByUserId,
        /** 操作経路(手動変更はnull。Registeredと同じ扱い)。 */
        public readonly ?string $operationRoute = null,
    ) {}
}
