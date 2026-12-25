<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * 却下と差戻しの区別(is_rejection。changeset 20261224-rejection-display-business)が、MCPの
 * 月次の状態・休暇申請の一覧の返却に出ること。backendの応答は、印の値だけを変えたフェイクで返す。
 */
class RejectionFlagToolTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** 遅延ロードのツールは execute_tools 経由で呼ぶ。ツールの返却(JSON文字列の本文)を配列にして返す。 */
    private function toolOutput(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]]]);
        $response->assertOk();
        $result = json_decode($this->rpcBody($response)['result']['content'][0]['text'], true)['results'][0];

        return json_decode($result['content'][0]['text'], true);
    }

    public function test_the_monthly_status_returns_the_rejection_flag_of_the_month(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/months/2026-08' => Http::response([
            'days' => [], 'schedule' => [], 'month' => ['status' => 'returned', 'is_rejection' => true],
        ])]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->toolOutput('get_my_monthly_attendance_status', ['year_month' => '2026-08']);

        $this->assertSame(['year_month' => '2026-08', 'status' => 'returned', 'is_rejection' => true], $result);
    }

    public function test_the_monthly_status_returns_a_return_as_not_a_rejection(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/months/2026-08' => Http::response([
            'days' => [], 'schedule' => [], 'month' => ['status' => 'returned', 'is_rejection' => false],
        ])]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->toolOutput('get_my_monthly_attendance_status', ['year_month' => '2026-08']);

        $this->assertSame(['year_month' => '2026-08', 'status' => 'returned', 'is_rejection' => false], $result);
    }

    public function test_the_monthly_status_is_not_submitted_when_the_month_does_not_exist(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/months/2026-08' => Http::response([
            'days' => [], 'schedule' => [], 'month' => null,
        ])]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->toolOutput('get_my_monthly_attendance_status', ['year_month' => '2026-08']);

        $this->assertSame(['year_month' => '2026-08', 'status' => 'not_submitted', 'is_rejection' => false], $result);
    }

    public function test_the_leave_request_list_passes_the_rejection_flag_through(): void
    {
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'paid_leave.requests', 'workflow.requests']);
        $this->fakeBackend(['*/paid-leave/requests/mine' => Http::response(['data' => [
            ['id' => 'r-1', 'status' => 'returned', 'is_rejection' => true],
            ['id' => 'r-2', 'status' => 'returned', 'is_rejection' => false],
        ], 'meta' => []])]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->toolOutput('get_my_leave_requests', ['kind' => 'paid']);

        $this->assertTrue($result['data'][0]['is_rejection']);
        $this->assertFalse($result['data'][1]['is_rejection']);
    }
}
