<?php

namespace Tests\UseCases;

use App\Mcp\Support\BackendApiException;
use App\Models\MonthlyDraftStatus;
use App\UseCases\MonthlyDraft\SubmitMonthlyAttendance;
use App\UseCases\Policy\ConfirmationPolicy;
use RuntimeException;
use Tests\Support\FakeBackendPort;
use Tests\Support\InMemoryDraftRepository;
use Tests\TestCase;

/**
 * 月次勤怠の申請のユースケース(フェイクのbackendと、インメモリの下書きを差して直接呼ぶ。HTTP・DB・MCPを通さない)。
 */
class SubmitMonthlyAttendanceTest extends TestCase
{
    private const USER_ID = 42;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const SUBMIT_PATH = '/attendance/months/2026-11/submit';

    private FakeBackendPort $backend;

    private InMemoryDraftRepository $drafts;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mcp.confirmation.submit_monthly_attendance' => ConfirmationPolicy::DRAFT_CONFIRM]);
        $this->backend = (new FakeBackendPort)->respond('POST '.self::SUBMIT_PATH, ['id' => 900, 'status' => 'submitted']);
        $this->drafts = new InMemoryDraftRepository;
    }

    private function usecase(): SubmitMonthlyAttendance
    {
        return new SubmitMonthlyAttendance($this->backend, $this->drafts, new ConfirmationPolicy);
    }

    public function test_submits_a_ready_draft_with_the_approver_and_marks_it_submitted(): void
    {
        $this->drafts->add(1, self::USER_ID);

        $result = $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);

        $this->assertSame(['approver_user_id' => self::APPROVER], $this->backend->calls[0]['body']);
        $this->assertCount(1, $this->backend->calls);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $this->drafts->statusOf(1));
        $this->assertSame(1, $result['draft']['id']);
        $this->assertSame('2026-11', $result['draft']['target_month']);
        $this->assertSame('submitted', $result['draft']['status']);
        $this->assertArrayHasKey('submitted_at', $result['draft']);
        $this->assertSame(['id' => 900, 'status' => 'submitted'], $result['attendance_month']);
    }

    public function test_submits_without_an_approver_when_the_month_does_not_need_one(): void
    {
        $this->drafts->add(1, self::USER_ID);

        $this->usecase()->handle(self::USER_ID, 1, null);

        // 承認者のキーを送らない(承認不要の月は承認者なしで提出される。契約 months_submit__approval_not_required)。
        $this->assertSame([], $this->backend->calls[0]['body']);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $this->drafts->statusOf(1));
    }

    public function test_rejects_a_draft_that_is_already_submitted_without_calling_backend(): void
    {
        $this->drafts->add(1, self::USER_ID, MonthlyDraftStatus::SUBMITTED);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('この下書きは既に月次申請済みです。');
        try {
            $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
        } finally {
            $this->assertCount(0, $this->backend->calls);
        }
    }

    public function test_rejects_when_an_important_ai_inferred_field_is_unconfirmed_under_draft_confirm(): void
    {
        $this->drafts->add(1, self::USER_ID, unconfirmed: ['2026-11-02:start_time', '2026-11-03:end_time']);

        try {
            $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
            $this->fail('未確認の重要項目があるのに申請できてしまった');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('AI_INFERRED_VALUE_UNCONFIRMED', $e->getMessage());
            $this->assertStringContainsString('2026-11-02:start_time, 2026-11-03:end_time', $e->getMessage());
        }

        $this->assertCount(0, $this->backend->calls);
        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $this->drafts->statusOf(1));
    }

    public function test_submits_with_unconfirmed_ai_fields_under_direct_policy(): void
    {
        config(['mcp.confirmation.submit_monthly_attendance' => ConfirmationPolicy::DIRECT]);
        $this->drafts->add(1, self::USER_ID, unconfirmed: ['2026-11-02:start_time']);

        $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);

        $this->assertCount(1, $this->backend->calls);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $this->drafts->statusOf(1));
    }

    public function test_submits_with_unconfirmed_ai_fields_under_the_default_policy_when_the_setting_is_absent(): void
    {
        config(['mcp.confirmation' => []]);
        $this->drafts->add(1, self::USER_ID, unconfirmed: ['2026-11-02:start_time', '2026-11-03:end_time']);

        $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);

        $this->assertCount(1, $this->backend->calls);
        $this->assertSame(MonthlyDraftStatus::SUBMITTED, $this->drafts->statusOf(1));
    }

    public function test_direct_policy_still_rejects_a_draft_that_is_not_ready_to_submit(): void
    {
        config(['mcp.confirmation.submit_monthly_attendance' => ConfirmationPolicy::DIRECT]);
        $this->drafts->add(1, self::USER_ID, MonthlyDraftStatus::NEEDS_REVIEW);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('未解決の問題が残っているため申請できません。');
        try {
            $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
        } finally {
            $this->assertCount(0, $this->backend->calls);
        }
    }

    public function test_rejects_a_draft_that_is_not_ready_to_submit_without_calling_backend(): void
    {
        foreach ([MonthlyDraftStatus::DRAFT, MonthlyDraftStatus::VALIDATING, MonthlyDraftStatus::NEEDS_REVIEW] as $status) {
            $drafts = (new InMemoryDraftRepository)->add(1, self::USER_ID, $status);
            $backend = new FakeBackendPort;
            $usecase = new SubmitMonthlyAttendance($backend, $drafts, new ConfirmationPolicy);

            try {
                $usecase->handle(self::USER_ID, 1, self::APPROVER);
                $this->fail("{$status} の下書きが申請できてしまった");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('未解決の問題が残っているため申請できません。', $e->getMessage());
            }

            $this->assertCount(0, $backend->calls, $status);
            $this->assertSame($status, $drafts->statusOf(1), $status);
        }
    }

    public function test_unconfirmed_check_runs_before_the_ready_check(): void
    {
        $this->drafts->add(1, self::USER_ID, MonthlyDraftStatus::NEEDS_REVIEW, unconfirmed: ['2026-11-02:start_time']);

        $this->expectExceptionMessage('AI_INFERRED_VALUE_UNCONFIRMED');
        $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
    }

    public function test_rejects_a_draft_that_belongs_to_another_user_or_does_not_exist(): void
    {
        $this->drafts->add(1, 99);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('指定された下書きが見つかりません。');
        try {
            $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
        } finally {
            $this->assertCount(0, $this->backend->calls);
        }
    }

    public function test_propagates_the_backend_422_for_an_approver_without_permission(): void
    {
        $this->drafts->add(1, self::USER_ID);
        $body = ['message' => 'The selected approver user id is invalid.', 'errors' => ['approver_user_id' => ['承認者に指定できません。']]];
        $this->backend->respond('POST '.self::SUBMIT_PATH, new BackendApiException($body['message'], 422, $body));

        try {
            $this->usecase()->handle(self::USER_ID, 1, self::APPROVER);
            $this->fail('422が伝播しなかった');
        } catch (BackendApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame($body, $e->body);
        }

        $this->assertSame(MonthlyDraftStatus::READY_TO_SUBMIT, $this->drafts->statusOf(1));
    }
}
