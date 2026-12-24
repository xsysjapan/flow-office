<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\OffsetDateTime;
use App\Models\McpAuditLog;
use App\UseCases\Attendance\RecordTimedPunch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Concerns\RecordsBackendCalls;
use Tests\TestCase;

/**
 * 打刻4ツールの時刻指定(punched_at・work_date)。変更セット 20261224-punch-time-specified 決定7。
 * 時刻を省略したときは従来どおり /attendance/* を呼び、指定したときだけ POST /attendance-punches を呼ぶ。
 */
class TimedPunchToolTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RecordsBackendCalls, RefreshDatabase;

    private const PUNCH_ID = '0190a1b2-0000-7000-8000-000000000101';

    private const PUNCH = ['id' => self::PUNCH_ID, 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T09:00:00+09:00', 'is_time_specified' => true];

    /** attendance.entry を持たない会社の /access/me(打刻は使えるが、時刻指定は使えない)。 */
    private const CLOCK_ONLY_FEATURES = ['attendance', 'attendance.clock'];

    private function fakePunchRecord(): void
    {
        $this->fakeBackend(['*/attendance-punches' => Http::response(self::PUNCH, 201)]);
    }

    public function test_without_punched_at_clock_in_is_recorded_at_the_server_time_as_before(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 'x', 'type' => 'clock_in'], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->callDirect('clock_in'));

        $this->assertSame(['id' => 'x', 'type' => 'clock_in'], $result);
        $this->assertSame([['method' => 'POST', 'path' => '/attendance/clock-in', 'query' => [], 'body' => []]], $this->backendCalls());
    }

    public function test_with_punched_at_clock_in_is_recorded_as_a_time_specified_punch_with_the_offset_date(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->callDirect('clock_in', ['punched_at' => '2026-12-24T09:00:00+09:00']));

        $this->assertSame([[
            'method' => 'POST',
            'path' => '/attendance-punches',
            'query' => [],
            'body' => ['work_date' => '2026-12-24', 'punch_type' => 'clock_in', 'punched_at' => '2026-12-24T09:00:00+09:00'],
        ]], $this->backendCalls());
        $this->assertSame(self::PUNCH, $result['punch']);
        $this->assertSame(RecordTimedPunch::MESSAGE, $result['message']);
        $this->assertStringContainsString('get_my_attendance_day', $result['message']);
        $this->assertStringContainsString('提出済みの月は反映されない', $result['message']);

        $log = McpAuditLog::query()->where('tool_name', 'clock_in')->latest('id')->first();
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $log->result);
    }

    public function test_an_explicit_work_date_is_sent_as_given(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->callDirect('clock_out', ['punched_at' => '2026-12-24T00:30:00+09:00', 'work_date' => '2026-12-23']));

        $calls = $this->backendCallsTo('POST', '/attendance-punches');
        $this->assertCount(1, $calls);
        $this->assertSame(['work_date' => '2026-12-23', 'punch_type' => 'clock_out', 'punched_at' => '2026-12-24T00:30:00+09:00'], $calls[0]['body']);
    }

    public function test_each_break_tool_sends_its_own_punch_type(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->executeDeferred('start_break', ['punched_at' => '2026-12-24T12:00:00+09:00']));
        $this->decodeOk($this->executeDeferred('end_break', ['punched_at' => '2026-12-24T13:00:00Z']));

        $types = array_map(fn (array $call) => [$call['body']['punch_type'], $call['body']['work_date']], $this->backendCallsTo('POST', '/attendance-punches'));
        $this->assertSame([['break_start', '2026-12-24'], ['break_end', '2026-12-24']], $types);
    }

    public function test_a_time_without_an_offset_is_rejected_before_calling_backend(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('clock_in', ['punched_at' => '2026-12-24T09:00:00']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString(OffsetDateTime::MESSAGE, $result['text']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_work_date_without_punched_at_is_rejected(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('clock_in', ['work_date' => '2026-12-24']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('punched_at', $result['text']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_malformed_work_date_is_rejected(): void
    {
        $this->fakeAccess();
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('clock_in', ['punched_at' => '2026-12-24T09:00:00+09:00', 'work_date' => '2026/12/24']);

        $this->assertTrue($result['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_company_without_attendance_entry_gets_a_notice_and_nothing_is_recorded(): void
    {
        $this->fakeAccess(features: self::CLOCK_ONLY_FEATURES);
        $this->fakePunchRecord();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('clock_in', ['punched_at' => '2026-12-24T09:00:00+09:00']);

        $this->assertFalse($result['isError'], $result['text']);
        $this->assertStringContainsString('時刻を指定した打刻を利用できません', $result['text']);
        $this->assertStringContainsString('記録していません', $result['text']);
        $this->assertSame([], $this->backendCallsTo('POST', '/attendance-punches'));
    }

    public function test_without_punched_at_clock_in_still_works_for_a_company_without_attendance_entry(): void
    {
        $this->fakeAccess(features: self::CLOCK_ONLY_FEATURES);
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 'x'], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->callDirect('clock_in'));

        $this->assertCount(1, $this->backendCallsTo('POST', '/attendance/clock-in'));
    }

    public function test_a_backend_refusal_for_a_future_time_is_returned_with_its_message(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance-punches' => Http::response(['message' => '未来の時刻は指定できません。'], 422)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('clock_in', ['punched_at' => '2099-01-01T09:00:00+09:00']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('HTTP 422', $result['text']);
        $this->assertStringContainsString('未来の時刻は指定できません。', $result['text']);
    }

    public function test_the_tool_descriptions_mention_the_offset_and_the_profile_timezone(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $byName = array_column(json_decode(json_encode($this->searchTools('打刻')), true), null, 'name');

        $this->assertStringContainsString('オフセット必須', $byName['start_break']['description']);
        $this->assertStringContainsString('get_my_profile', $byName['start_break']['description']);
    }
}
