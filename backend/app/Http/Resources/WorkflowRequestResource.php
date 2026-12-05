<?php

namespace App\Http\Resources;

use App\Models\WorkflowRequestHistoryAction;
use App\Models\WorkflowRequestHistoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkflowRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $this->status,
            'form_data' => $this->form_data,
            'request_type' => new RequestTypeResource($this->whenLoaded('requestType')),
            'applicant' => new UserResource($this->whenLoaded('applicant')),
            'approver' => new UserResource($this->whenLoaded('approver')),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            // subject_type/subject_idを持つ行(月次勤怠申請・経費精算申請)は、対象ドメインの
            // 正データを指す申請(DraftWorkflowRequestにsubjectを渡して作成される)。
            // 一覧では軽量な要約のみ返し、詳細情報はshow()側でsubject_summaryではなく
            // 別のsubjectキー(該当ドメインの全体データ)として組み立てる。
            'subject_type' => $this->subject_type,
            // 「申請し直す」で作った申請の元(差戻しされたワークフロー)と、その差戻しの理由。
            // 元と違う承認者は元の申請を開けないため、応答に含める。
            'resubmission_of' => $this->resubmission_of,
            'resubmission_returned' => $this->when(
                $this->resubmission_of !== null,
                fn () => $this->buildResubmissionReturned(),
            ),
            'subject_summary' => $this->when(
                $this->subject_type !== null,
                fn () => $this->buildSubjectSummary(),
            ),
        ];
    }

    /**
     * 元の申請の差戻し(コメント・差し戻した人・日時)。
     *
     * @return array{comment: ?string, returned_by: ?array{id: string, name: string}, returned_at: ?string}|null
     */
    private function buildResubmissionReturned(): ?array
    {
        $entry = WorkflowRequestHistoryEntry::query()
            ->with('actor')
            ->where('workflow_request_id', $this->resubmission_of)
            ->where('action', WorkflowRequestHistoryAction::RETURNED)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        if ($entry === null) {
            return null;
        }

        return [
            'comment' => $entry->comment,
            'returned_by' => $entry->actor !== null ? ['id' => $entry->actor->id, 'name' => $entry->actor->name] : null,
            'returned_at' => $entry->occurred_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildSubjectSummary(): ?array
    {
        $subject = $this->resource->subjectModel();

        if ($subject === null) {
            return null;
        }

        return match ($this->subject_type) {
            'attendance_month' => [
                'year_month' => $subject->year_month,
                'status' => $subject->status,
            ],
            'expense_claim' => [
                'title' => $subject->title,
                'status' => $subject->status,
                'total_amount' => $subject->total_amount,
            ],
            'paid_leave_request', 'paid_leave_cancellation' => [
                'dates' => $subject->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
                'target_date' => $subject->target_date?->toDateString(),
                'leave_type' => $subject->leave_type,
                'leave_type_label' => $this->leaveTypeLabel($subject->leave_type),
                'hours' => $subject->hours !== null ? (float) $subject->hours : null,
                'requested_days' => (float) $subject->requested_days,
                'reason' => $subject->reason,
            ],
            'special_leave_request', 'special_leave_cancellation' => [
                'dates' => $subject->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
                'target_date' => $subject->target_date?->toDateString(),
                'leave_type' => $subject->leave_type,
                'leave_type_label' => $this->leaveTypeLabel($subject->leave_type),
                'special_leave_type_name' => $subject->specialLeaveType?->name,
                'hours' => $subject->hours !== null ? (float) $subject->hours : null,
                'requested_days' => (float) $subject->requested_days,
                'reason' => $subject->reason,
            ],
            'compensatory_leave_request', 'compensatory_leave_cancellation' => [
                'dates' => $subject->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
                'target_date' => $subject->target_date?->toDateString(),
                'leave_type' => $subject->leave_type,
                'leave_type_label' => $this->leaveTypeLabel($subject->leave_type),
                'hours' => $subject->hours !== null ? (float) $subject->hours : null,
                'requested_days' => (float) $subject->requested_days,
                'reason' => $subject->reason,
            ],
            default => null,
        };
    }

    /**
     * PaidLeaveRequest/SpecialLeaveRequestの`leave_type`(full/am_half/pm_half/hourly)を
     * 日本語ラベルに変換する。frontend/src/utils/statusLabels.tsの
     * paidLeaveTypeLabelsと表記を揃えている。
     */
    public static function leaveTypeLabel(?string $leaveType): ?string
    {
        return match ($leaveType) {
            'full' => '全休',
            'am_half' => '午前半休',
            'pm_half' => '午後半休',
            'hourly' => '時間休',
            default => null,
        };
    }
}
