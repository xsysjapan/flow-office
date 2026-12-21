<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * config/mcp.php の許可項目(scopes)に新しい読み取りスコープが登録され、ラベルがbackendと同じ文字列であることを確かめる。
 * backendとの全キー一致は backend/tests/Unit/Integration/McpScopeCatalogMatchesTest.php で確かめる。
 * 根拠: docs/changesets/20261221-my-overview-and-leave-coverage/spec.md §4.1・§4.2。
 */
class McpScopeConfigTest extends TestCase
{
    public function test_the_new_read_scopes_are_listed_with_the_agreed_labels(): void
    {
        $scopes = config('mcp.scopes');

        $this->assertSame('自分の通知を閲覧する', $scopes['notifications:self:read'] ?? null);
        $this->assertSame('自分の申請・タスクを閲覧する', $scopes['tasks:self:read'] ?? null);
    }
}
