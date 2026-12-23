<?php

namespace Tests\Unit\CompensatoryLeaveAccount;

use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountGrantConfirmed;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountGrantManuallyGranted;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountGrantSynced;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountUnallocatedUsageAllocated;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountUsageConfirmed;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountUsageDesignated;
use App\Domain\CompensatoryLeaveAccount\Support\CompensatoryLeaveUnallocatedTotal;
use Tests\TestCase;

/**
 * 付与が確定した後の未充当の消化の再計画(仕様 決定2・3・4・11)の単体テスト。
 *
 * - 承認済み(confirmed)で未充当が残る消化は、付与が後から確定したときに、利用日の昇順・同日は登録順で、
 *   失効日の近い順(無期限は最後)に部分充当する。1回の再計画は口座単位で1件のイベントになる。
 * - 申請中(designated)は付与へ充当しない(再計画の対象外)。承認(confirmUsage)の時点で既存どおり充当する。
 * - 残数の未充当合計は、申請中は全量・承認済みは記録された未充当量(取消以外)。
 *
 * すべてEvent→Aggregate replay→Commandの結果を検証する(Projection・DBは使わない)。
 */
class CompensatoryUnallocatedReallocationTest extends TestCase
{
    private const USER = 'user-1';

    /** 残数を確かめる日。付与の期限は2026-12-31より前のものを使うため、この日は全て有効。 */
    private const TODAY = '2026-10-20';

    /** 休日出勤日 2026-10-03 の日単位の手動付与(確定済み)。 */
    private function confirmedDaily(string $grantId, float $days, ?string $expiresOn): CompensatoryLeaveAccountGrantManuallyGranted
    {
        return new CompensatoryLeaveAccountGrantManuallyGranted(self::USER, $grantId, '2026-10-03', $days, null, $expiresOn, null);
    }

    /** 休日出勤日 2026-10-03 の時間単位の手動付与(確定済み)。 */
    private function confirmedHourly(string $grantId, int $minutes, ?string $expiresOn): CompensatoryLeaveAccountGrantManuallyGranted
    {
        return new CompensatoryLeaveAccountGrantManuallyGranted(self::USER, $grantId, '2026-10-03', 0.0, $minutes, $expiresOn, null);
    }

    /** 休日出勤日 2026-10-03 の下書き付与(月次未提出)。 */
    private function draftDaily(string $grantId, float $days): CompensatoryLeaveAccountGrantSynced
    {
        return new CompensatoryLeaveAccountGrantSynced(self::USER, $grantId, '2026-10-03', $days, null);
    }

    /** 下書きを確定する(月次提出と同じ`GrantConfirmed`)。 */
    private function confirmGrant(string $grantId, ?string $expiresOn): CompensatoryLeaveAccountGrantConfirmed
    {
        return new CompensatoryLeaveAccountGrantConfirmed(self::USER, $grantId, '2026-10-31 18:00:00', $expiresOn);
    }

