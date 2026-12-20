<?php

namespace Tests\Scenario;

use App\Models\MonthlyDraftStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * S4 提出の再試行。申請済みの下書きを再提出しようとしたとき、二重に申請されず、下書きの状態が壊れないこと。
 */
class SubmissionRetryScenarioTest extends TestCase
{
    use CallsMcpTools, FakesContractBackend, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    public function test_a_draft_that_is_already_submitted_is_refused_locally_without_calling_backend(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->createDraft($user, MonthlyDraftStatus::SUBMITTED);
        $this->fakeBackendFromContract('months_submit__with_approver', [1 => self::APPROVER]);

        $result = $this->callDirect('submit_monthly_attendance', ['draft_id' => $draft->id, 'approver_user_id' => self::APPROVER]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('この下書きは既に月次申請済みです。', $result['text']);
        $this->assertFalse($this->wasSent('POST', '/attendance/months/2026-11/submit'));
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $draft->fresh()->status);
    }

    public function test_when_backend_says_the_month_is_already_submitted_the_error_is_shown_and_the_draft_stays_ready(): void
    {
        $this->fakeAccess();
        $user = $this->actingAsLinkedUser(['attendance:self:submit']);
        $draft = $this->createDraft($user);
        $this->fakeBackendFromContract('months_submit__already_submitted', [1 => self::APPROVER]);

        $result = $this->callDirect('submit_monthly_attendance', ['draft_id' => $draft->id, 'approver_user_id' => self::APPROVER]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('flow-office APIエラー(HTTP 422)', $result['text']);
        $this->assertStringContainsString('この月次勤怠は現在のステータスからは提出できません。', $result['text']);
        // 承認者の422ではないので、候補から選び直す案内は付かない。
        $this->assertStringNotContainsString('選び直してください', $result['text']);
        // 下書きは壊れず、ready_to_submitのまま(申請済みにしない)。
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $draft->fresh()->status);
        $this->assertSentMatchesContract('months_submit__already_submitted');
    }
}
