<?php

namespace App\Domain\Workflow\Queries;

use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;

/**
 * 本人の申請の状態別件数(申請者として)と、本人が承認者の承認待ち(submitted)件数。
 * overview の tasks ブロックが使う。読み取り専用。期限超過は数えない。
 */
final class MyWorkflowRequestsQuery
{
    /**
     * 申請者が本人の申請の状態別件数。該当が無い状態は0で返す。
     *
     * @return array<string, int>
     */
    public function myRequestCounts(User $user): array
    {
        $counts = array_fill_keys([
            WorkflowRequestStatus::DRAFT,
            WorkflowRequestStatus::SUBMITTED,
            WorkflowRequestStatus::APPROVED,
            WorkflowRequestStatus::RETURNED,
            WorkflowRequestStatus::CANCELLED,
            WorkflowRequestStatus::REJECTED,
        ], 0);

        $rows = WorkflowRequest::query()
            ->where('applicant_user_id', $user->id)
            ->selectRaw('status, COUNT(*) AS aggregate_count')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            if (array_key_exists($row->status, $counts)) {
                $counts[$row->status] = (int) $row->aggregate_count;
            }
        }

        return $counts;
    }

    /**
     * 本人が承認者で submitted の申請。count と、勤怠の月次申請(subject_type=attendance_month)の subject_id の一覧。
     * 後者は勤怠文脈の承認待ちとの二重計上の除外に使う。
     *
     * @return array{count: int, attendance_month_subject_ids: list<string>}
     */
    public function pendingApprovals(User $user): array
    {
        $requests = WorkflowRequest::query()
            ->where('approver_user_id', $user->id)
            ->where('status', WorkflowRequestStatus::SUBMITTED)
            ->get(['subject_type', 'subject_id']);

        return [
            'count' => $requests->count(),
            'attendance_month_subject_ids' => $requests
                ->where('subject_type', 'attendance_month')
                ->pluck('subject_id')
                ->map(fn ($id) => (string) $id)
                ->values()
                ->all(),
        ];
    }
}
