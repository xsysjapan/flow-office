<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * application_integration.scopes_changed。連携の許可する操作(スコープ)の変更(docs/changesets/20261220-integration-scope-edit 決定2)。
 * IntegrationProjectorが`integration_scopes`を置き換え、トークンのabilitiesは同じ変更の中で更新する。
 */
class ApplicationIntegrationScopesChanged extends ShouldBeStored
{
    /**
     * @param  array<int, string>  $previousScopes
     * @param  array<int, string>  $scopes
     */
    public function __construct(
        public readonly array $previousScopes,
        public readonly array $scopes,
        public readonly string $changedByUserId,
        public readonly ?string $operationRoute = null,
    ) {}
}
