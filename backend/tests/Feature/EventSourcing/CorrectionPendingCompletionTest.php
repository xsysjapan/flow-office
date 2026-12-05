<?php

namespace Tests\Feature\EventSourcing;

use App\Models\PaidLeaveGrantRule;
use App\Services\EventSourcing\CorrectionPendingService;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 補正待ちの判定の記録(完了の永続化・TTL・ロック・例外時)。`CorrectionPendingService`(中2)。
 * 旧形式の行は、イベントを作らない付与ルール(paid_leave_grant_rules の整数IDの行)で作る。
 */
class CorrectionPendingCompletionTest extends TestCase
{
    use RefreshDatabase;

    /** 検出器が読む表(走査の問い合わせを数える対象。キャッシュの table などは含めない)。 */
    private const DETECTOR_TABLES = '/\b(stored_events|paid_leave_grant_rules|special_leave_grant_rules|special_leave_types)\b/';

    /** 判定の間に発行された、検出器が読む表への問い合わせの数(0なら走査していない)。 */
    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // キャッシュの読み書き(CI の既定は database ストア)は数えない。array に固定し、Cache::lock も array で動かす。
        config(['cache.default' => 'array']);
        DB::listen(function (QueryExecuted $query): void {
            if (preg_match(self::DETECTOR_TABLES, $query->sql) === 1) {
                $this->queries++;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): CorrectionPendingService
    {
        return app(CorrectionPendingService::class);
    }

    private function insertLegacyGrantRule(): void
    {
        DB::table('paid_leave_grant_rules')->insert([
            'id' => '900', 'name' => '旧形式の行', 'work_style_id' => null, 'min_attendance_rate' => 80,
            'first_grant_after_months' => 6, 'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH,
            'is_active' => true, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00',
        ]);
    }

    private function removeLegacyGrantRule(): void
    {
        DB::table('paid_leave_grant_rules')->where('id', '900')->delete();
    }

    public function test_a_complete_result_is_persisted_and_later_calls_do_not_scan(): void
    {
        $this->assertFalse($this->service()->isPending());
        $this->assertTrue(Cache::has(CorrectionPendingService::COMPLETE_KEY), '全検出器が0なら完了を永続化する');

        $this->queries = 0;
        $this->assertFalse($this->service()->isPending());
        $this->assertFalse($this->service()->isPending());
        $this->assertSame(0, $this->queries, '完了の後は検出器を走査しない');
    }

    public function test_a_pending_result_is_kept_for_the_ttl_and_then_checked_again(): void
    {
        Carbon::setTestNow('2026-11-29 10:00:00');
        $this->insertLegacyGrantRule();
        $this->assertTrue($this->service()->isPending());
        $this->assertFalse(Cache::has(CorrectionPendingService::COMPLETE_KEY), '保留ありは完了として記録しない');

        $this->removeLegacyGrantRule();
        $this->queries = 0;
        $this->assertTrue($this->service()->isPending(), 'TTL の間は保存された結果を使う');
        $this->assertSame(0, $this->queries);

        Carbon::setTestNow('2026-11-29 10:01:01');
        $this->assertFalse($this->service()->isPending(), 'TTL を過ぎたら再判定する');
        $this->assertGreaterThan(0, $this->queries);
        $this->assertTrue(Cache::has(CorrectionPendingService::COMPLETE_KEY));
    }

    public function test_forget_clears_the_completed_record_so_a_new_pending_state_is_found(): void
    {
        $this->assertFalse($this->service()->isPending());

        $this->insertLegacyGrantRule();
        $this->queries = 0;
        $this->assertFalse($this->service()->isPending(), '完了の記録が残る間は、新しい旧形式の行を見つけない(走査しない)');
        $this->assertSame(0, $this->queries);

        $this->service()->forget();
        $this->assertTrue($this->service()->isPending(), '移行・補正の終了で記録を消すと、次の判定で見つかる');
    }

    public function test_forget_makes_the_next_judgement_scan_again_in_both_directions(): void
    {
        $this->assertFalse($this->service()->isPending());
        $this->insertLegacyGrantRule();

        $this->assertFalse($this->service()->isPending(), '完了の記録が永続化され、残る間は再判定しない');
        $this->service()->forget();
        $this->assertTrue($this->service()->isPending());

        $this->removeLegacyGrantRule();
        $this->assertTrue($this->service()->isPending(), '保留の判定も記録が残る間は変わらない(forgetするまで)');
        $this->service()->forget();
        $this->assertFalse($this->service()->isPending());
        $this->assertSame(0, DB::table('paid_leave_grant_rules')->count(), 'データは書き換えない(行は消したまま)');
    }

    public function test_a_changed_detector_list_version_forces_a_recheck(): void
    {
        // 検出器の一覧の版が違う(検出器を足した配備の後)記録は使わず、判定し直す。
        Cache::forever(CorrectionPendingService::COMPLETE_KEY, 'an-older-detector-list');
        $this->insertLegacyGrantRule();

        $this->assertTrue($this->service()->isPending());
    }

    public function test_while_another_request_recalculates_the_stale_value_is_used_without_scanning(): void
    {
        Carbon::setTestNow('2026-11-29 10:00:00');
        $this->insertLegacyGrantRule();
        $this->assertTrue($this->service()->isPending());

        // TTL を過ぎ、別のリクエストが再計算中(ロックを保持)。待たずに古い値(保留あり)で通す。
        Carbon::setTestNow('2026-11-29 10:05:00');
        $this->removeLegacyGrantRule();
        $lock = Cache::lock(CorrectionPendingService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());

        $this->queries = 0;
        $this->assertTrue($this->service()->isPending());
        $this->assertSame(0, $this->queries, 'ロックを取れない間は走査しない');

        $lock->release();
        $this->assertFalse($this->service()->isPending(), 'ロックが解ければ再計算する');
    }

    public function test_without_a_stored_value_a_request_that_cannot_lock_does_not_scan_and_is_not_blocked(): void
    {
        $this->insertLegacyGrantRule();
        $lock = Cache::lock(CorrectionPendingService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());

        $this->queries = 0;
        $this->assertFalse($this->service()->isPending());
        $this->assertSame(0, $this->queries);
        $this->assertFalse(Cache::has(CorrectionPendingService::CACHE_KEY), 'ロックを取れなかった判定は保存しない');

        $lock->release();
    }

    public function test_a_scan_error_does_not_block_the_requests_and_is_not_recorded_as_complete(): void
    {
        // 検出器の走査が例外を投げる(テーブルが無い)。止めない(false)。完了として記録せず、ロックも解放する。
        Schema::drop('stored_events');

        $this->assertFalse($this->service()->isPending());
        $this->assertFalse(Cache::has(CorrectionPendingService::COMPLETE_KEY));
        $this->assertFalse(Cache::has(CorrectionPendingService::CACHE_KEY));
        $this->assertTrue(Cache::lock(CorrectionPendingService::LOCK_KEY, 5)->get(), '例外の後もロックは解放されている');
    }
}
