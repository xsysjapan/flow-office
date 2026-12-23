<?php

namespace Tests\Scenario;

use App\Models\McpAuditLog;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use App\Models\MonthlyDraftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * S3 承認者選びの難所。候補が無い・権限の無い承認者・承認不要の月・検索権限の無い連携・自己承認。
 */
class ApproverSelectionScenarioTest extends TestCase
{
    use CallsMcpTools, DrivesOAuthFlow, FakesContractBackend, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    /** 承認を実行する権限が無い社員(backendが422で拒否する)。 */
    private const UNPERMITTED = '0190a1b2-0000-7000-8000-000000000009';

    private const HINT = '承認者は`list_approver_candidates`で調べた候補のIDから選び直してください。';

    public function test_a_candidate_search_with_no_match_is_an_empty_result_not_an_error(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['approver:search']);
        $this->fakeBackendFromContract('users_search__no_match');

        $result = $this->decodeOk($this->executeDeferred('list_approver_candidates', ['query' => '該当なし']));

        $this->assertSame([], $result['candidates']);
        $this->assertSame(0, $result['total_matched']);
        $this->assertFalse($result['truncated']);
        $this->assertSentMatchesContract('users_search__no_match');
    }

    public function test_a_approver_without_the_approval_permission_is_rejected_then_reselected_from_the_candidates(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['approver:search', 'attendance:self:submit']);
        $draft = $this->createDraft($user);
        $this->fakeBackendFromContractSequence(['months_submit__approver_lacks_permission', 'months_submit__with_approver'], [1 => self::APPROVER]);
        $this->fakeBackendFromContract('users_search__approver_found', [1 => self::APPROVER]);

        // 1. 権限の無い社員を承認者に指定 → backendが422 → 案内文付きのエラー。下書きは提出されない。
        $rejected = $this->callDirect('submit_monthly_attendance', ['draft_id' => $draft->id, 'approver_user_id' => self::UNPERMITTED]);

        $this->assertTrue($rejected['isError']);
        $this->assertStringContainsString('指定した承認者には承認を実行する権限がありません。', $rejected['text']);
        $this->assertStringContainsString(self::HINT, $rejected['text']);
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $draft->fresh()->status);
        $this->assertSentMatchesContract('months_submit__approver_lacks_permission', 0);

        // 2. 候補を探し直して、候補のIDで提出する → 成功。
        $found = $this->decodeOk($this->executeDeferred('list_approver_candidates', ['query' => '太郎']));
        $submitted = $this->decodeOk($this->callDirect('submit_monthly_attendance', [
            'draft_id' => $draft->id,
            'approver_user_id' => $found['candidates'][0]['id'],
        ]));

        $this->assertSame('submitted', $submitted['draft']['status']);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);
        $this->assertSentMatchesContract('months_submit__with_approver');
    }

    public function test_a_month_that_does_not_need_an_approver_is_submitted_without_an_approver_key(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->createDraft($user);
        $this->fakeBackendFromContract('months_submit__approval_not_required');

        $submitted = $this->decodeOk($this->callDirect('submit_monthly_attendance', ['draft_id' => $draft->id]));

        $this->assertSame('submitted', $submitted['draft']['status']);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);

        $sentBody = $this->lastSentRequest('POST', '/attendance/months/2026-11/submit')->data();
        $this->assertArrayNotHasKey('approver_user_id', $sentBody);
        $this->assertSentMatchesContract('months_submit__approval_not_required');
    }

    public function test_candidate_search_is_refused_without_the_approver_search_scope_and_backend_is_not_called(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['attendance:self:submit']);
        $this->fakeBackendFromContract('users_search__approver_found');

        // 検索権限の無い連携には、検索ツールが見つからない。
        $this->assertNotContains('list_approver_candidates', array_column($this->searchTools('承認者'), 'name'));

        $result = $this->executeDeferred('list_approver_candidates', ['query' => '太郎']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('not available', $result['text']);
        $this->assertFalse($this->wasSent('GET', '/users/search'));
    }

    /**
     * backendが候補検索(/users/search)で403(契約 users_search__scope_denied。承認者候補の検索権限が無い)を返しても、
     * 連携は失効させない(403は機能・権限の判定。時間や権限の変更で回復しうる)。呼び出しはツールのエラー(isError)になり、
     * 連携(Passportトークン・mcp_user_backend_tokens)は残る。同じトークンで次の呼び出しも通る。
     * 監査は forbidden の1行(backend_status=403・backend_path=/users/search)で、revoked の行は無い。
     * 退職・無効化(account_inactive)と401の失効は TokenLifecycleTest で確かめる。
     */
    public function test_a_403_from_the_candidate_search_backend_is_a_tool_error_and_keeps_the_link(): void
    {
        $client = $this->createClient(['https://claude.example/callback'], 'Claude');
        $taro = $this->obtainTokens($client, ['approver:search'], 'taro@example.com', 'taro-backend-token');
        $hanako = $this->obtainTokens($client, ['approver:search'], 'hanako@example.com', 'hanako-backend-token');
        $otherClient = $this->createClient(['https://other.example/callback'], 'Other');
        $taroOther = $this->obtainTokens($otherClient, ['approver:search'], 'taro@example.com', 'taro-other-token');
        $this->fakeAccess();
        $this->fakeBackendFromContract('users_search__scope_denied');

        // AIクライアントと同じ経路: search_tools で探し、execute_tools で呼ぶ(Bearerトークン付き)。
        $found = $this->mcpCall($taro['access_token'], [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'search_tools', 'arguments' => ['query' => '承認者', 'limit' => 50]],
        ])->assertOk();
        $this->assertStringContainsString('list_approver_candidates', (string) $this->rpcBody($found)['result']['content'][0]['text']);

        $response = $this->mcpCall($taro['access_token'], [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'list_approver_candidates', 'arguments' => ['query' => '太郎']]]]],
        ]);

        // ツールのエラーとして返る(HTTP 200)。連携は失効しない。
        $response->assertOk();
        $inner = json_decode((string) $this->rpcBody($response)['result']['content'][0]['text'], true)['results'][0];
        $this->assertTrue($inner['isError']);
        $this->assertStringContainsString('flow-office APIエラー(HTTP 403)', (string) $inner['content'][0]['text']);
        $this->assertSentMatchesContract('users_search__scope_denied');

        $taroId = McpUser::query()->where('email', 'taro@example.com')->value('id');
        $this->assertGreaterThan(0, Passport::token()->newQuery()->where('user_id', $taroId)->where('client_id', (string) $client->getKey())->where('revoked', false)->count());
        $this->assertSame(1, McpUserBackendToken::query()->where('mcp_user_id', $taroId)->where('passport_client_id', (string) $client->getKey())->count());
        $forbidden = McpAuditLog::query()->where('tool_name', 'list_approver_candidates')->where('result', McpAuditLog::RESULT_FORBIDDEN)->get();
        $this->assertCount(1, $forbidden);
        $this->assertSame(403, (int) $forbidden[0]->backend_status);
        $this->assertSame('/users/search', $forbidden[0]->backend_path);
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());

        // 失効していないので、同じトークンで以降の呼び出しも通る。
        $this->mcpCall($taro['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();

        // 他のユーザー・同じユーザーの別クライアントの連携も残る。
        $this->mcpCall($hanako['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $this->mcpCall($taroOther['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $otherClient->getKey())->where('mcp_user_id', $taroId)->count());
    }

    /**
     * 確定事項5: 同姓の候補が複数返るとき、ツールは自動で1件に絞らず全件を返す(所属・役職つき。emailは返さない)。
     * 利用者が選んだ2件目のIDで提出すると、提出のbodyの approver_user_id がそのIDになる。
     */
    public function test_when_several_candidates_share_a_name_all_are_returned_and_the_chosen_one_is_submitted(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['approver:search', 'attendance:self:submit']);
        $draft = $this->createDraft($user);
        $first = '0190a1b2-0000-7000-8000-000000000011';
        $second = '0190a1b2-0000-7000-8000-000000000012';
        $this->fakeBackendFromContract('users_search__multiple_same_name', [1 => $first, 2 => $second]);
        $this->fakeBackendFromContract('months_submit__with_approver', [1 => $second]);

        $found = $this->decodeOk($this->executeDeferred('list_approver_candidates', ['query' => '田中']));

        $this->assertSame(2, $found['total_matched']);
        $this->assertFalse($found['truncated']);
        $this->assertSame([$first, $second], array_column($found['candidates'], 'id'));
        foreach ($found['candidates'] as $candidate) {
            $this->assertArrayHasKey('name', $candidate);
            $this->assertArrayHasKey('department', $candidate);
            $this->assertArrayHasKey('job_title', $candidate);
            $this->assertArrayNotHasKey('email', $candidate);
        }
        $this->assertSentMatchesContract('users_search__multiple_same_name');

        // 利用者が2件目を選んだ → そのIDで提出する。
        $submitted = $this->decodeOk($this->callDirect('submit_monthly_attendance', [
            'draft_id' => $draft->id,
            'approver_user_id' => $found['candidates'][1]['id'],
        ]));

        $this->assertSame('submitted', $submitted['draft']['status']);
        $this->assertSame($second, $this->lastSentRequest('POST', '/attendance/months/2026-11/submit')->data()['approver_user_id']);
        $this->assertSentMatchesContract('months_submit__with_approver');
    }

    public function test_self_approval_without_permission_is_rejected_with_the_same_guidance(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->createDraft($user);
        $this->fakeBackendFromContract('months_submit__self_approval_without_permission', [1 => self::UNPERMITTED]);

        $result = $this->callDirect('submit_monthly_attendance', ['draft_id' => $draft->id, 'approver_user_id' => self::UNPERMITTED]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('自分自身を承認者にするには、承認を実行する権限が必要です。', $result['text']);
        $this->assertStringContainsString(self::HINT, $result['text']);
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $draft->fresh()->status);
        $this->assertSentMatchesContract('months_submit__self_approval_without_permission');
    }

    /**
     * 部署名だけで探すと、backendが部署で一致させた候補が返る(mcp側で氏名に再フィルタしない)。
     * 検索語は部署名のまま backend へ渡り、メールは返らない(限定トークンの応答を模した契約どおりの形)。
     */
    public function test_a_search_by_department_name_alone_returns_the_candidates_the_backend_matched(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['approver:search']);
        $this->fakeBackend(['*/users/search*' => Http::response([
            'data' => [
                ['id' => self::APPROVER, 'name' => '承認 太郎', 'department' => '経理部', 'job_title' => '課長'],
                ['id' => '0190a1b2-0000-7000-8000-000000000011', 'name' => '鈴木 一郎', 'department' => '経理部', 'job_title' => null],
            ],
            'meta' => ['total' => 2, 'per_page' => 20],
        ], 200)]);

        $found = $this->decodeOk($this->executeDeferred('list_approver_candidates', ['query' => '経理部']));

        $this->assertSame([self::APPROVER, '0190a1b2-0000-7000-8000-000000000011'], array_column($found['candidates'], 'id'));
        $this->assertSame(2, $found['total_matched']);
        $this->assertFalse($found['truncated']);
        $this->assertStringNotContainsString('@', json_encode($found, JSON_UNESCAPED_UNICODE));
        $sent = $this->lastSentRequest('GET', '/users/search');
        $this->assertSame('経理部', $sent->data()['q'] ?? null);
    }
}
