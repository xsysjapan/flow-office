<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\BackendLinkStoppedException;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * 月次勤怠下書きへの一括反映(AttendanceDraftDayApplier)で、backendの応答がタイムアウトしたときの結果。
 *
 * - 書き込み(POST/PUT)のタイムアウトは、その日を UNKNOWN_RESULT(実行済みの可能性がある)にして以降の日を止め、
 *   残りは NOT_ATTEMPTED にする。REJECTED(業務ルール等の拒否)に化けさせない。
 * - 読み取り(GET /auth/me・months)のタイムアウトは、日ごとの結果にせずツール全体のエラーにする(操作は変更していない)。
 * - UNKNOWN_RESULT・NOT_ATTEMPTED を含む結果は冪等キーにキャッシュしない(再実行で同じ結果を返さない)。
 */
class AttendanceDraftWriteTimeoutTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RefreshDatabase;

    private const RESULT_UNKNOWN_MESSAGE = 'flow-officeの応答がタイムアウトしました。この日の反映は実行済みの可能性があります。再実行する前に現在の日次勤怠を確認してください。';

    private const NOT_ATTEMPTED_MESSAGE = '前の日の応答がなかったため処理していません。';

    private const READ_TIMEOUT_MESSAGE = 'flow-officeの応答がタイムアウトしました。操作は変更していません。再試行できます。';

    private const INTEGRATION_DISABLED_NOT_ATTEMPTED_MESSAGE = '連携が無効化されているため処理していません。';

    private const WRITE_TIMEOUT_MESSAGE = 'flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。';

    /** @var string[] 日次勤怠の作成(POST)でタイムアウトさせる日付 */
    private array $timeoutDates = [];

    /** @var array<string, int> 日付 => 422で拒否させるとき true */
    private array $rejectDates = [];

    /** @var string[] 日次勤怠の作成で連携が無効化されていたことにする日付(契約フィクスチャの403) */
    private array $disabledDates = [];

    private MonthlyAttendanceDraft $draft;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->actingAsLinkedUser(['attendance:self:read', 'attendance:self:update']);
        $this->draft = $this->createDraft($user, MonthlyDraftStatus::DRAFT, '2026-11');
        $this->fakeAccess();
        $this->fakeBackend([
            '*/auth/me' => Http::response(['id' => 42, 'timezone' => 'Asia/Tokyo'], 200),
            '*/attendance/months/2026-11' => Http::response(['days' => []], 200),
            '*/attendance/days' => function (HttpRequest $request) {
                $date = $request->data()['work_date'] ?? null;
                if (in_array($date, $this->timeoutDates, true)) {
                    throw new ConnectionException('timeout');
                }
                if (in_array($date, $this->disabledDates, true)) {
                    $fixture = ContractFixtures::response('access_me__integration_disabled');

                    return Http::response($fixture['body'], $fixture['status']);
                }
                if (isset($this->rejectDates[$date])) {
                    return Http::response(['message' => '勤務時間が不正です。'], 422);
                }

                return Http::response(['id' => 501, 'work_date' => $date], 201);
            },
        ]);
    }

    /** @return array{isError: bool, text: string} */
    private function callTool(string $name, array $arguments): array
    {
        app()->forgetScopedInstances();

        return $this->executeDeferred($name, $arguments);
    }

    /** @return array<int, array<string, mixed>> */
    private function days(string ...$dates): array
    {
        return array_map(fn (string $date) => ['date' => $date, 'startTime' => '09:00', 'endTime' => '18:00', 'breaks' => []], $dates);
    }

    /** @return array<string, mixed> */
    private function bulk(array $days, int $expectedVersion = 1, ?string $idempotencyKey = null): array
    {
        $arguments = ['draft_id' => $this->draft->id, 'expected_version' => $expectedVersion, 'days' => $days];
        if ($idempotencyKey !== null) {
            $arguments['idempotency_key'] = $idempotencyKey;
        }

        return $this->decodeOk($this->callTool('bulk_update_attendance_days', $arguments));
    }

    /** 送信したPOST(日次勤怠の作成)のうち、指定日付のもの数。 */
    private function postCountFor(string $date): int
    {
        return $this->backendRequests('POST')
            ->filter(fn ($pair) => str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/attendance/days'))
            ->filter(fn ($pair) => ($pair[0]->data()['work_date'] ?? null) === $date)
            ->count();
    }

    public function test_a_write_timeout_is_unknown_result_and_the_remaining_days_are_not_attempted(): void
    {
        $this->timeoutDates = ['2026-11-02'];

        $result = $this->bulk($this->days('2026-11-01', '2026-11-02', '2026-11-03'));

        $this->assertSame('PARTIALLY_ACCEPTED', $result['status']);
        $this->assertSame([
            ['date' => '2026-11-01', 'status' => 'ACCEPTED', 'errors' => []],
            ['date' => '2026-11-02', 'status' => 'UNKNOWN_RESULT', 'errors' => [['code' => 'RESULT_UNKNOWN', 'message' => self::RESULT_UNKNOWN_MESSAGE]]],
            ['date' => '2026-11-03', 'status' => 'NOT_ATTEMPTED', 'errors' => [['code' => 'NOT_ATTEMPTED', 'message' => self::NOT_ATTEMPTED_MESSAGE]]],
        ], $result['results']);

        // 結果不明の日の次の日は、書き込みを送っていない。
        $this->assertSame(0, $this->postCountFor('2026-11-03'));
    }

    public function test_a_write_timeout_is_never_reported_as_rejected(): void
    {
        $this->timeoutDates = ['2026-11-01'];

        $result = $this->bulk($this->days('2026-11-01', '2026-11-02'));

        $statuses = array_column($result['results'], 'status');
        $this->assertNotContains('REJECTED', $statuses);
        $this->assertSame(['UNKNOWN_RESULT', 'NOT_ATTEMPTED'], $statuses);
    }

    public function test_the_draft_needs_review_after_an_unknown_result(): void
    {
        $this->timeoutDates = ['2026-11-02'];

        $this->bulk($this->days('2026-11-01', '2026-11-02', '2026-11-03'));

        $this->draft->refresh();
        $this->assertSame(MonthlyDraftStatus::NEEDS_REVIEW, $this->draft->status);
        $this->assertSame(2, $this->draft->version);
    }

    public function test_a_rejection_is_recorded_per_day_and_does_not_stop_the_remaining_days(): void
    {
        // 業務ルール等の拒否(422)は従来どおり日ごとのREJECTEDで、次の日は処理する(止めるのは結果不明のときだけ)。
        $this->rejectDates = ['2026-11-02' => true];

        $result = $this->bulk($this->days('2026-11-01', '2026-11-02', '2026-11-03'));

        $this->assertSame('PARTIALLY_ACCEPTED', $result['status']);
        $this->assertSame(['ACCEPTED', 'REJECTED', 'ACCEPTED'], array_column($result['results'], 'status'));
        $this->assertSame('DOMAIN_RULE_VIOLATION', $result['results'][1]['errors'][0]['code']);
        $this->assertSame(1, $this->postCountFor('2026-11-03'));
    }

    public function test_a_read_timeout_on_the_profile_is_a_tool_error_and_changes_nothing(): void
    {
        $this->fakeBackend(['*/auth/me' => fn () => throw new ConnectionException('timeout')]);

        $result = $this->callTool('bulk_update_attendance_days', ['draft_id' => $this->draft->id, 'expected_version' => 1, 'days' => $this->days('2026-11-01')]);

        $this->assertTrue($result['isError']);
        $this->assertSame(self::READ_TIMEOUT_MESSAGE, $result['text']);
        $this->assertSame(0, $this->backendRequests('POST')->count());
        $this->assertSame(1, $this->draft->fresh()->version);
    }

    public function test_a_read_timeout_on_the_month_is_a_tool_error_and_changes_nothing(): void
    {
        $this->fakeBackend(['*/attendance/months/2026-11' => fn () => throw new ConnectionException('timeout')]);

        $result = $this->callTool('create_attendance_day_draft', ['draft_id' => $this->draft->id, 'expected_version' => 1, 'day' => $this->days('2026-11-01')[0]]);

        $this->assertTrue($result['isError']);
        $this->assertSame(self::READ_TIMEOUT_MESSAGE, $result['text']);
        $this->assertSame(0, $this->backendRequests('POST')->count());
        $this->assertSame(1, $this->draft->fresh()->version);
    }

    public function test_the_single_day_tool_reports_a_write_timeout_as_unknown_result(): void
    {
        $this->timeoutDates = ['2026-11-01'];

        $result = $this->decodeOk($this->callTool('create_attendance_day_draft', [
            'draft_id' => $this->draft->id,
            'expected_version' => 1,
            'day' => $this->days('2026-11-01')[0],
        ]));

        $this->assertSame('UNKNOWN_RESULT', $result['results'][0]['status']);
        $this->assertSame(self::RESULT_UNKNOWN_MESSAGE, $result['results'][0]['errors'][0]['message']);
    }

    public function test_a_result_with_an_unknown_result_is_not_cached_for_the_idempotency_key(): void
    {
        $this->timeoutDates = ['2026-11-02'];
        $first = $this->bulk($this->days('2026-11-01', '2026-11-02'), 1, 'key-unknown');
        $this->assertSame('UNKNOWN_RESULT', $first['results'][1]['status']);
        $sentForSecondDayBefore = $this->postCountFor('2026-11-02');

        // backendが回復した後に同じキーで再実行すると、キャッシュの結果ではなく新しく処理される(2日目が実際に送られる)。
        $this->timeoutDates = [];
        $second = $this->bulk($this->days('2026-11-01', '2026-11-02'), 2, 'key-unknown');

        $this->assertSame(['ACCEPTED', 'ACCEPTED'], array_column($second['results'], 'status'));
        $this->assertSame($sentForSecondDayBefore + 1, $this->postCountFor('2026-11-02'));
    }

    public function test_a_fully_accepted_result_is_cached_for_the_idempotency_key(): void
    {
        $first = $this->bulk($this->days('2026-11-01'), 1, 'key-ok');
        $this->assertSame('ACCEPTED', $first['status']);
        $sentBefore = $this->backendRequests('POST')->count();

        // 同じキーの再実行は、キャッシュの結果を返し、backendへ送らない(版の照合もしない)。
        $second = $this->bulk($this->days('2026-11-01'), 1, 'key-ok');

        $this->assertSame($first['results'], $second['results']);
        $this->assertSame($sentBefore, $this->backendRequests('POST')->count());
    }

    public function test_a_write_rejected_by_integration_disabled_is_rejected_with_its_own_code_and_the_remaining_days_are_not_attempted(): void
    {
        $this->disabledDates = ['2026-11-02'];

        $result = $this->bulk($this->days('2026-11-01', '2026-11-02', '2026-11-03'));

        $this->assertSame('PARTIALLY_ACCEPTED', $result['status']);
        $this->assertSame([
            ['date' => '2026-11-01', 'status' => 'ACCEPTED', 'errors' => []],
            ['date' => '2026-11-02', 'status' => 'REJECTED', 'errors' => [['code' => 'INTEGRATION_DISABLED', 'message' => BackendLinkStoppedException::INTEGRATION_DISABLED_MESSAGE]]],
            ['date' => '2026-11-03', 'status' => 'NOT_ATTEMPTED', 'errors' => [['code' => 'NOT_ATTEMPTED', 'message' => self::INTEGRATION_DISABLED_NOT_ATTEMPTED_MESSAGE]]],
        ], $result['results']);

        // 無効化は実行されていないことが確定しているため、UNKNOWN_RESULT にしない。次の日は書き込みを送らない。
        $this->assertNotContains('UNKNOWN_RESULT', array_column($result['results'], 'status'));
        $this->assertSame(0, $this->postCountFor('2026-11-03'));

        $this->draft->refresh();
        $this->assertSame(MonthlyDraftStatus::NEEDS_REVIEW, $this->draft->status);
        $this->assertSame(2, $this->draft->version);
    }

    public function test_a_result_stopped_by_integration_disabled_is_not_cached_for_the_idempotency_key(): void
    {
        $this->disabledDates = ['2026-11-02'];
        $first = $this->bulk($this->days('2026-11-01', '2026-11-02'), 1, 'key-disabled');
        $this->assertSame('INTEGRATION_DISABLED', $first['results'][1]['errors'][0]['code']);
        $sentForSecondDayBefore = $this->postCountFor('2026-11-02');

        // 有効化された後に同じキーで再実行すると、キャッシュの結果ではなく新しく処理される(2日目が実際に送られる)。
        $this->disabledDates = [];
        $second = $this->bulk($this->days('2026-11-01', '2026-11-02'), 2, 'key-disabled');

        $this->assertSame(['ACCEPTED', 'ACCEPTED'], array_column($second['results'], 'status'));
        $this->assertSame($sentForSecondDayBefore + 1, $this->postCountFor('2026-11-02'));
    }
}
