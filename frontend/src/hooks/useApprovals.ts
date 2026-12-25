import { useMutation, useQueryClient } from '@tanstack/react-query'
import { approveWorkflowRequest, rejectWorkflowRequest, returnWorkflowRequest } from '../api/workflowRequests'
import type { WorkflowRequest } from '../api/types'

/**
 * 統合承認画面(pages/approvals/ApprovalsPage)向け: 承認・差戻しは、汎用申請一覧の1行(WorkflowRequest)の
 * 申請IDで共通の承認API(`/workflow-requests/{id}/approve|return`)を1件ずつ呼ぶ
 * (まとめて承認は`useBulkApproveWorkflowRequests`の一括API)。
 * 対象ドメイン(経費・月次・休暇・振替)の入口は持たず、どの種別も同じ経路で承認する。
 */

/** 承認・差戻し後、影響しうる一覧・詳細のキャッシュ(汎用申請・経費精算・月次勤怠)を
 *  まとめて無効化する。どのドメインを更新したかに関わらず全て無効化してよい
 *  (無駄な再フェッチは発生するが、対応関係の分岐をキャッシュキー側にまで持たせない)。 */
function useInvalidateApprovals() {
  const queryClient = useQueryClient()

  return () => {
    void queryClient.invalidateQueries({ queryKey: ['workflow-requests'] })
    void queryClient.invalidateQueries({ queryKey: ['expense-claims'] })
    void queryClient.invalidateQueries({ queryKey: ['attendance', 'months'] })
  }
}

export function useApproveApprovalItem() {
  const invalidate = useInvalidateApprovals()

  return useMutation({
    mutationFn: (request: WorkflowRequest) => approveWorkflowRequest(request.id),
    onSuccess: invalidate,
  })
}

export function useReturnApprovalItem() {
  const invalidate = useInvalidateApprovals()

  return useMutation({
    mutationFn: ({ request, comment }: { request: WorkflowRequest; comment: string }) =>
      returnWorkflowRequest(request.id, comment),
    onSuccess: invalidate,
  })
}

export function useRejectApprovalItem() {
  const invalidate = useInvalidateApprovals()

  return useMutation({
    mutationFn: ({ request, reason }: { request: WorkflowRequest; reason: string }) => rejectWorkflowRequest(request.id, reason),
    onSuccess: invalidate,
  })
}
