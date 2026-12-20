<?php

namespace App\Domain\Integration\Aggregates;

use App\Domain\Integration\Events\ApplicationIntegrationRegistered;
use App\Domain\Integration\Events\ApplicationIntegrationRevoked;
use App\Domain\Integration\Events\ApplicationIntegrationScopesChanged;
use App\Domain\Integration\Events\ApplicationIntegrationTokenReissued;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * application_integration集約。主キーがコマンド側生成のUUID(このAggregateRootのuuid =
 * application_integrations.id)のため、行の新規作成自体もIntegrationProjectorに委ねられる
 * (docs/29-event-sourcing-framework-migration.md参照)。
 */
class ApplicationIntegrationAggregate extends AggregateRoot
{
    private string $status = 'active';

    /** @var array<int, string> */
    private array $scopes = [];

    private ?string $ownerUserId = null;

    private ?string $clientType = null;

    /** MCP連携の署名のclient_id。旧イベント・個人トークンはnull。 */
    private ?string $clientId = null;

    /** MCP連携の署名のverified。旧イベント・個人トークンはnull。 */
    private ?bool $isClientVerified = null;

    /** MCP連携がクライアントの要求した範囲。旧イベント・個人トークンはnull。 */
    private ?array $claimScopes = null;

    public function status(): string
    {
        return $this->status;
    }

    /**
     * @return array<int, string>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    public function ownerUserId(): ?string
    {
        return $this->ownerUserId;
    }

    public function clientType(): ?string
    {
        return $this->clientType;
    }

    public function clientId(): ?string
    {
        return $this->clientId;
    }

    public function isClientVerified(): ?bool
    {
        return $this->isClientVerified;
    }

    /**
     * @return array<int, string>|null
     */
    public function claimScopes(): ?array
    {
        return $this->claimScopes;
    }

    /**
     * @param  array<int, string>  $scopes
     * @param  array<int, string>|null  $claimScopes
     */
    public function register(
        string $ownerType,
        string $ownerUserId,
        string $clientType,
        string $clientName,
        ?string $purpose,
        int $personalAccessTokenId,
        array $scopes,
        string $registeredByUserId,
        ?string $operationRoute = null,
        ?string $clientId = null,
        ?bool $isClientVerified = null,
        ?array $claimScopes = null,
    ): self {
        $this->recordThat(new ApplicationIntegrationRegistered(
            ownerType: $ownerType,
            ownerUserId: $ownerUserId,
            clientType: $clientType,
            clientName: $clientName,
            purpose: $purpose,
            personalAccessTokenId: $personalAccessTokenId,
            scopes: $scopes,
            registeredByUserId: $registeredByUserId,
            operationRoute: $operationRoute,
            clientId: $clientId,
            isClientVerified: $isClientVerified,
            claimScopes: $claimScopes,
        ));

        return $this;
    }

    /**
     * 許可する操作(スコープ)を変更する。`$scopes`は変更後の全体(正規化・検証は呼び出し側のHandlerで済ませる)。
     *
     * @param  array<int, string>  $scopes
     */
    public function changeScopes(array $scopes, string $changedByUserId, ?string $operationRoute = null): self
    {
        $this->recordThat(new ApplicationIntegrationScopesChanged(
            previousScopes: $this->scopes,
            scopes: $scopes,
            changedByUserId: $changedByUserId,
            operationRoute: $operationRoute,
        ));

        return $this;
    }

    public function reissueToken(int $personalAccessTokenId, string $reissuedByUserId): self
    {
        $this->recordThat(new ApplicationIntegrationTokenReissued(
            personalAccessTokenId: $personalAccessTokenId,
            reissuedByUserId: $reissuedByUserId,
        ));

        return $this;
    }

    public function revoke(string $revokedByUserId): self
    {
        $this->recordThat(new ApplicationIntegrationRevoked(
            revokedByUserId: $revokedByUserId,
        ));

        return $this;
    }

    protected function applyApplicationIntegrationRegistered(ApplicationIntegrationRegistered $event): void
    {
        $this->status = 'active';
        $this->scopes = $event->scopes;
        $this->ownerUserId = $event->ownerUserId;
        $this->clientType = $event->clientType;
        $this->clientId = $event->clientId;
        $this->isClientVerified = $event->isClientVerified;
        $this->claimScopes = $event->claimScopes;
    }

    protected function applyApplicationIntegrationScopesChanged(ApplicationIntegrationScopesChanged $event): void
    {
        $this->scopes = $event->scopes;
    }

    protected function applyApplicationIntegrationRevoked(ApplicationIntegrationRevoked $event): void
    {
        $this->status = 'revoked';
    }
}
