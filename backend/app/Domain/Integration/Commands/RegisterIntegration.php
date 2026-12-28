<?php

namespace App\Domain\Integration\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-I001: 個人API・MCP連携を登録する(docs/25-usecases-integrations-mcp.md)。
 */
class RegisterIntegration implements Command
{
    /**
     * @param  array<int, string>  $scopes
     */
    public function __construct(
        public readonly string $ownerUserId,
        public readonly string $clientType,
        public readonly string $clientName,
        public readonly ?string $purpose,
        public readonly array $scopes,
        public readonly string $registeredByUserId,
        /** 操作経路(例: `mcp`。承認ページ経由のMCP連携)。手動登録はnull。 */
        public readonly ?string $operationRoute = null,
        /** MCP連携のみ。個人トークンはnull。 */
        public readonly ?string $clientId = null,
        /** MCP連携の署名のverified=事前登録のクライアントか。個人トークンはnull。 */
        public readonly ?bool $preRegistered = null,
        /** @var array<int, string>|null */
        public readonly ?array $claimScopes = null,
        /** MCP連携の署名のredirect_uris(OAuth2クライアントの初回の記録の入力)。個人トークンはnull。 @var array<int, string>|null */
        public readonly ?array $redirectUris = null,
    ) {}
}
