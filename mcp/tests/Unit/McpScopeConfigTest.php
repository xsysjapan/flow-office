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

    /** 変更セット 20261224-punch-time-specified・20261224-mcp-leave-requests・20261224-mcp-approvals で追加・変更した許可項目の表示名(backend の McpLinkScopePolicy と一字一句一致)。 */
    public function test_the_punch_leave_and_approval_scopes_have_the_agreed_labels(): void
    {
        $scopes = config('mcp.scopes');

        $this->assertSame('自分の打刻を訂正・削除する', $scopes['attendance:self:punch_correct'] ?? null);
        $this->assertSame('自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する', $scopes['leave:self:create'] ?? null);
        $this->assertSame('自分が承認者の申請を閲覧する', $scopes['approvals:self:read'] ?? null);
        $this->assertSame('自分が承認者の申請を承認・差戻し・却下する', $scopes['approvals:self:decide'] ?? null);
    }
}
