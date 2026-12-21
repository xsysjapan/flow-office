<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Models\IntegrationScopeType;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * mcp/config/mcp.php の許可項目(scopes)とbackendの連携スコープ一覧が一致することを確かめる。
 * スコープを足したのにmcp側の登録を忘れると、AIアプリが要求できない(許可画面にも出ない)。
 * 新しい読み取りスコープ2つは、ラベル文言もmcp・backendで同じ文字列にする(根拠: spec.md §4.1・§4.2)。
 * 既存スコープの文言は両者で異なるため、ここでは比べない(キーの一致のみ)。
 */
class McpScopeCatalogMatchesTest extends TestCase
{
    public function test_the_mcp_scope_keys_match_the_backend_catalog(): void
    {
        $this->assertFileExists(base_path('../mcp/config/mcp.php'));
        $mcp = array_keys((require base_path('../mcp/config/mcp.php'))['scopes']);
        $backend = IntegrationScopeType::values();

        sort($mcp);
        sort($backend);
        $this->assertSame($backend, $mcp);
    }

    public function test_the_new_read_scopes_have_the_same_label_in_mcp_and_backend(): void
    {
        $mcp = (require base_path('../mcp/config/mcp.php'))['scopes'];
        $backend = (new ReflectionClassConstant(McpLinkScopePolicy::class, 'LABELS'))->getValue();

        foreach ([IntegrationScopeType::NOTIFICATIONS_SELF_READ, IntegrationScopeType::TASKS_SELF_READ] as $scope) {
            $this->assertSame($backend[$scope], $mcp[$scope], "{$scope} のラベルがmcpとbackendで異なる");
        }
    }
}
