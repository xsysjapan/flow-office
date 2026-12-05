<?php

namespace App\Domain\Attendance\Projectors;

use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\AttendanceConfirmationRevertWorkflowLink;
use App\Models\AttendanceMonthWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ワークフローID→勤怠の対応表を作る(attendance_month_workflow_links・attendance_confirmation_revert_workflow_links)。
 *
 * - workflow_request.drafted(subjectType=attendance_month): 月次勤怠の提出。ワークフローIDと月次勤怠ID(subjectId)を対応付ける。
 * - workflow_request.drafted(subjectType=null・requestTypeCode=attendance_confirmation_revert): 勤怠確定取消依頼。
 *   subjectを持たない汎用の申請のため、申請者・対象年月・理由(form_dataの項目)を写す。
 *
 * 勤怠文脈のReactorは、ワークフローの承認・差戻し・取消をこれらの表だけで勤怠に結び付ける
 * (workflow_requestsを読まない)。workflow_request_idをキーにupdateOrCreateするため冪等。
 * 再生成は両表を空にしてから event-sourcing:replay AttendanceWorkflowLinkProjector で行う。
 */
class AttendanceWorkflowLinkProjector extends Projector
{
    public const CONFIRMATION_REVERT_REQUEST_TYPE_CODE = 'attendance_confirmation_revert';

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType === WorkflowRequestNotificationContent::ATTENDANCE_MONTH) {
            if ($event->subjectId !== null) {
                AttendanceMonthWorkflowLink::query()->updateOrCreate(
                    ['workflow_request_id' => $event->aggregateRootUuid()],
                    ['attendance_month_id' => $event->subjectId, 'stored_event_id' => $event->storedEventId()],
                );
            }

            return;
        }

        if ($event->subjectType === null && $event->requestTypeCode === self::CONFIRMATION_REVERT_REQUEST_TYPE_CODE) {
            AttendanceConfirmationRevertWorkflowLink::query()->updateOrCreate(
                ['workflow_request_id' => $event->aggregateRootUuid()],
                [
                    'applicant_user_id' => $event->applicantUserId,
                    'target_year_month' => (string) ($event->formData['target_year_month'] ?? ''),
                    'reason' => (string) ($event->formData['reason'] ?? ''),
                ],
            );
        }
    }
}
