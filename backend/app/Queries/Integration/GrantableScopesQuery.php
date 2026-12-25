<?php

namespace App\Queries\Integration;

use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Models\IntegrationScopeType;
use App\Models\User;

/**
 * 利用者が個人トークンに付与できるスコープの一覧(カタログの全スコープのうち、本人のFeature・Permissionを満たすもの)。
 * 判定は発行・拡大の拒否と同じ `McpLinkScopePolicy::accessViolations` を使う(判定を複製しない)。
 * 画面の「連携を始める」「許可する操作の変更」で、付与できないスコープを表示しないために使う。副作用なし。
 */
final class GrantableScopesQuery
{
    public function __construct(private readonly McpLinkScopePolicy $scopePolicy) {}

    /**
     * @return list<string>
     */
    public function forUser(User $user): array
    {
        return array_values(array_filter(
            IntegrationScopeType::values(),
            fn (string $scope) => $this->scopePolicy->accessViolations($user, [$scope]) === [],
        ));
    }
}
