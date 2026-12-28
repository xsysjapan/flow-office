<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 管理者がOAuth2クライアントを削除する。mcp側のトークン・クライアントを消し、backendの連携を削除する
 * (連鎖はReactor。`RevokeIntegrationsOnOAuthClientDeletedReactor`)。冪等(存在しなくても成功)。
 */
class DeleteOAuthClient implements Command
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $deletedByUserId,
    ) {}
}
