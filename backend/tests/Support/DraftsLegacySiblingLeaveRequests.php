<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use Illuminate\Support\Str;

/**
 * 「期間でまとめて申請された日ごとの申請」(request_group_idの兄弟)を作る(TestCaseで使う)。
 *
 * 申請のAPIは新しい申請の request_group_id を無視し、期間・複数日は1つの申請にする(段階③b)。既存の兄弟の申請は
 * 旧い入口が作ったワークフローの下書き(formDataに target_date と request_group_id)と同じ形をCommandで再現して作る。
 */
trait DraftsLegacySiblingLeaveRequests
{
    /**
     * @param  string  $kind  paid|special|compensatory
     * @param  array<string, mixed>  $extraFormData  special_leave_type_id・reason など
     * @return string 休暇申請ID(ワークフローの subject_id)
     */
    protected function draftLegacySiblingLeaveRequest(string $kind, string $applicantUserId, string $approverUserId, string $targetDate, string $groupId, array $extraFormData = []): string
    {
        $requestId = (string) Str::uuid();

        [$subjectType, $label] = match ($kind) {
            'paid' => [WorkflowRequestNotificationContent::PAID_LEAVE_REQUEST, '有給'],
            'special' => [WorkflowRequestNotificationContent::SPECIAL_LEAVE_REQUEST, '特別休暇'],
            default => [WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_REQUEST, '代休'],
        };

        app(CommandBus::class)->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $applicantUserId,
            title: $targetDate.' の'.$label.'申請',
            formData: array_merge([
                'target_date' => $targetDate,
                'leave_type' => 'full',
                'hours' => null,
                'reason' => null,
                'request_group_id' => $groupId,
            ], $extraFormData),
            approverUserId: $approverUserId,
            subjectType: $subjectType,
            subjectId: $requestId,
        ));

        return $requestId;
    }
}
