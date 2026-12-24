import { apiFetch } from './client'
import type { Paginated, WorkflowRequest, WorkflowRequestHistoryEntry, WorkflowRequestsToApproveResult, WorkflowRequestStatus, WorkflowRequestSubjectType } from './types'

export interface FetchMyWorkflowRequestsOptions {
  status?: WorkflowRequestStatus | 'all'
  subjectType?: WorkflowRequestSubjectType | 'all'
  page?: number
  perPage?: number
}

/** UC-W002: 申請センター(自分の申請の横断一覧)。status・subject_type・ページングで
 *  絞り込める(いずれも省略時はバックエンド既定=絞り込みなしの全件)。 */
export function fetchMyWorkflowRequests(options: FetchMyWorkflowRequestsOptions = {}): Promise<Paginated<WorkflowRequest>> {
  const { status, subjectType, page, perPage } = options
  return apiFetch('/workflow-requests/mine', {
    query: {
      status: status && status !== 'all' ? status : undefined,
      subject_type: subjectType && subjectType !== 'all' ? subjectType : undefined,
      page,
      per_page: perPage,
    },
  })
}

export interface FetchWorkflowRequestsToApproveOptions {
  status?: WorkflowRequestStatus | 'all'
  yearMonth?: string
  page?: number
  perPage?: number
}

/** UC-W004: 承認待ち申請一覧。既定は承認待ち(submitted)のみだが、ステータス
 *  ('all'を渡すと絞り込みなし)・年月での絞り込みとページングに対応する。 */
export function fetchWorkflowRequestsToApprove(options: FetchWorkflowRequestsToApproveOptions = {}): Promise<WorkflowRequestsToApproveResult> {
  const { status, yearMonth, page, perPage } = options
  return apiFetch('/workflow-requests/to-approve', {
    query: { status, year_month: yearMonth, page, per_page: perPage },
  })
}

export function fetchWorkflowRequest(id: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}`)
}

export interface CreateWorkflowRequestInput {
  request_type_code: string
  title: string
  form_data: Record<string, unknown>
  approver_user_id?: string
  /** 「申請し直す」の元の(差戻しされた)ワークフローID。指定すると元の添付が複製される。 */
  resubmission_of?: string
}

export function createWorkflowRequest(input: CreateWorkflowRequestInput): Promise<WorkflowRequest> {
  return apiFetch('/workflow-requests', { method: 'POST', body: input })
}

/** 差し戻された汎用申請を「申請し直す」ための新しい下書きを作る(元のフォームの値・添付を複製する)。 */
export function resubmitDraftWorkflowRequest(id: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/resubmit-draft`, { method: 'POST' })
}

export function submitWorkflowRequest(id: string, approverUserId?: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/submit`, {
    method: 'POST',
    body: { approver_user_id: approverUserId },
  })
}

export function approveWorkflowRequest(id: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/approve`, { method: 'POST' })
}

/** 一括操作(全部か無しか)の成功の応答の1件。`skipped`は連鎖で既に済んでいて飛ばした件。 */
export interface WorkflowBulkResultItem {
  id: string
  result: 'processed' | 'skipped'
}

/** 申請の一括承認(全部か無しか)。1件でも失敗すると422(`bulk_operation_rejected`)で何も承認しない。 */
export function bulkApproveWorkflowRequests(workflowRequestIds: string[]): Promise<{ data: WorkflowBulkResultItem[] }> {
  return apiFetch('/workflow-requests/bulk-approve', {
    method: 'POST',
    body: { workflow_request_ids: workflowRequestIds },
  })
}

/** 自分の申請の一括取消(全部か無しか)。1件でも失敗すると422(`bulk_operation_rejected`)で何も取り消さない。 */
export function bulkCancelWorkflowRequests(
  workflowRequestIds: string[],
  reason: string,
): Promise<{ data: WorkflowBulkResultItem[] }> {
  return apiFetch('/workflow-requests/bulk-cancel', {
    method: 'POST',
    body: { workflow_request_ids: workflowRequestIds, reason },
  })
}

export function returnWorkflowRequest(id: string, comment: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/return`, { method: 'POST', body: { comment } })
}

export function cancelWorkflowRequest(id: string, reason: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/cancel`, { method: 'POST', body: { reason } })
}

/**
 * 却下(最終状態。取消・同じIDでの提出はできない)。全申請種別で使える。MCP認定の依頼(mcp_client)だけは
 * 画面から却下しない。却下された申請は「申請し直す」で新しい申請IDの申請として出し直せる
 * (前の申請IDは`resubmission_of`で保持する。変更セット`20261224-rejection-final-state`)。
 */
export function rejectWorkflowRequest(id: string, reason: string): Promise<WorkflowRequest> {
  return apiFetch(`/workflow-requests/${id}/reject`, { method: 'POST', body: { reason } })
}

/** UC-W003/UC-W004 コメント履歴。 */
export function fetchWorkflowRequestHistory(id: string): Promise<WorkflowRequestHistoryEntry[]> {
  return apiFetch(`/workflow-requests/${id}/history`)
}
