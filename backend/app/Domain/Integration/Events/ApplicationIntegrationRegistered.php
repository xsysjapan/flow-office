<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * application_integration.registered。IntegrationProjectorが集約UUID(aggregateRootUuid())を
 * キーにapplication_integrationsの行を新規作成する(docs/29-event-sourcing-framework-migration.md)。
 */
class ApplicationIntegrationRegistered extends ShouldBeStored
{
    /**
     * @param  array<int, string>  $scopes
     */
    public function __construct(
        public readonly string $ownerType,
        public readonly string $ownerUserId,
        public readonly string $clientType,
        public readonly string $clientName,
        public readonly ?string $purpose,
        public readonly int $personalAccessTokenId,
        public readonly array $scopes,
        public readonly string $registeredByUserId,
        public readonly ?string $operationRoute = null,
        /** MCP連携の署名のclient_id。個人トークン・旧イベントはnull(docs/changesets/20261220-integration-scope-edit 決定8)。 */
        public readonly ?string $clientId = null,
        /** MCP連携の署名のverified(登録時点のmcpの印)。 */
        public readonly ?bool $isClientVerified = null,
        /**
         * MCP連携がクライアントの要求した範囲(claims.scopes)。null=旧イベント・個人トークン。
         *
         * @var array<int, string>|null
         */
        public readonly ?array $claimScopes = null,
        /**
         * MCP連携の署名のリダイレクトURI(redirect_uris)。個人トークン・旧イベントはnull(接続先の記録なし)。
         *
         * @var array<int, string>|null
         */
        public readonly ?array $redirectUris = null,
    ) {}
}
