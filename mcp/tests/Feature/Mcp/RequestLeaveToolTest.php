<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\BackendApiClient;
use App\UseCases\Leave\LeaveKinds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Concerns\RecordsBackendCalls;
use Tests\TestCase;

/**
 * 休暇の申請(request_leave)と取消(cancel_leave_request)。変更セット 20261224-mcp-leave-requests 決定1〜9。
 * 経路: 直接申請を先に呼び、承認必須(error_code=approval_required)のときだけ承認者を指定して承認経路で申請し直す。
 */
class RequestLeaveToolTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RecordsBackendCalls, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const LEAVE_ID = '0190a1b2-0000-7000-8000-000000000201';

    private const APPROVAL_REQUIRED = ['message' => '承認者を指定してください。', 'error_code' => 'approval_required'];

    /** 承認が必要な会社: 直接申請は拒否し、承認経路は受ける。 */
    private function fakeApprovalRequiredCompany(): void
    {
        $this->fakeBackend([
            '*/paid-leave/requests' => Http::response(self::APPROVAL_REQUIRED, 422),
            '*/paid-leave/requests/workflow' => Http::response(['id' => 'wf-1', 'status' => 'submitted'], 201),
        ]);
    }

    /** 承認が不要な会社: 直接申請が成功する。 */
    private function fakeApprovalFreeCompany(): void
    {
        $this->fakeBackend(['*/paid-leave/requests' => Http::response(['id' => self::LEAVE_ID, 'status' => 'approved'], 201)]);
    }

    private function request(array $arguments): array
    {
        return $this->executeDeferred('request_leave', $arguments);
    }

    public function test_a_paid_full_day_is_requested_directly_when_no_approval_is_required(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'reason' => '私用']));

        $this->assertSame(['id' => self::LEAVE_ID, 'status' => 'approved'], $result);
        $this->assertSame([[
            'method' => 'POST',
            'path' => '/paid-leave/requests',
            'query' => [],
            'body' => ['dates' => ['2026-12-28'], 'leave_type' => 'full', 'reason' => '私用'],
        ]], $this->backendCalls());
    }

    public function test_an_approval_required_refusal_is_retried_through_the_workflow_when_an_approver_is_given(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalRequiredCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER]));

        $this->assertSame(['id' => 'wf-1', 'status' => 'submitted'], $result);
        $body = ['dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER];
        $this->assertSame([
            ['method' => 'POST', 'path' => '/paid-leave/requests', 'query' => [], 'body' => $body],
            ['method' => 'POST', 'path' => '/paid-leave/requests/workflow', 'query' => [], 'body' => $body],
        ], $this->backendCalls());
    }

    public function test_an_approval_required_refusal_without_an_approver_asks_for_the_candidates_and_does_not_retry(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalRequiredCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('承認者を指定してください。', $result['text']);
        $this->assertStringContainsString('list_approver_candidates', $result['text']);
        $this->assertCount(1, $this->backendCallsTo('POST', '/paid-leave/requests'));
        $this->assertSame([], $this->backendCallsTo('POST', '/paid-leave/requests/workflow'));
    }

    public function test_a_422_without_the_approval_required_code_is_not_retried_through_the_workflow(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/paid-leave/requests' => Http::response(['message' => '残日数が不足しています。'], 422)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('残日数が不足しています。', $result['text']);
        $this->assertSame([], $this->backendCallsTo('POST', '/paid-leave/requests/workflow'));
    }

    public function test_an_approver_given_to_an_approval_free_company_is_simply_recorded_on_the_direct_request(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER]));

        $calls = $this->backendCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('/paid-leave/requests', $calls[0]['path']);
        $this->assertSame(self::APPROVER, $calls[0]['body']['approver_user_id']);
    }

    public function test_a_compensatory_request_returns_its_warnings(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/compensatory-leave/requests' => Http::response([
            'id' => self::LEAVE_ID,
            'status' => 'approved',
            'warnings' => [['code' => 'expiring_soon', 'message' => '代休の期限が近い']],
        ], 201)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->request(['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full']));

        $this->assertSame([['code' => 'expiring_soon', 'message' => '代休の期限が近い']], $result['warnings']);
        $this->assertSame([[
            'method' => 'POST', 'path' => '/compensatory-leave/requests', 'query' => [],
            'body' => ['target_date' => '2026-12-26', 'leave_type' => 'full'],
        ]], $this->backendCalls());
    }

    public function test_a_shift_swap_sends_the_target_and_the_substitute_date(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/shift-swap/requests' => Http::response(['id' => self::LEAVE_ID, 'status' => 'approved'], 201)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->request(['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28']));

        $this->assertSame([[
            'method' => 'POST', 'path' => '/shift-swap/requests', 'query' => [],
            'body' => ['target_date' => '2026-12-26', 'substitute_date' => '2026-12-28'],
        ]], $this->backendCalls());
    }

    public function test_a_special_leave_sends_the_special_leave_type(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/special-leave/requests' => Http::response(['id' => self::LEAVE_ID], 201)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->request(['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'full']));

        $this->assertSame(['special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'full'], $this->backendCalls()[0]['body']);
    }

    public function test_hourly_needs_hours_and_hours_need_hourly(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $missingHours = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly']);
        $hoursWithFull = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'hours' => 2]);
        $tooFew = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly', 'hours' => 0.25]);

        $this->assertTrue($missingHours['isError']);
        $this->assertStringContainsString('hours', $missingHours['text']);
        $this->assertTrue($hoursWithFull['isError']);
        $this->assertTrue($tooFew['isError']);
        $this->assertSame([], $this->backendCalls());

        $this->decodeOk($this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly', 'hours' => 2]));
        $this->assertSame(2, $this->backendCalls()[0]['body']['hours']);
    }

    public function test_a_multi_day_request_is_only_allowed_for_full_days(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28', '2026-12-29'], 'leave_type' => 'am_half']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('全日', $result['text']);
        $this->assertSame([], $this->backendCalls());
    }

    /**
     * 種別ごとの項目の表(決定2)に反する入力は、backendを呼ばずに検証エラーにする。
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidCombinations(): array
    {
        return [
            'shift_swap に dates' => [['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28', 'dates' => ['2026-12-26']]],
            'shift_swap に leave_type' => [['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28', 'leave_type' => 'full']],
            'shift_swap に substitute_date が無い' => [['kind' => 'shift_swap', 'target_date' => '2026-12-26']],
            'paid に leave_type が無い' => [['kind' => 'paid', 'dates' => ['2026-12-28']]],
            'paid に target_date' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'target_date' => '2026-12-28']],
            'special に special_leave_type_id が無い' => [['kind' => 'special', 'dates' => ['2026-12-28'], 'leave_type' => 'full']],
            'compensatory に dates' => [['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full', 'dates' => ['2026-12-26']]],
            'compensatory に target_date が無い' => [['kind' => 'compensatory', 'leave_type' => 'full']],
            '未知の kind' => [['kind' => 'unpaid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']],
            '日付の形式が不正' => [['kind' => 'paid', 'dates' => ['2026/12/28'], 'leave_type' => 'full']],
            '承認者がUUIDでない' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => 'abc']],

            // 有給(paid): 必須 dates・leave_type / 指定不可 target_date・special_leave_type_id・substitute_date / hours は hourly のみ
            '有給に dates が無い' => [['kind' => 'paid', 'leave_type' => 'full']],
            '有給に special_leave_type_id' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'special_leave_type_id' => 'st-1']],
            '有給に substitute_date' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'substitute_date' => '2026-12-29']],
            '有給の時間単位に hours が無い' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly']],
            '有給の全日に hours' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'hours' => 2]],
            '有給の半休に hours' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'am_half', 'hours' => 2]],
            '有給の時間単位が0.5時間未満' => [['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly', 'hours' => 0.25]],
            '有給の複数日を半休' => [['kind' => 'paid', 'dates' => ['2026-12-28', '2026-12-29'], 'leave_type' => 'am_half']],
            '有給の複数日を時間単位' => [['kind' => 'paid', 'dates' => ['2026-12-28', '2026-12-29'], 'leave_type' => 'hourly', 'hours' => 2]],

            // 特別休暇(special): 必須 special_leave_type_id・dates・leave_type / 指定不可 target_date・substitute_date
            '特別休暇に dates が無い' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'leave_type' => 'full']],
            '特別休暇に leave_type が無い' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28']]],
            '特別休暇に target_date' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'target_date' => '2026-12-28']],
            '特別休暇に substitute_date' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'substitute_date' => '2026-12-29']],
            '特別休暇の時間単位に hours が無い' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'hourly']],
            '特別休暇の全日に hours' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28'], 'leave_type' => 'full', 'hours' => 2]],
            '特別休暇の複数日を午後半休' => [['kind' => 'special', 'special_leave_type_id' => 'st-1', 'dates' => ['2026-12-28', '2026-12-29'], 'leave_type' => 'pm_half']],

            // 代休(compensatory): 必須 target_date・leave_type / 指定不可 dates・special_leave_type_id・substitute_date
            '代休に leave_type が無い' => [['kind' => 'compensatory', 'target_date' => '2026-12-26']],
            '代休に special_leave_type_id' => [['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full', 'special_leave_type_id' => 'st-1']],
            '代休に substitute_date' => [['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full', 'substitute_date' => '2026-12-28']],
            '代休の時間単位に hours が無い' => [['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'hourly']],
            '代休の全日に hours' => [['kind' => 'compensatory', 'target_date' => '2026-12-26', 'leave_type' => 'full', 'hours' => 2]],

            // 振替休日(shift_swap): 必須 target_date・substitute_date / 指定不可 dates・leave_type・hours・special_leave_type_id
            '振替休日に target_date が無い' => [['kind' => 'shift_swap', 'substitute_date' => '2026-12-28']],
            '振替休日に hours' => [['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28', 'hours' => 2]],
            '振替休日に special_leave_type_id' => [['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28', 'special_leave_type_id' => 'st-1']],
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('invalidCombinations')]
    public function test_a_combination_outside_the_table_is_rejected_before_calling_backend(array $arguments): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request($arguments);

        $this->assertTrue($result['isError'], json_encode($result));
        $this->assertSame([], $this->backendCalls());
    }

    /** 空文字・空配列は未指定(null)として扱われ、必須の欠落として検証エラーになる(backendは呼ばない)。 */
    public function test_an_empty_string_or_an_empty_array_counts_as_not_given(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $emptyLeaveType = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => '']);
        $emptyDates = $this->request(['kind' => 'paid', 'dates' => [], 'leave_type' => 'full']);
        $emptySpecialType = $this->request(['kind' => 'special', 'special_leave_type_id' => '', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);
        $emptyTargetDate = $this->request(['kind' => 'compensatory', 'target_date' => '', 'leave_type' => 'full']);
        $emptySubstitute = $this->request(['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '']);

        foreach ([$emptyLeaveType, $emptyDates, $emptySpecialType, $emptyTargetDate, $emptySubstitute] as $result) {
            $this->assertTrue($result['isError'], $result['text']);
            $this->assertStringContainsString('が必要です。', $result['text']);
        }
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_company_without_the_leave_feature_gets_a_notice_and_nothing_is_requested(): void
    {
        $this->fakeAccess(features: ['attendance', 'workflow.requests']);
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);

        $this->assertFalse($result['isError'], $result['text']);
        $this->assertStringContainsString('この会社では有給休暇の申請を利用できません', $result['text']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_company_without_the_workflow_feature_cannot_request_a_shift_swap(): void
    {
        $this->fakeAccess(features: ['attendance', 'paid_leave.requests']);
        $this->fakeBackend(['*/shift-swap/requests' => Http::response(['id' => self::LEAVE_ID], 201)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->request(['kind' => 'shift_swap', 'target_date' => '2026-12-26', 'substitute_date' => '2026-12-28']);

        $this->assertFalse($result['isError'], $result['text']);
        $this->assertStringContainsString('この会社では振替休日の申請を利用できません', $result['text']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_the_tool_is_deferred_and_not_destructive_and_the_scope_is_leave_create(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->assertNotContains('request_leave', $this->directToolNames());
        $found = array_column($this->searchTools('休暇'), null, 'name');
        $this->assertArrayHasKey('request_leave', $found);
        $this->assertArrayHasKey('cancel_leave_request', $found);
        $this->assertFalse($found['request_leave']['annotations']['destructiveHint'] ?? false);
        $this->assertStringContainsString('get_my_leave_requests', $found['request_leave']['description']);
    }

    public function test_a_token_without_the_leave_create_scope_cannot_request(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(['leave:self:read']);

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);

        $this->assertTrue($result['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_token_with_only_the_leave_create_scope_is_not_refused_with_403(): void
    {
        $this->fakeAccess();
        $this->fakeApprovalFreeCompany();
        $this->actingAsLinkedUser(['leave:self:create']);

        $result = $this->request(['kind' => 'paid', 'dates' => ['2026-12-28'], 'leave_type' => 'full']);

        $this->assertFalse($result['isError'], $result['text']);
    }

    public function test_cancel_posts_to_the_kinds_cancel_route_and_returns_the_result(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/paid-leave/requests/'.self::LEAVE_ID.'/cancel' => Http::response(['id' => self::LEAVE_ID, 'status' => 'cancelled'], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->executeDeferred('cancel_leave_request', ['kind' => 'paid', 'request_id' => self::LEAVE_ID]));

        $this->assertSame('cancelled', $result['status']);
        $this->assertSame([[
            'method' => 'POST', 'path' => '/paid-leave/requests/'.self::LEAVE_ID.'/cancel', 'query' => [], 'body' => [],
        ]], $this->backendCalls());
    }

    public function test_cancel_uses_the_route_of_each_kind(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([
            '*/special-leave/requests/*/cancel' => Http::response(['status' => 'cancelled'], 200),
            '*/compensatory-leave/requests/*/cancel' => Http::response(['status' => 'cancelled'], 200),
            '*/shift-swap/requests/*/cancel' => Http::response(['status' => 'cancelled'], 200),
        ]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        foreach (['special', 'compensatory', 'shift_swap'] as $kind) {
            $this->decodeOk($this->executeDeferred('cancel_leave_request', ['kind' => $kind, 'request_id' => self::LEAVE_ID]));
        }

        $this->assertSame(
            ['/special-leave/requests/'.self::LEAVE_ID.'/cancel', '/compensatory-leave/requests/'.self::LEAVE_ID.'/cancel', '/shift-swap/requests/'.self::LEAVE_ID.'/cancel'],
            array_column($this->backendCalls(), 'path'),
        );
    }

    public function test_the_cancel_schema_has_no_reason_and_the_body_is_empty(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/paid-leave/requests/*/cancel' => Http::response(['status' => 'cancelled'], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $found = array_column($this->searchTools('休暇'), null, 'name');
        $this->assertArrayHasKey('cancel_leave_request', $found);
        $this->assertArrayNotHasKey('reason', $found['cancel_leave_request']['inputSchema']['properties']);

        $this->decodeOk($this->executeDeferred('cancel_leave_request', ['kind' => 'paid', 'request_id' => self::LEAVE_ID]));

        $this->assertSame([], $this->backendCalls()[0]['body']);
    }

    public function test_a_backend_refusal_of_a_cancel_is_returned_with_its_message(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/paid-leave/requests/*/cancel' => Http::response(['message' => '承認済みの休暇は直接取り消せません。'], 422)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeDeferred('cancel_leave_request', ['kind' => 'paid', 'request_id' => self::LEAVE_ID]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('承認済みの休暇は直接取り消せません。', $result['text']);
    }

    public function test_cancel_checks_the_kinds_feature_and_the_request_id_format(): void
    {
        $this->fakeAccess(features: ['attendance', 'workflow.requests']);
        $this->fakeBackend(['*/paid-leave/requests/*/cancel' => Http::response(['status' => 'cancelled'], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $notice = $this->executeDeferred('cancel_leave_request', ['kind' => 'paid', 'request_id' => self::LEAVE_ID]);
        $badId = $this->executeDeferred('cancel_leave_request', ['kind' => 'shift_swap', 'request_id' => 'abc']);

        $this->assertFalse($notice['isError'], $notice['text']);
        $this->assertStringContainsString('この会社では有給休暇の申請を利用できません', $notice['text']);
        $this->assertTrue($badId['isError']);
        $this->assertSame([], $this->backendCalls());
        $this->assertSame(LeaveKinds::PATHS['paid'], '/paid-leave/requests');
        $this->assertSame(BackendApiClient::class, BackendApiClient::class);
    }
}
