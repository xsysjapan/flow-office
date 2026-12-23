<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者がOAuth2クライアントを削除する。mcp側のトークン・クライアントを消し、backendの連携を削除し、認定を解除する
 * (連鎖はReactor。`RevokeIntegrationsAndUntrustOnMcpClientDeletedReactor`)。冪等(存在しなくても成功)。
 */
class DeleteMcpClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $deletedByUserId,
    ) {}
}
