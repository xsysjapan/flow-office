<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesContractBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * get_my_work_schedule・get_my_calendar が呼ぶbackendの勤務予定(GET /employee-calendar-entries)の呼び方。
 * 応答は backend の契約フィクスチャ(employee_calendar_entries__limited_token)から作る(手書きの応答を使わない)。
 */
class CalendarToolsTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    private const USER = '0190a1b2-0000-7000-8000-000000000007';

    private const CONTRACT = 'employee_calendar_entries__limited_token';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00', 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** 遅延ロードのツールは execute_tools 経由で呼ぶ。 */
    private function executeOne(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]]]);
        $response->assertOk();

        return json_decode($this->rpcBody($response)['result']['content'][0]['text'], true)['results'][0];
    }

    /** 本人(/auth/me)と勤務予定の契約応答を用意する。 */
    private function fakeSelfAndSchedule(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/auth/me' => Http::response(['id' => self::USER], 200)]);
        $this->fakeBackendFromContract(self::CONTRACT, [1 => self::USER]);
    }

    /** @return array<string, string> 送信した /employee-calendar-entries のクエリ */
    private function sentScheduleQuery(): array
    {
        $sent = Http::recorded(fn ($request) => str_contains($request->url(), '/employee-calendar-entries'));
        $this->assertCount(1, $sent, '勤務予定のAPIが1回呼ばれていない');

        parse_str((string) parse_url($sent->first()[0]->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_work_schedule_calls_employee_calendar_entries_with_the_contract_request(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_work_schedule', ['from' => '2026-11-01', 'to' => '2026-11-03']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        // 契約フィクスチャの request(user_id=本人・from・to)と送信したリクエストが完全一致する。
        $this->assertSentMatchesContract(self::CONTRACT);
        $this->assertSame(['user_id' => self::USER, 'from' => '2026-11-01', 'to' => '2026-11-03'], $this->sentScheduleQuery());
        $this->assertFalse($this->wasSent('GET', '/employee-shift-assignments'));
    }

    public function test_work_schedule_returns_the_entries_of_the_contract_response(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_work_schedule', ['from' => '2026-11-01', 'to' => '2026-11-03']);

        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], array_column($payload['data'], 'work_date'));
        $this->assertSame(self::USER, $payload['data'][0]['user_id']);
    }

    public function test_calendar_defaults_to_the_current_year_of_the_employee_entries(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_calendar', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        // 今日は 2026-12-20 に固定しているため、既定は 2026 年の 1/1〜12/31。
        $this->assertSame(['user_id' => self::USER, 'from' => '2026-01-01', 'to' => '2026-12-31'], $this->sentScheduleQuery());
        $this->assertFalse($this->wasSent('GET', '/work-calendars'));
    }

    public function test_calendar_uses_the_given_year(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_calendar', ['year' => '2025']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSame(['user_id' => self::USER, 'from' => '2025-01-01', 'to' => '2025-12-31'], $this->sentScheduleQuery());
    }

    public function test_calendar_response_has_the_contract_shape(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_calendar', ['year' => '2026']);

        $payload = json_decode($result['content'][0]['text'], true);
        $contract = ContractFixtures::response(self::CONTRACT, [1 => self::USER]);
        $this->assertSame(array_keys($contract['body']), array_keys($payload));
        $this->assertSame(array_keys($contract['body']['data'][0]), array_keys($payload['data'][0]));
    }

    /** @return array<string, array{0: string}> 不正な year */
    public static function invalidYears(): array
    {
        return [
            'three digits' => ['202'],
            'five digits' => ['20261'],
            'letters' => ['abcd'],
        ];
    }

    #[DataProvider('invalidYears')]
    public function test_calendar_rejects_a_year_that_is_not_four_digits_without_calling_backend(string $year): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_calendar', ['year' => $year]);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertFalse($this->wasSent('GET', '/employee-calendar-entries'));
    }

    public function test_both_tools_are_refused_without_the_schedule_scope(): void
    {
        $this->fakeSelfAndSchedule();
        $this->actingAsLinkedUser(['attendance:self:read']);

        $calendar = $this->executeOne('get_my_calendar', []);
        $schedule = $this->executeOne('get_my_work_schedule', ['from' => '2026-11-01', 'to' => '2026-11-03']);

        $this->assertTrue($calendar['isError'] ?? false);
        $this->assertTrue($schedule['isError'] ?? false);
        $this->assertFalse($this->wasSent('GET', '/employee-calendar-entries'));
    }
}
