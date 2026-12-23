<?php

namespace Tests\Feature\Console;

use App\Mcp\Support\IntegrationRevocationNotifier;
use App\Models\PendingIntegrationRevocation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * mcp:retry-revocation-notices(失効通知の再送)。送信・削除・バックオフ・上限12回での破棄・422の破棄・期限前は送らないこと。
 */
class RetryRevocationNoticesTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE_URL = 'http://backend.test/api/integrations/mcp-link/revoke';

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-23 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function pending(array $overrides = []): PendingIntegrationRevocation
    {
        return PendingIntegrationRevocation::query()->create([
            'integration_id' => 'integ-1',
            'owner_email' => 'taro@example.com',
            'reason' => 'token_revoked',
            'replaced_by' => null,
            'attempts' => 1,
            'next_attempt_at' => now()->subMinute(),
            'last_status' => 503,
            ...$overrides,
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, Request> */
    private function notices()
    {
        return Http::recorded(fn (Request $request) => $request->url() === self::NOTICE_URL)->map(fn ($pair) => $pair[0]);
    }

    public function test_the_command_is_scheduled_every_five_minutes(): void
    {
        $event = collect(Schedule::events())->first(fn ($e) => str_contains((string) $e->command, 'mcp:retry-revocation-notices'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    public function test_a_delivered_row_is_sent_with_the_contract_body_and_deleted(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => Http::response(null, 204)]);
        $this->pending(['reason' => 'replaced', 'replaced_by' => 'integ-new', 'integration_id' => 'integ-old']);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $this->assertCount(1, $this->notices());
        $this->assertSame([
            'integration_id' => 'integ-old',
            'reason' => 'replaced',
            'owner_email' => 'taro@example.com',
            'replaced_by' => 'integ-new',
        ], $this->notices()->first()->data());
        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    public function test_rows_not_yet_due_are_not_sent(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => Http::response(null, 204)]);
        $row = $this->pending(['next_attempt_at' => now()->addMinute()]);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $this->assertCount(0, $this->notices());
        $this->assertSame(1, PendingIntegrationRevocation::query()->whereKey($row->getKey())->count());
    }

    public function test_a_failed_retry_increments_attempts_and_backs_off(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => Http::response(['message' => 'x'], 503)]);
        $row = $this->pending(['attempts' => 1]);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $row->refresh();
        $this->assertSame(2, $row->attempts);
        $this->assertSame(503, $row->last_status);
        $this->assertEquals(now()->addSeconds(600), $row->next_attempt_at);
    }

    public function test_the_twelfth_failed_attempt_discards_the_row(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => Http::response(['message' => 'x'], 429)]);
        $row = $this->pending(['attempts' => 11]);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $this->assertSame(0, PendingIntegrationRevocation::query()->whereKey($row->getKey())->count());
        $this->assertCount(1, $this->notices());
    }

    public function test_a_422_discards_the_row_without_retrying(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => Http::response(['message' => 'invalid'], 422)]);
        $this->pending(['attempts' => 1]);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    public function test_a_timeout_is_kept_for_retry(): void
    {
        Http::fake(['*/integrations/mcp-link/revoke' => function () {
            throw new \Illuminate\Http\Client\ConnectionException('Operation timed out');
        }]);
        $row = $this->pending(['attempts' => 3, 'last_status' => null]);

        $this->artisan('mcp:retry-revocation-notices')->assertSuccessful();

        $row->refresh();
        $this->assertSame(4, $row->attempts);
        $this->assertNull($row->last_status);
    }

    public function test_backoff_is_five_minutes_doubling_and_capped_at_one_hour(): void
    {
        $this->assertSame(300, IntegrationRevocationNotifier::backoffSeconds(1));
        $this->assertSame(600, IntegrationRevocationNotifier::backoffSeconds(2));
        $this->assertSame(1200, IntegrationRevocationNotifier::backoffSeconds(3));
        $this->assertSame(2400, IntegrationRevocationNotifier::backoffSeconds(4));
        $this->assertSame(3600, IntegrationRevocationNotifier::backoffSeconds(5));
        $this->assertSame(3600, IntegrationRevocationNotifier::backoffSeconds(12));
    }

    public function test_max_attempts_is_twelve(): void
    {
        $this->assertSame(12, IntegrationRevocationNotifier::MAX_ATTEMPTS);
    }
}
