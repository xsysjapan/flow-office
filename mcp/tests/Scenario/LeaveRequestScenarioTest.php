<?php

namespace Tests\Scenario;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Concerns\RecordsBackendCalls;
use Tests\TestCase;

/**
 * 休暇の申請→一覧→取消(request_leave・get_my_leave_requests・cancel_leave_request)を、状態を持つフェイクbackendで通す。
 * 申請・取消の契約フィクスチャは無いため、応答はこのテストで手書きする(実HTTPは使わない)。
 * 一覧(requests/mine)は申請の記録をそのまま返すので、申請と取消が一覧に反映されることを確かめられる。
 */
class LeaveRequestScenarioTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RecordsBackendCalls, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const LEAVE_ID = '0190a1b2-0000-7000-8000-000000000201';

    private const WORKFLOW_ID = '0190a1b2-0000-7000-8000-000000000202';

    /** 利用者に許可された範囲(申請・一覧・取消に必要なスコープ) */
    private const SCOPES = ['leave:self:create', 'leave:self:read'];

    /** @var array<string, array<string, mixed>> 申請の記録(id => 一覧の1件) */
    private array $leaves = [];

    /** 承認が必要かどうかで直接申請の応答を変えるフェイクbackend。 */
    private function fakeLeaveBackend(bool $approvalRequired): void
    {
        $this->fakeBackend([
            '*/paid-leave/requests/mine' => fn () => Http::response([
                'data' => array_values($this->leaves),
                'meta' => ['page' => 1, 'per_page' => 20, 'total' => count($this->leaves)],
            ], 200),
            '*/paid-leave/requests' => function (Request $request) use ($approvalRequired) {
                if ($approvalRequired) {
                    return Http::response(['message' => '承認者を指定してください。', 'error_code' => 'approval_required'], 422);
                }

                return $this->recordLeave(self::LEAVE_ID, 'approved', $request->data());
            },
            '*/paid-leave/requests/workflow' => fn (Request $request) => $this->recordLeave(self::WORKFLOW_ID, 'submitted', $request->data()),
            '*/paid-leave/requests/*/cancel' => function (Request $request) {
                $id = basename(dirname((string) parse_url($request->url(), PHP_URL_PATH)));
                if (! isset($this->leaves[$id])) {
                    return Http::response(['message' => '申請が見つかりません。'], 404);
                }
                $this->leaves[$id]['status'] = 'cancelled';

                return Http::response($this->leaves[$id], 200);
            },
        ]);
    }

    /** 申請を記録し、backendの作成応答(201)を返す。 */
    private function recordLeave(string $id, string $status, array $body)
    {
        $dates = $body['dates'] ?? [$body['target_date'] ?? null];
        $this->leaves[$id] = [
            'id' => $id,
            'status' => $status,
            'leave_type' => $body['leave_type'] ?? null,
            'dates' => $dates,
            'target_date' => $dates[0],
            'requested_days' => count($dates),
            'reason' => $body['reason'] ?? null,
            'cancellation' => null,
        ];

        return Http::response($this->leaves[$id], 201);
    }

    public function test_a_request_in_a_company_without_approval_appears_in_the_list_and_can_be_cancelled(): void
    {
        $this->fakeAccess();
        $this->fakeLeaveBackend(approvalRequired: false);
        $this->actingAsLinkedUser(self::SCOPES);

        // 1. 申請 → 承認不要なので直接申請で承認済みになる。
        $created = $this->decodeOk($this->executeDeferred('request_leave', [
            'kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'reason' => '私用',
        ]));
        $this->assertSame(self::LEAVE_ID, $created['id']);
        $this->assertSame('approved', $created['status']);
        $this->assertSame(['dates' => ['2026-12-28'], 'leave_type' => 'full', 'reason' => '私用'], $this->backendCallsTo('POST', '/paid-leave/requests')[0]['body']);

        // 2. 一覧に出る(承認済み)。
        $listed = $this->decodeOk($this->executeDeferred('get_my_leave_requests', ['kind' => 'paid']));
        $this->assertSame([self::LEAVE_ID], array_column($listed['data'], 'id'));
        $this->assertSame('approved', $listed['data'][0]['status']);

        // 3. 取消 → 取消済みになる。
        $cancelled = $this->decodeOk($this->executeDeferred('cancel_leave_request', ['kind' => 'paid', 'request_id' => self::LEAVE_ID]));
        $this->assertSame('cancelled', $cancelled['status']);

        // 4. 一覧で取消済みになる。
        $relisted = $this->decodeOk($this->executeDeferred('get_my_leave_requests', ['kind' => 'paid']));
        $this->assertSame([self::LEAVE_ID], array_column($relisted['data'], 'id'));
        $this->assertSame('cancelled', $relisted['data'][0]['status']);
    }

    public function test_in_a_company_that_requires_approval_without_an_approver_the_user_is_guided_and_nothing_is_submitted(): void
    {
        $this->fakeAccess();
        $this->fakeLeaveBackend(approvalRequired: true);
        $this->actingAsLinkedUser(self::SCOPES);

        $result = $this->executeDeferred('request_leave', ['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('list_approver_candidates', $result['text']);
        $this->assertSame([], $this->backendCallsTo('POST', '/paid-leave/requests/workflow'));

        // 申請されていないので一覧は空。
        $listed = $this->decodeOk($this->executeDeferred('get_my_leave_requests', ['kind' => 'paid']));
        $this->assertSame([], $listed['data']);
    }

    public function test_in_a_company_that_requires_approval_with_an_approver_the_request_goes_through_the_workflow_and_shows_as_submitted(): void
    {
        $this->fakeAccess();
        $this->fakeLeaveBackend(approvalRequired: true);
        $this->actingAsLinkedUser(self::SCOPES);

        $created = $this->decodeOk($this->executeDeferred('request_leave', [
            'kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER,
        ]));

        $this->assertSame(self::WORKFLOW_ID, $created['id']);
        $this->assertSame('submitted', $created['status']);
        $this->assertSame(['/paid-leave/requests', '/paid-leave/requests/workflow'], array_column($this->backendCalls(), 'path'));

        $listed = $this->decodeOk($this->executeDeferred('get_my_leave_requests', ['kind' => 'paid']));
        $this->assertSame([self::WORKFLOW_ID], array_column($listed['data'], 'id'));
        $this->assertSame('submitted', $listed['data'][0]['status']);
    }

    public function test_a_compensatory_request_sends_the_target_date_and_returns_the_warnings(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/compensatory-leave/requests' => Http::response([
            'id' => self::LEAVE_ID,
            'status' => 'approved',
            'warnings' => [['code' => 'expiring_soon', 'message' => '代休の期限が近い']],
        ], 201)]);
        $this->actingAsLinkedUser(self::SCOPES);

        $result = $this->decodeOk($this->executeDeferred('request_leave', [
            'kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full',
        ]));

        $this->assertSame([['code' => 'expiring_soon', 'message' => '代休の期限が近い']], $result['warnings']);
        $this->assertSame(['target_date' => '2026-12-26', 'leave_type' => 'full'], $this->backendCallsTo('POST', '/compensatory-leave/requests')[0]['body']);
    }

    public function test_a_shift_swap_request_sends_the_target_date_and_the_substitute_date(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/shift-swap/requests' => Http::response(['id' => self::LEAVE_ID, 'status' => 'approved'], 201)]);
        $this->actingAsLinkedUser(self::SCOPES);

        $this->decodeOk($this->executeDeferred('request_leave', [
            'kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28',
        ]));

        $this->assertSame(['target_date' => '2026-12-26', 'substitute_date' => '2026-12-28'], $this->backendCallsTo('POST', '/shift-swap/requests')[0]['body']);
    }
}
