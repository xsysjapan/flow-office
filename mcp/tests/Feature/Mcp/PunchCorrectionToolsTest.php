<?php

namespace Tests\Feature\Mcp;

use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Concerns\RecordsBackendCalls;
use Tests\TestCase;

/**
 * 打刻の訂正(correct_attendance_punch)と削除(delete_attendance_punch)。変更セット 20261224-punch-time-specified 決定8。
 * 訂正・削除ができるかどうか(状態・提出済み月・他人の打刻)は backend が判定し、MCPは422・403のメッセージを返す。
 * reason は任意(無ければ本文に含めない)。
 */
class PunchCorrectionToolsTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RecordsBackendCalls, RefreshDatabase;

    private const PUNCH_ID = '0190a1b2-0000-7000-8000-000000000101';

    private const PUNCH_PATH = '*/attendance-punches/'.self::PUNCH_ID;

    private const PUNCH_API_PATH = '/attendance-punches/'.self::PUNCH_ID;

    private function fakePunchRoute(int $status = 200, array $body = ['id' => self::PUNCH_ID, 'status' => 'active']): void
    {
        $this->fakeBackend([self::PUNCH_PATH => Http::response($body, $status)]);
    }

    public function test_correct_puts_the_punch_type_time_and_reason_and_returns_the_backend_result(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute(200, ['id' => self::PUNCH_ID, 'status' => 'active', 'is_time_specified' => true]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->executeDeferred('correct_attendance_punch', [
            'punch_id' => self::PUNCH_ID,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-12-24T08:55:00+09:00',
            'reason' => '打刻を忘れていたため',
        ]));

        $this->assertSame(['id' => self::PUNCH_ID, 'status' => 'active', 'is_time_specified' => true], $result);
        $this->assertSame([[
            'method' => 'PUT',
            'path' => self::PUNCH_API_PATH,
            'query' => [],
            'body' => ['punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => '打刻を忘れていたため'],
        ]], $this->backendCalls());

        $log = McpAuditLog::query()->where('tool_name', 'correct_attendance_punch')->latest('id')->first();
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $log->result);
    }

    public function test_delete_is_direct_and_sends_the_reason(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute(200, ['id' => self::PUNCH_ID, 'status' => 'deleted']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->callDirect('delete_attendance_punch', ['punch_id' => self::PUNCH_ID, 'reason' => '二重に押した']));

        $this->assertSame('deleted', $result['status']);
        $this->assertSame([[
            'method' => 'DELETE',
            'path' => self::PUNCH_API_PATH,
            'query' => [],
            'body' => ['reason' => '二重に押した'],
        ]], $this->backendCalls());
    }

    public function test_a_successful_delete_is_audit_logged_under_its_real_tool_name(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute(200, ['id' => self::PUNCH_ID, 'status' => 'deleted']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->callDirect('delete_attendance_punch', ['punch_id' => self::PUNCH_ID, 'reason' => '二重に押した']);

        $log = McpAuditLog::query()->where('tool_name', 'delete_attendance_punch')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $log->result);
    }

    public function test_the_correct_description_says_only_active_punches_and_an_offset_is_required(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $deferred = array_column($this->searchTools(''), null, 'name');
        $description = $deferred['correct_attendance_punch']['description'];

        $this->assertStringContainsString('status=activeのみ', $description);
        $this->assertStringContainsString('punched_atはオフセット必須', $description);
    }

    public function test_delete_is_the_only_one_exposed_directly_and_it_is_marked_destructive(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $direct = $this->directToolNames();
        $this->assertContains('delete_attendance_punch', $direct);
        $this->assertNotContains('correct_attendance_punch', $direct);

        $deferred = array_column($this->searchTools(''), null, 'name');
        $this->assertArrayHasKey('correct_attendance_punch', $deferred);
        $this->assertFalse($deferred['correct_attendance_punch']['annotations']['destructiveHint'] ?? false);
    }

    public function test_punch_id_must_be_a_uuid_and_nothing_is_sent(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $correct = $this->executeDeferred('correct_attendance_punch', ['punch_id' => '123', 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => 'x']);
        $delete = $this->callDirect('delete_attendance_punch', ['punch_id' => '123', 'reason' => 'x']);

        $this->assertTrue($correct['isError']);
        $this->assertTrue($delete['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_reason_is_optional_and_is_left_out_of_the_backend_body_when_not_given(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $correct = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00']);
        $correctEmpty = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => '']);
        $delete = $this->callDirect('delete_attendance_punch', ['punch_id' => self::PUNCH_ID]);
        $deleteEmpty = $this->callDirect('delete_attendance_punch', ['punch_id' => self::PUNCH_ID, 'reason' => '']);

        $this->assertFalse($correct['isError'], $correct['text']);
        $this->assertFalse($correctEmpty['isError'], $correctEmpty['text']);
        $this->assertFalse($delete['isError'], $delete['text']);
        $this->assertFalse($deleteEmpty['isError'], $deleteEmpty['text']);

        $puts = $this->backendCallsTo('PUT', self::PUNCH_API_PATH);
        $this->assertCount(2, $puts);
        $this->assertSame(['punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00'], $puts[0]['body']);
        $this->assertSame(['punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00'], $puts[1]['body']);

        $deletes = $this->backendCallsTo('DELETE', self::PUNCH_API_PATH);
        $this->assertCount(2, $deletes);
        $this->assertSame([], $deletes[0]['body']);
        $this->assertSame([], $deletes[1]['body']);
    }

    public function test_the_reason_rule_in_the_descriptions_forbids_ai_made_up_reasons(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $deferred = array_column($this->searchTools(''), null, 'name');
        $direct = array_column($this->rpc('tools/list')->json('result.tools'), null, 'name');

        foreach ([$deferred['correct_attendance_punch']['description'], $direct['delete_attendance_punch']['description']] as $description) {
            $this->assertStringContainsString('reasonは利用者が言った場合だけ、利用者の言葉で入れる。AIが推測・作文して入れない。言われていなければ省略する。', $description);
        }
    }

    public function test_correct_needs_an_offset_and_a_known_punch_type(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $noOffset = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00', 'reason' => 'x']);
        $unknownType = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'lunch', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => 'x']);

        $this->assertTrue($noOffset['isError']);
        $this->assertStringContainsString('オフセット付き', $noOffset['text']);
        $this->assertTrue($unknownType['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_backend_refusal_is_returned_with_its_message(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute(422, ['message' => 'この打刻は既に訂正されています。']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => 'x']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('HTTP 422', $result['text']);
        $this->assertStringContainsString('この打刻は既に訂正されています。', $result['text']);
    }

    public function test_a_company_without_attendance_entry_cannot_correct_or_delete(): void
    {
        $this->fakeAccess(features: ['attendance', 'attendance.clock']);
        $this->fakePunchRoute();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $correct = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => 'x']);
        // 一覧に出ないツールの直接呼び出しは、サーバーがツールとして見つからない(-32602)を返す。
        $this->rpc('tools/call', ['name' => 'delete_attendance_punch', 'arguments' => (object) ['punch_id' => self::PUNCH_ID, 'reason' => 'x']])
            ->assertJsonPath('error.code', -32602);

        $this->assertTrue($correct['isError']);
        $this->assertSame([], $this->backendCalls());
        $this->assertNotContains('delete_attendance_punch', $this->directToolNames());
    }

    public function test_a_token_with_only_the_punch_correct_scope_is_not_refused_with_403(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute(200, ['id' => self::PUNCH_ID, 'status' => 'deleted']);
        $this->actingAsLinkedUser(['attendance:self:punch_correct']);

        $result = $this->callDirect('delete_attendance_punch', ['punch_id' => self::PUNCH_ID, 'reason' => 'x']);

        $this->assertFalse($result['isError'], $result['text']);
        $this->assertCount(1, $this->backendCallsTo('DELETE', self::PUNCH_API_PATH));
    }

    public function test_a_token_without_the_punch_correct_scope_does_not_see_or_call_them(): void
    {
        $this->fakeAccess();
        $this->fakePunchRoute();
        $this->actingAsLinkedUser(['attendance:self:clock']);

        $this->assertNotContains('delete_attendance_punch', $this->directToolNames());
        $result = $this->executeDeferred('correct_attendance_punch', ['punch_id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T08:55:00+09:00', 'reason' => 'x']);

        $this->assertTrue($result['isError']);
        $this->assertSame([], $this->backendCalls());
    }
}
