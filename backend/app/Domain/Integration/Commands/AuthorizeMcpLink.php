<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I004: AIクライアントのMCP連携を、SSOログイン済みの本人の承認で成立させる
 * (承認ページからの入口。docs/25-usecases-integrations-mcp.md)。
 */
class AuthorizeMcpLink implements Command
{
    /**
     * @param  array<int, string>  $scopes
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $request,
        public readonly array $scopes,
    ) {}
}
