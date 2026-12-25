<?php

namespace Tests\UseCases;

use App\Mcp\Support\BackendApiException;
use App\Mcp\Support\ToolFailure;
use App\UseCases\Leave\RequestLeave;
use Tests\Support\FakeBackendPort;
use Tests\TestCase;

/**
 * 休暇の申請の経路(決定3)。承認が必要かどうかは backend の拒否(error_code=approval_required)で判断し、MCPは文言を見ない。
 */
class RequestLeaveTest extends TestCase
{
    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private function approvalRequired(): BackendApiException
    {
        return new BackendApiException('承認者を指定してください。', 422, ['message' => '承認者を指定してください。', 'error_code' => 'approval_required']);
    }

    public function test_a_direct_request_that_succeeds_is_not_sent_through_the_workflow(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /paid-leave/requests', ['id' => 'l-1']);

        $result = (new RequestLeave($backend))->handle('paid', ['dates' => ['2026-12-28'], 'leave_type' => 'full'], null);

        $this->assertSame(['id' => 'l-1'], $result);
        $this->assertCount(1, $backend->calls);
    }

    public function test_approval_required_with_an_approver_is_requested_through_the_workflow_with_the_same_body(): void
    {
        $backend = (new FakeBackendPort)
            ->respond('POST /paid-leave/requests', $this->approvalRequired())
            ->respond('POST /paid-leave/requests/workflow', ['id' => 'wf-1']);

        $result = (new RequestLeave($backend))->handle('paid', ['dates' => ['2026-12-28'], 'leave_type' => 'full'], self::APPROVER);

        $this->assertSame(['id' => 'wf-1'], $result);
        $expected = ['dates' => ['2026-12-28'], 'leave_type' => 'full', 'approver_user_id' => self::APPROVER];
        $this->assertSame(['POST /paid-leave/requests', 'POST /paid-leave/requests/workflow'], array_map(
            fn (array $call) => $call['method'].' '.$call['path'],
            $backend->calls,
        ));
        $this->assertSame($expected, $backend->calls[1]['body']);
    }

    public function test_approval_required_without_an_approver_asks_to_search_candidates_and_makes_no_workflow_call(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /shift-swap/requests', $this->approvalRequired());

        try {
            (new RequestLeave($backend))->handle('shift_swap', ['target_date' => '2026-12-26', 'substitute_date' => '2026-12-28'], null);
            $this->fail('ToolFailure expected');
        } catch (ToolFailure $e) {
            $this->assertStringContainsString('list_approver_candidates', $e->getMessage());
        }

        $this->assertCount(1, $backend->calls);
    }

    public function test_other_422s_are_rethrown_and_never_retried_through_the_workflow(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /special-leave/requests', new BackendApiException('残日数不足', 422, ['message' => '残日数不足']));

        $this->expectException(BackendApiException::class);
        try {
            (new RequestLeave($backend))->handle('special', ['special_leave_type_id' => 'st', 'dates' => ['2026-12-28'], 'leave_type' => 'full'], self::APPROVER);
        } finally {
            $this->assertCount(1, $backend->calls);
        }
    }

    public function test_the_approval_route_is_per_kind(): void
    {
        $backend = (new FakeBackendPort)
            ->respond('POST /compensatory-leave/requests', $this->approvalRequired())
            ->respond('POST /compensatory-leave/requests/workflow', ['id' => 'wf-2']);

        (new RequestLeave($backend))->handle('compensatory', ['target_date' => '2026-12-26', 'leave_type' => 'full'], self::APPROVER);

        $this->assertSame('/compensatory-leave/requests/workflow', $backend->calls[1]['path']);
    }
}
