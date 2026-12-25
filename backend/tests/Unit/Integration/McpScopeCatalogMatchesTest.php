<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Models\IntegrationScopeType;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * mcp/config/mcp.php の許可項目(scopes)とbackendの連携スコープ一覧が一致することを確かめる。
 * スコープを足したのにmcp側の登録を忘れると、AIアプリが要求できない(許可画面にも出ない)。
 *
 * スコープの表示名は3か所(backend `McpLinkScopePolicy::LABELS`・mcp `config/mcp.php`・
 * frontend `pages/integrations/integrationScopes.ts` の SELECTABLE_SCOPES と SCOPE_LABELS の profile)で
 * 一字一句同じにする。正は docs/changesets/20261221-ui-polish-wizard-warnings-labels/spec.md §1.3 の統一表
 * (下の UNIFIED_LABELS)。mcpとfrontendはファイルとして読んで突き合わせる。
 */
class McpScopeCatalogMatchesTest extends TestCase
{
    /** 統一表(spec §1.3)。表示名の正。「(必須・外せません)」等の付記は含めない(必須は別の属性で表す)。 */
    private const UNIFIED_LABELS = [
        'profile:self:read' => '自分のプロフィールを閲覧する',
        'attendance:self:read' => '自分の勤怠を閲覧する',
        'attendance:self:clock' => '自分の打刻を行う',
        'attendance:self:draft' => '自分の月次勤怠下書きを作成・編集する',
        'attendance:self:update' => '自分の日次勤怠を編集する',
        'attendance:self:validate' => '自分の月次勤怠下書きを検証する',
        'attendance:self:submit' => '自分の月次勤怠を提出する',
        'leave:self:read' => '自分の休暇(有給・特別休暇・代休)を閲覧する',
        'leave:self:create' => '自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する',
        'attendance:self:punch_correct' => '自分の打刻を訂正・削除する',
        'approvals:self:read' => '自分が承認者の申請を閲覧する',
        'approvals:self:decide' => '自分が承認者の申請を承認・差戻し・却下する',
        'schedule:self:read' => '自分の勤務予定を閲覧する',
        'approver:search' => '承認者候補(氏名・所属)を検索する',
        'report:self:import' => '作業報告書を取り込む',
        'notifications:self:read' => '自分の通知を閲覧する',
        'tasks:self:read' => '自分の申請・タスクを閲覧する',
    ];

    private const MCP_CONFIG = '../mcp/config/mcp.php';

    private const FRONTEND_SCOPES = '../frontend/src/pages/integrations/integrationScopes.ts';

    public function test_the_mcp_scope_keys_match_the_backend_catalog(): void
    {
        $this->assertFileExists(base_path(self::MCP_CONFIG));
        $mcp = array_keys((require base_path(self::MCP_CONFIG))['scopes']);
        $backend = IntegrationScopeType::values();

        sort($mcp);
        sort($backend);
        $this->assertSame($backend, $mcp);
    }

    public function test_the_unified_table_covers_exactly_the_backend_catalog(): void
    {
        $table = array_keys(self::UNIFIED_LABELS);
        $backend = IntegrationScopeType::values();

        sort($table);
        sort($backend);
        $this->assertSame($backend, $table);
    }

    public function test_the_backend_labels_match_the_unified_table(): void
    {
        $backend = (new ReflectionClassConstant(McpLinkScopePolicy::class, 'LABELS'))->getValue();

        $this->assertSame($this->sorted(self::UNIFIED_LABELS), $this->sorted($backend));
    }

    public function test_the_mcp_config_labels_match_the_unified_table(): void
    {
        $this->assertFileExists(base_path(self::MCP_CONFIG));
        $mcp = (require base_path(self::MCP_CONFIG))['scopes'];

        $this->assertSame($this->sorted(self::UNIFIED_LABELS), $this->sorted($mcp));
    }

    public function test_the_frontend_labels_match_the_unified_table(): void
    {
        $this->assertFileExists(base_path(self::FRONTEND_SCOPES));
        $source = file_get_contents(base_path(self::FRONTEND_SCOPES));

        // SELECTABLE_SCOPES の `{ value: '...', label: '...' }` と、SCOPE_LABELS の profile の行を抜く。
        $this->assertSame(1, preg_match("/'profile:self:read':\\s*'([^']+)'/u", $source, $profile), 'SCOPE_LABELSのprofileが見つからない');
        preg_match_all("/value:\\s*'([^']+)',\\s*label:\\s*'([^']+)'/u", $source, $selectable, PREG_SET_ORDER);

        $frontend = ['profile:self:read' => $profile[1]];
        foreach ($selectable as $match) {
            $frontend[$match[1]] = $match[2];
        }

        $this->assertCount(count(self::UNIFIED_LABELS), $frontend, 'フロントの項目数が統一表と異なる(重複・欠落の確認)');
        $this->assertSame($this->sorted(self::UNIFIED_LABELS), $this->sorted($frontend));
    }

    public function test_the_backend_mcp_and_frontend_labels_are_identical_to_each_other(): void
    {
        $backend = $this->sorted((new ReflectionClassConstant(McpLinkScopePolicy::class, 'LABELS'))->getValue());
        $mcp = $this->sorted((require base_path(self::MCP_CONFIG))['scopes']);

        $this->assertSame($backend, $mcp);
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private function sorted(array $labels): array
    {
        ksort($labels);

        return $labels;
    }
}
