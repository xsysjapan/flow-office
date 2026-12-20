<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\MonthlyDraft\SubmitMonthlyAttendanceTool;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * submit_monthly_attendance ツール(薄いアダプタ)。backendの422(承認者の検証失敗)に候補から選び直す案内を付けることを確かめる。
 */
class SubmitMonthlyAttendanceToolTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const SUBMIT_PATH = '*/attendance/months/2026-11/submit';

    private const HINT = '承認者は`list_approver_candidates`で調べた候補のIDから選び直してください。';

    private function callSubmit(array $arguments): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_monthly_attendance', 'arguments' => (object) $arguments]]);
    }

    private function readyDraftFor(McpUser $user): MonthlyAttendanceDraft
    {
        return MonthlyAttendanceDraft::query()->create([
            'user_id' => $user->getKey(),
            'target_month' => '2026-11',
            'status' => MonthlyDraftStatus::READY_TO_SUBMIT,
            'created_by_user_id' => $user->getKey(),
        ]);
    }

    public function test_appends_the_candidate_hint_when_backend_rejects_the_approver_with_422(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::SUBMIT_PATH => Http::response([
            'message' => '承認者に指定できない社員です。',
            'errors' => ['approver_user_id' => ['承認者に指定できない社員です。']],
        ], 422)]);
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->readyDraftFor($user);

        $response = $this->callSubmit(['draft_id' => $draft->id, 'approver_user_id' => self::APPROVER]);

        $response->assertOk();
        $result = $this->rpcBody($response)['result'];
        $this->assertTrue($result['isError']);
        $this->assertSame('承認者に指定できない社員です。 '.self::HINT, $result['content'][0]['text']);
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $draft->fresh()->status);
    }

    public function test_keeps_the_backend_message_without_the_hint_for_other_422_errors(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::SUBMIT_PATH => Http::response([
            'message' => '締め済みの月です。',
            'errors' => ['target_month' => ['締め済みです。']],
        ], 422)]);
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->readyDraftFor($user);

        $result = $this->rpcBody($this->callSubmit(['draft_id' => $draft->id, 'approver_user_id' => self::APPROVER]))['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('flow-office APIエラー(HTTP 422): 締め済みの月です。', $result['content'][0]['text']);
        $this->assertStringNotContainsString(self::HINT, $result['content'][0]['text']);
    }

    public function test_sends_the_approver_as_the_uuid_string_chosen_from_the_candidates(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::SUBMIT_PATH => Http::response(['id' => 900, 'status' => 'submitted'], 200)]);
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->readyDraftFor($user);

        $result = $this->rpcBody($this->callSubmit(['draft_id' => $draft->id, 'approver_user_id' => self::APPROVER]))['result'];

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/attendance/months/2026-11/submit')
            && $request['approver_user_id'] === self::APPROVER);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);

        // 応答の draft は従来どおり全列(toArray相当)で、提出後の値(status=submitted・submitted_at)を含む。
        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame('submitted', $payload['draft']['status']);
        $this->assertSame($user->getKey(), $payload['draft']['user_id']);
        $this->assertArrayHasKey('created_by_user_id', $payload['draft']);
        $this->assertNotNull($payload['draft']['submitted_at']);
    }

    public function test_rejects_an_approver_that_is_not_a_uuid_without_calling_backend(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::SUBMIT_PATH => Http::response(['id' => 900, 'status' => 'submitted'], 200)]);
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->readyDraftFor($user);

        $result = $this->rpcBody($this->callSubmit(['draft_id' => $draft->id, 'approver_user_id' => '田中 太郎']))['result'];

        $this->assertTrue($result['isError']);
        $this->assertSame('承認者IDが不正です。`list_approver_candidates`で調べた候補のIDを指定してください', $result['content'][0]['text']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/attendance/months/2026-11/submit'));
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $draft->fresh()->status);
    }

    public function test_an_empty_approver_is_treated_as_no_approver_and_the_key_is_not_sent(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::SUBMIT_PATH => Http::response(['id' => 900, 'status' => 'submitted'], 200)]);
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->readyDraftFor($user);

        $result = $this->rpcBody($this->callSubmit(['draft_id' => $draft->id, 'approver_user_id' => '']))['result'];

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/attendance/months/2026-11/submit')
            && ! array_key_exists('approver_user_id', $request->data()));
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);
    }

    public function test_the_approver_schema_is_a_nullable_uuid_string(): void
    {
        $property = (new SubmitMonthlyAttendanceTool)->toArray()['inputSchema']['properties']['approver_user_id'];

        $this->assertSame(['string', 'null'], $property['type']);
        $this->assertSame('uuid', $property['format']);
    }
}
