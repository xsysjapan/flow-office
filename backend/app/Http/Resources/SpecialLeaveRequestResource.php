<?php

namespace App\Http\Resources;

use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SpecialLeaveRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user' => new UserResource($this->whenLoaded('user')),
            'approver' => new UserResource($this->whenLoaded('approver')),
            'special_leave_type_id' => $this->special_leave_type_id,
            'special_leave_type_name' => $this->whenLoaded('specialLeaveType', fn () => $this->specialLeaveType->name),
            'status' => $this->status,
            'leave_type' => $this->leave_type,
            // 日の一覧(昇順。期間・複数日の申請は2日以上)。target_dateは日の一覧の最初の日(互換)。
            'dates' => $this->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
            'target_date' => $this->target_date?->toDateString(),
            'hours' => $this->hours !== null ? (float) $this->hours : null,
            'requested_days' => (float) $this->requested_days,
            'reason' => $this->reason,
            // 対応するワークフローID(無ければnull)。一覧・詳細の取得側で
            // LeaveRequestWorkflowLinks::attachWorkflowRequestIds()により付与する。
            'workflow_request_id' => $this->workflow_request_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            // 却下による差戻しか(状態は returned のまま。画面・MCPは「却下」と表示する)。
            'is_rejection' => (bool) $this->is_rejection,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            // 取消の申請(承認済みの休暇の取消の申請)の最新。無ければnull。status: submitted / approved / returned / cancelled。
            'cancellation' => LeaveCancellationRequestStatus::summary($this->cancellation_workflow_request_id, $this->cancellation_status, (bool) $this->cancellation_is_rejection),
        ];
    }
}
