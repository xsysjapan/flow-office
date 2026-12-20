<?php

namespace Tests\Scenario;

use App\Models\MonthlyDraftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * S2 月末の提出。承認者を氏名で探し、候補のIDを使って月次勤怠を提出する。
 * 提出のbodyの承認者は、直前の候補検索の戻りのIDと一致しなければならない(推測したIDを送らない)。
 */
class MonthEndSubmissionScenarioTest extends TestCase
{
    use CallsMcpTools, FakesContractBackend, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    public function test_the_approver_is_chosen_from_the_candidates_and_the_month_is_submitted_with_that_id(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['approver:search', 'attendance:self:submit']);
        $draft = $this->createDraft($user);
        $this->fakeBackendFromContract('users_search__approver_found', [1 => self::APPROVER]);
        $this->fakeBackendFromContract('months_submit__with_approver', [1 => self::APPROVER]);

        // 承認者の候補検索は遅延ロード(直接の一覧には出ず、search_tools で見つかる)。
        $this->assertNotContains('list_approver_candidates', $this->directToolNames());
        $this->assertContains('list_approver_candidates', array_column($this->searchTools('承認者'), 'name'));

        // 1. 氏名で候補を探す。メールアドレスは利用者に見せない。
        $found = $this->decodeOk($this->executeDeferred('list_approver_candidates', ['query' => '太郎']));

        $this->assertSame(1, $found['total_matched']);
        $this->assertFalse($found['truncated']);
        $this->assertCount(1, $found['candidates']);
        $this->assertSame(self::APPROVER, $found['candidates'][0]['id']);
        $this->assertSame('承認 太郎', $found['candidates'][0]['name']);
        $this->assertArrayNotHasKey('email', $found['candidates'][0]);
        $this->assertSentMatchesContract('users_search__approver_found');

        // 2. 候補のIDで提出する。
        $submitted = $this->decodeOk($this->callDirect('submit_monthly_attendance', [
            'draft_id' => $draft->id,
            'approver_user_id' => $found['candidates'][0]['id'],
        ]));

        $this->assertSame('submitted', $submitted['draft']['status']);
        $this->assertSame('2026-11', $submitted['draft']['target_month']);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);

        // 提出のbodyの承認者 = 直前の候補検索の戻りのID。リクエスト全体は契約と一致する。
        $sentBody = $this->lastSentRequest('POST', '/attendance/months/2026-11/submit')->data();
        $this->assertSame($found['candidates'][0]['id'], $sentBody['approver_user_id']);
        $this->assertSentMatchesContract('months_submit__with_approver');
    }
}
