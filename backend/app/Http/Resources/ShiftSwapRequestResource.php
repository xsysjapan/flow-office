<?php

namespace App\Http\Resources;

use App\Support\SubjectWorkflowRequestIds;
use Illuminate\Http\Request;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftSwapRequestResource extends JsonResource
{
    /**
     * 一覧は対応表を対象ID一括で引く(N+1を避ける)。
     */
    public static function collection($resource)
    {
        SubjectWorkflowRequestIds::prefetch(
            SubjectWorkflowRequestIds::KIND_SHIFT_SWAP,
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
            'user_id' => $this->user_id,
            'user' => new UserResource($this->whenLoaded('user')),
            'approver' => new UserResource($this->whenLoaded('approver')),
            'status' => $this->status,
            'target_date' => $this->target_date?->toDateString(),
            'substitute_date' => $this->substitute_date?->toDateString(),
            'reason' => $this->reason,
            // 承認・差戻しに使うワークフローID(対応表の1行。無ければnull)。
            'workflow_request_id' => SubjectWorkflowRequestIds::for(SubjectWorkflowRequestIds::KIND_SHIFT_SWAP, $this->resource),
            'return_comment' => $this->return_comment,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            // 却下による差戻しか(状態は returned のまま。画面・MCPは「却下」と表示する)。
            'is_rejection' => (bool) $this->is_rejection,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
