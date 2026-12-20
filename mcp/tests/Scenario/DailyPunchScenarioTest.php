<?php

namespace Tests\Scenario;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * S1 日常の打刻。AIが「出勤して」と頼まれ、同日にもう一度出勤を頼まれる流れ。
 * backendの応答は契約フィクスチャ(backend が実際に返した応答)から作る。
 */
class DailyPunchScenarioTest extends TestCase
{
    use CallsMcpTools, FakesContractBackend, RefreshDatabase;

    public function test_clock_in_succeeds_and_a_second_clock_in_the_same_day_tells_the_user_it_is_already_done(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['attendance:self:clock', 'attendance:self:read']);

        // 打刻は直接公開のツール(遅延ロードではない)。
        $this->assertContains('clock_in', $this->directToolNames());

        // 1. 朝の出勤
        $this->fakeBackendFromContract('clock_in__ok', [1 => '0190a1b2-0000-7000-8000-000000000101', 2 => '0190a1b2-0000-7000-8000-000000000102']);
        $started = $this->decodeOk($this->callDirect('clock_in'));

        $this->assertSame('working', $started['status']);
        $this->assertSame('punch', $started['source']);
        $this->assertSame('2026-11-20', $started['work_date']);
        $this->assertSentMatchesContract('clock_in__ok');

        // 2. 同じ日にもう一度出勤を頼まれる(backendが422)。失敗が利用者に伝わる。
        $this->fakeBackendFromContract('clock_in__already_clocked_in');
        $again = $this->callDirect('clock_in');

        $this->assertTrue($again['isError']);
        $this->assertStringContainsString('flow-office APIエラー(HTTP 422)', $again['text']);
        $this->assertStringContainsString('本日は既に出勤処理済みです。', $again['text']);
        $this->assertSentMatchesContract('clock_in__already_clocked_in');
    }
}
