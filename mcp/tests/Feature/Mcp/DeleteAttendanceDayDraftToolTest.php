<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * delete_attendance_day_draft(薄いアダプタ)。attendance_day_id はUUID(attendance_days.id)。
 * 不正な値は backend を呼ばずに検証エラーにする。
 */
class DeleteAttendanceDayDraftToolTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private const DAY_ID = '0190a1b2-0000-7000-8000-000000000123';

    private const DELETE_PATH = '*/attendance/days/*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAccess();
        $this->fakeBackend([self::DELETE_PATH => Http::response(null, 204)]);
    }

    /** 直接公開のツール(破壊的操作)なので tools/call で直接呼ぶ。 */
    private function callDelete(array $arguments): array
    {
        $response = $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'delete_attendance_day_draft',
            'arguments' => (object) $arguments,
        ]]);
        $response->assertOk();

        return $this->rpcBody($response)['result'];
    }

    /** @return HttpRequest[] backend へ送った DELETE 要求 */
    private function sentDeletes(): array
    {
        return array_map(fn ($pair) => $pair[0], $this->backendRequests('DELETE')->values()->all());
    }

    public function test_deletes_the_attendance_day_by_uuid_and_passes_the_reason(): void
    {
        $this->actingAsLinkedUser(['attendance:self:update']);

        $result = $this->callDelete(['attendance_day_id' => self::DAY_ID, 'reason' => '打刻の誤登録']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $deletes = $this->sentDeletes();
        $this->assertCount(1, $deletes);
        $this->assertStringEndsWith('/attendance/days/'.self::DAY_ID, $deletes[0]->url());
        $this->assertSame(['reason' => '打刻の誤登録'], $deletes[0]->data());
    }

    public function test_the_uuid_id_is_sent_as_a_string_path_segment(): void
    {
        $this->actingAsLinkedUser(['attendance:self:update']);

        $this->callDelete(['attendance_day_id' => self::DAY_ID, 'reason' => '重複']);

        $deletes = $this->sentDeletes();
        $this->assertCount(1, $deletes);
        $this->assertStringEndsWith('/attendance/days/'.self::DAY_ID, parse_url($deletes[0]->url(), PHP_URL_PATH));
    }

    /** @return array<string, array{0: mixed}> */
    public static function nonUuidIds(): array
    {
        return [
            'integer' => [123],
            'numeric string' => ['123'],
            'plain text' => ['abc'],
            'uuid with a trailing slash segment' => ['0190a1b2-0000-7000-8000-000000000123/../x'],
        ];
    }

    #[DataProvider('nonUuidIds')]
    public function test_a_value_that_is_not_a_uuid_is_rejected_without_calling_backend($id): void
    {
        $this->actingAsLinkedUser(['attendance:self:update']);

        $result = $this->callDelete(['attendance_day_id' => $id, 'reason' => '誤登録']);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertCount(0, $this->sentDeletes());
    }

    public function test_reason_is_required_and_backend_is_not_called_without_it(): void
    {
        $this->actingAsLinkedUser(['attendance:self:update']);

        $result = $this->callDelete(['attendance_day_id' => self::DAY_ID]);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertCount(0, $this->sentDeletes());
    }

    public function test_it_is_refused_without_the_attendance_self_update_scope(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);

        // 直接公開ツールの許可外は JSON-RPC のエラーで拒否される(TokenScopesTest の clock_in と同じ扱い)。
        $response = $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'delete_attendance_day_draft',
            'arguments' => (object) ['attendance_day_id' => self::DAY_ID, 'reason' => '誤登録'],
        ]]);

        $response->assertJsonPath('error.code', -32602);
        $this->assertCount(0, $this->sentDeletes());
    }
}
