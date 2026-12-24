<?php

namespace App\Http\Resources;

use App\Support\SubjectWorkflowRequestIds;
use Illuminate\Http\Request;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpenseClaimResource extends JsonResource
{
    /**
     * 一覧は対応表を対象ID一括で引く(N+1を避ける)。
     */
    public static function collection($resource)
    {
        SubjectWorkflowRequestIds::prefetch(
            SubjectWorkflowRequestIds::KIND_EXPENSE_CLAIM,
            $resource instanceof AbstractPaginator ? $resource->getCollection() : $resource,
        );

        return parent::collection($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee' => new UserResource($this->whenLoaded('employee')),
            'title' => $this->title,
            'period_from' => $this->period_from?->toDateString(),
            'period_to' => $this->period_to?->toDateString(),
            'status' => $this->status,
            // 却下による差戻しか(状態は returned のまま。画面は「却下」と表示する)。
            'is_rejection' => (bool) $this->is_rejection,
            'approver_user_id' => $this->approver_user_id,
            'approver' => new UserResource($this->whenLoaded('approver')),
            'total_amount' => $this->total_amount,
            // 承認・差戻しに使うワークフローID(対応表で最新の申請。無ければnull)。
            'workflow_request_id' => SubjectWorkflowRequestIds::for(SubjectWorkflowRequestIds::KIND_EXPENSE_CLAIM, $this->resource),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => ExpenseItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