    /**
     * @param  list<object>  $events  replayする履歴
     */
    private function aggregate(array $events): CompensatoryLeaveAccountAggregate
    {
        return CompensatoryLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)->given($events)->aggregateRoot();
    }

    /** 日単位の消化を申請する(利用日 2026-10-12)。 */
    private function designateDaily(CompensatoryLeaveAccountAggregate $aggregate, string $usageId, string $requestId, float $days): void
    {
        $aggregate->designateUsage($usageId, $requestId, '2026-10-12', 'full', $days, null);
    }

    /** 記録された再計画イベントを返す(無ければnull)。1回の再計画は1件だけ記録される。 */
    private function reallocationEventOf(CompensatoryLeaveAccountAggregate $aggregate): ?CompensatoryLeaveAccountUnallocatedUsageAllocated
    {
        $events = array_values(array_filter(
            $aggregate->getRecordedEvents(),
            fn (object $event) => $event instanceof CompensatoryLeaveAccountUnallocatedUsageAllocated,
        ));

        $this->assertLessThanOrEqual(1, count($events), '再計画は口座単位で1件だけ記録する');

        return $events[0] ?? null;
    }

    // ---- (1)(2) 付与なし・仮付与のみで申請・承認した未充当 ----

    public function test_no_grant_at_all_leaves_the_whole_usage_unallocated_and_reallocation_records_nothing(): void
    {
        // 根拠: 付与が1件もなければ充当先が無いので、承認時の未充当は全量(1.0日)。申請・承認は拒否しない(決定1)。
        $aggregate = $this->aggregate([]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $aggregate->confirmUsage('u1');

        $this->assertSame(['unallocatedDays' => 1.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));

        $aggregate->allocateUnallocatedUsages();

        $this->assertNull($this->reallocationEventOf($aggregate), '充当先が無ければ何も記録しない');
        $this->assertSame(['unallocatedDays' => 1.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
    }

    public function test_draft_only_leaves_usage_unallocated_then_grant_confirmation_reallocates_it(): void
    {
        // 根拠: 仮付与(draft)は消化に使わない(決定1)。承認時は未充当=1.0日。
        $aggregate = $this->aggregate([$this->draftDaily('g1', 1.0)]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $aggregate->confirmUsage('u1');

        $this->assertSame(['unallocatedDays' => 1.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));

        // 月次提出で休日出勤の付与が確定すると、再計画で1.0日が充当され未充当は0になる(決定2)。
        $aggregate->confirmGrantsForPeriod('2026-10-01', '2026-10-31', '2026-10-31 18:00:00', null);
        $aggregate->allocateUnallocatedUsages();

        $event = $this->reallocationEventOf($aggregate);
        $this->assertNotNull($event);
        $this->assertSame('u1', $event->usages[0]['usageId']);
        $this->assertSame([['grantId' => 'g1', 'allocatedDays' => 1.0, 'allocatedMinutes' => 0]], $event->usages[0]['allocations']);
        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));
    }

    // ---- (3) 複数付与が同時に確定しても1回の再計画で失効日順 ----

    public function test_several_grants_confirmed_together_are_used_once_in_expiry_order_with_unlimited_last(): void
    {
        // 根拠: 申請時は付与が無く、1.5日すべてが未充当。3件を同じ提出で確定する(g1=12-31、g2=11-30、g3=無期限)。
        // 失効日の近い g2 から1.0日、次に g1 から0.5日。無期限の g3 は使わない。再計画は1回・1件のイベント。
        $aggregate = $this->aggregate([
            $this->draftDaily('g1', 0.5),
            $this->draftDaily('g2', 1.0),
            $this->draftDaily('g3', 1.0),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.5, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [], 1.5, 0),
            $this->confirmGrant('g1', '2026-12-31'),
            $this->confirmGrant('g2', '2026-11-30'),
            $this->confirmGrant('g3', null),
        ]);

        $aggregate->allocateUnallocatedUsages();

        $event = $this->reallocationEventOf($aggregate);
        $this->assertNotNull($event);
        $this->assertSame(
            [
                ['grantId' => 'g2', 'allocatedDays' => 1.0, 'allocatedMinutes' => 0],
                ['grantId' => 'g1', 'allocatedDays' => 0.5, 'allocatedMinutes' => 0],
            ],
            $event->usages[0]['allocations'],
        );
        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
        // 根拠: 無期限の g3(1.0日)は充当に使われず残る(失効日の近いものから使うため)。
        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY));
    }

    // ---- (4) 部分充当 ----

    public function test_partial_allocation_leaves_the_rest_unallocated(): void
    {
        // 根拠: 付与0.5日・消化1.0日 → 承認時に0.5日充当、未充当0.5日。
        $aggregate = $this->aggregate([$this->confirmedDaily('g1', 0.5, '2026-12-31')]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $aggregate->confirmUsage('u1');

        $this->assertSame(0.5, $aggregate->unallocatedFor('u1')['unallocatedDays']);
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));

        // 根拠: 後から0.2日の付与が確定すると、その分だけ充当され、未充当は0.3日になる(残りは未充当のまま)。
        $aggregate = $this->aggregate([
            $this->confirmedDaily('g1', 0.5, '2026-12-31'),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.0, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [['grantId' => 'g1', 'allocatedDays' => 0.5, 'allocatedMinutes' => 0]], 0.5, 0),
            $this->draftDaily('g2', 0.2),
            $this->confirmGrant('g2', '2026-12-31'),
        ]);
        $aggregate->allocateUnallocatedUsages();

        $this->assertEqualsWithDelta(0.3, $aggregate->unallocatedFor('u1')['unallocatedDays'], 0.00001);
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));
    }

    // ---- (5) 期限切れ付与は使わない ----

    public function test_expired_grant_is_not_used_by_reallocation(): void
    {
        // 根拠: 付与の期限 10-05 は利用日 10-12 より前のため、充当に使わない(決定8)。
        $aggregate = $this->aggregate([$this->confirmedDaily('g1', 1.0, '2026-10-05')]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $aggregate->confirmUsage('u1');
        $aggregate->allocateUnallocatedUsages();

        $this->assertNull($this->reallocationEventOf($aggregate));
        $this->assertSame(1.0, $aggregate->unallocatedFor('u1')['unallocatedDays']);
    }

    // ---- (6) 時間単位(分)と日単位で単位の違う付与には充当しない ----

    public function test_hourly_usage_is_not_allocated_to_daily_grant_and_daily_usage_is_not_allocated_to_hourly_grant(): void
    {
        // 根拠: 時間単位の消化(60分)は、日単位の付与(1.0日)へ充当しない。
        $aggregate = $this->aggregate([$this->confirmedDaily('g1', 1.0, null)]);
        $aggregate->designateUsage('u1', 'r1', '2026-10-12', 'hourly', 0.0, 60);
        $aggregate->confirmUsage('u1');
        $aggregate->allocateUnallocatedUsages();

        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 60], $aggregate->unallocatedFor('u1'));
        $this->assertNull($this->reallocationEventOf($aggregate));
        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY));

        // 根拠: 時間単位の付与(60分)が確定すると、その分で充当される。日単位の付与の残(1.0日)は減らない。
        $aggregate = $this->aggregate([
            $this->confirmedDaily('g1', 1.0, null),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'hourly', 0.0, 60),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [], 0.0, 60),
            $this->confirmedHourly('h1', 60, null),
        ]);
        $aggregate->allocateUnallocatedUsages();

        $event = $this->reallocationEventOf($aggregate);
        $this->assertNotNull($event);
        $this->assertSame([['grantId' => 'h1', 'allocatedDays' => 0.0, 'allocatedMinutes' => 60]], $event->usages[0]['allocations']);
        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY));
        $this->assertSame(0, $aggregate->remainingMinutes(self::TODAY));
    }

    // ---- (7) 申請中の消化は再計画の対象外。承認で既存どおり充当し、二重に引かない ----

    public function test_designated_usage_is_excluded_from_reallocation_and_charged_once_on_approval(): void
    {
        // 根拠: 申請中の消化は、付与が確定しても再計画しない(承認(confirmUsage)の時点で充当する)。
        $aggregate = $this->aggregate([$this->draftDaily('g1', 1.0)]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $aggregate->confirmGrantsForPeriod('2026-10-01', '2026-10-31', '2026-10-31 18:00:00', null);

        $aggregate->allocateUnallocatedUsages();

        $this->assertNull($this->reallocationEventOf($aggregate), '申請中の消化は再計画の対象外');
        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY), '申請中は付与から減らない');
        // 申請中は全量を未充当の需要として数える(残数の二重控除にならないよう、付与の残と相殺される)。
        $this->assertSame(1.0, $aggregate->unallocatedTotal()['days']);

        // 承認すると、既存どおり確定付与へ充当し、未充当の需要は充当分に置き換わる(二重に数えない)。
        $aggregate->confirmUsage('u1');

        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));
        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
        $this->assertSame(0.0, $aggregate->unallocatedTotal()['days']);
    }

    // ---- (8) 差戻し・取消で後充当分も解放され付与が復元 ----

    public function test_cancel_after_reallocation_releases_the_reallocated_amount_and_restores_the_grant(): void
    {
        // 根拠: 後から充当された分(再計画の充当)も、取消で付与へ戻る(充当の内訳は消化記録に積まれている)。
        $aggregate = $this->aggregate([
            $this->draftDaily('g1', 1.0),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.0, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [], 1.0, 0),
        ]);
        $aggregate->confirmGrantsForPeriod('2026-10-01', '2026-10-31', '2026-10-31 18:00:00', null);
        $aggregate->allocateUnallocatedUsages();
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));

        $aggregate->cancelUsage('u1', null);

        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY), '取消で付与が復元する');
        $this->assertSame(['unallocatedDays' => 0.0, 'unallocatedMinutes' => 0], $aggregate->unallocatedFor('u1'));
        $this->assertSame(0.0, $aggregate->unallocatedTotal()['days']);
    }

    public function test_cancel_of_designated_usage_removes_its_full_unallocated_demand(): void
    {
        // 根拠: 申請中の差戻し・取消で、申請中の全量の未充当の需要も消える(残数が戻る)。
        $aggregate = $this->aggregate([$this->confirmedDaily('g1', 1.0, null)]);
        $this->designateDaily($aggregate, 'u1', 'r1', 1.0);
        $this->assertSame(1.0, $aggregate->unallocatedTotal()['days']);

        $aggregate->cancelUsage('u1', '差戻し');

        $this->assertSame(0.0, $aggregate->unallocatedTotal()['days']);
        $this->assertSame(1.0, $aggregate->remainingDays(self::TODAY));
    }

    // ---- (9) 冪等 ----

    public function test_reallocation_is_idempotent_and_records_nothing_the_second_time(): void
    {
        $aggregate = $this->aggregate([
            $this->draftDaily('g1', 1.0),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.0, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [], 1.0, 0),
        ]);
        $aggregate->confirmGrantsForPeriod('2026-10-01', '2026-10-31', '2026-10-31 18:00:00', null);

        $aggregate->allocateUnallocatedUsages();
        $aggregate->allocateUnallocatedUsages();

        // 2回目は未充当が0のため何も記録しない。充当は1回分だけ。
        $this->assertNotNull($this->reallocationEventOf($aggregate));
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));
    }

    // ---- (10) 旧形式イベント履歴の再生互換 ----

    public function test_old_shape_history_of_designated_and_confirmed_replays_to_the_same_allocation_and_shortage(): void
    {
        // 根拠: 旧形式(申請・承認のイベント。Designatedの項目・Confirmedの形は変えていない)の履歴を再生して、
        // 従来どおりの充当・未充当になる。確定付与が無い間は未充当=全量のまま。
        $withoutGrant = $this->aggregate([
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.0, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [], 1.0, 0),
        ]);
        $this->assertSame(['unallocatedDays' => 1.0, 'unallocatedMinutes' => 0], $withoutGrant->unallocatedFor('u1'));
        $this->assertSame(1.0, $withoutGrant->unallocatedTotal()['days']);

        // 根拠: 充当の内訳を持つ旧形式の承認イベントは、そのまま充当として再生される。
        $withGrant = $this->aggregate([
            $this->confirmedDaily('g1', 0.5, '2026-12-31'),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.0, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [['grantId' => 'g1', 'allocatedDays' => 0.5, 'allocatedMinutes' => 0]], 0.5, 0),
        ]);
        $this->assertSame(['unallocatedDays' => 0.5, 'unallocatedMinutes' => 0], $withGrant->unallocatedFor('u1'));
        $this->assertSame(0.0, $withGrant->remainingDays(self::TODAY));
        $this->assertSame(0.5, $withGrant->unallocatedTotal()['days']);
    }

    // ---- (11) 残数の「確定付与あり+未充当あり+仮付与あり」で二重控除にならない ----

    public function test_balance_does_not_double_count_confirmed_draft_and_unallocated_together(): void
    {
        // 確定付与1.0日(g1)、消化1.5日(承認済み)→ g1から1.0日充当、未充当0.5日。仮付与0.5日(g2)。
        // 残数 = 確定付与の残 + 仮付与の合計 − 未充当合計 = 0 + 0.5 − 0.5 = 0。
        $aggregate = $this->aggregate([
            $this->confirmedDaily('g1', 1.0, '2026-12-31'),
            $this->draftDaily('g2', 0.5),
            new CompensatoryLeaveAccountUsageDesignated(self::USER, 'u1', 'r1', '2026-10-12', 'full', 1.5, null),
            new CompensatoryLeaveAccountUsageConfirmed(self::USER, 'u1', [['grantId' => 'g1', 'allocatedDays' => 1.0, 'allocatedMinutes' => 0]], 0.5, 0),
        ]);

        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY));
        $this->assertSame(0.5, $aggregate->unallocatedTotal()['days']);
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY) + 0.5 - $aggregate->unallocatedTotal()['days']);

        // 仮付与が確定して充当されると、未充当は0になり、残数は確定付与の残(0.5日)として一度だけ数えられる。
        $aggregate->confirmGrantsForPeriod('2026-10-01', '2026-10-31', '2026-10-31 18:00:00', null);
        $aggregate->allocateUnallocatedUsages();

        $this->assertSame(0.0, $aggregate->unallocatedTotal()['days']);
        $this->assertSame(0.0, $aggregate->remainingDays(self::TODAY), '充当で確定付与の残は0。二重に引かない');
    }

    // ---- 未充当合計の規則(純粋関数) ----

    public function test_unallocated_total_counts_designated_in_full_and_confirmed_by_recorded_shortage_per_unit(): void
    {
        $total = CompensatoryLeaveUnallocatedTotal::of([
            // 申請中の日単位: 全量(1.0日)
            ['confirmed' => false, 'hourly' => false, 'usedDays' => 1.0, 'usedMinutes' => null, 'unallocatedDays' => 0.0, 'unallocatedMinutes' => 0],
            // 申請中の時間単位: 全量(60分)
            ['confirmed' => false, 'hourly' => true, 'usedDays' => 0.0, 'usedMinutes' => 60, 'unallocatedDays' => 0.0, 'unallocatedMinutes' => 0],
            // 承認済みの日単位: 記録された未充当(0.5日)
            ['confirmed' => true, 'hourly' => false, 'usedDays' => 1.0, 'usedMinutes' => null, 'unallocatedDays' => 0.5, 'unallocatedMinutes' => 0],
            // 承認済みの時間単位: 記録された未充当(30分)。充当済みの分は含めない。
            ['confirmed' => true, 'hourly' => true, 'usedDays' => 0.0, 'usedMinutes' => 60, 'unallocatedDays' => 0.0, 'unallocatedMinutes' => 30],
        ]);

        $this->assertEqualsWithDelta(1.5, $total['days'], 0.00001);
        $this->assertSame(90, $total['minutes']);
    }
}
