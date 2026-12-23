import { apiFetch } from './client'
import type { CompensatoryLeaveBalance, CompensatoryLeaveGrant, CompensatoryLeaveRequest, CompensatoryLeaveRequestResponse, ManualBulkGrantResponse, CompensatoryLeaveUsage, Paginated, PaidLeaveType, RequestLeaveCancellationInput, StoredEvent } from './types'

/** UC相当: 自分の代休残数(付与)を取得する。付与は休日出勤の勤怠実績から自動導出されるため、付与のCRUDは無い。 */
export function fetchMyCompensatoryLeaveGrants(): Promise<CompensatoryLeaveGrant[]> {
  return apiFetch('/compensatory-leave/grants/mine')
}

export interface FetchMyCompensatoryLeaveRequestsParams {
  page?: number
  /** 指定するとその日(Y-m-d)の申請だけを返す。 */
  targetDate?: string
}

/** 自分の申請一覧。対象日の降順に20件ずつのページング。 */
export function fetchMyCompensatoryLeaveRequests(params: FetchMyCompensatoryLeaveRequestsParams = {}): Promise<Pick<Paginated<CompensatoryLeaveRequest>, 'data' | 'meta'>> {
  return apiFetch('/compensatory-leave/requests/mine', { query: { page: params.page, target_date: params.targetDate } })
}

/** 自分の代休申請を1件取得する(本人以外・存在しないIDは404)。 */
export function fetchCompensatoryLeaveRequest(id: string): Promise<CompensatoryLeaveRequest> {
  return apiFetch(`/compensatory-leave/requests/${id}`)
}

export interface CreateCompensatoryLeaveRequestInput {
  /** 申請する日(Y-m-d、1日以上、昇順)。2日以上は取得単位が全休だけで、1回の送信が1つの申請になる。 */
  dates: string[]
  leave_type: PaidLeaveType
  hours?: number
  /** system_settings.compensatory_leave_requires_approval が false の場合は省略可(承認不要)。 */
  approver_user_id?: string
  reason?: string
  /** 「申請し直す」の元の(差戻しされた)申請のワークフローID(承認が必要な設定の申請だけが使う)。 */
  resubmission_of?: string
}

/** UC相当: 自分の代休残数(仮付与・未充当を含む)を取得する。残数はバックエンドで計算した値をそのまま使う。 */
export function fetchMyCompensatoryLeaveBalance(): Promise<CompensatoryLeaveBalance> {
  return apiFetch<{ data: { compensatory: CompensatoryLeaveBalance } }>('/leave/balance/mine').then((res) => res.data.compensatory)
}

/** 承認不要の設定(compensatory_leave_requires_approval=false)の直接の申請。承認が必要な設定では422になる。 */
export function createCompensatoryLeaveRequest(input: CreateCompensatoryLeaveRequestInput): Promise<CompensatoryLeaveRequestResponse> {
  return apiFetch('/compensatory-leave/requests', { method: 'POST', body: input })
}

/** 承認が必要な設定(compensatory_leave_requires_approval=true)の申請(承認者を指定してワークフローを作る)。承認不要の設定では422になる。 */
export function createCompensatoryLeaveWorkflowRequest(input: CreateCompensatoryLeaveRequestInput): Promise<CompensatoryLeaveRequestResponse> {
  return apiFetch('/compensatory-leave/requests/workflow', { method: 'POST', body: input })
}

export function cancelCompensatoryLeaveRequest(id: string): Promise<CompensatoryLeaveRequest> {
  return apiFetch(`/compensatory-leave/requests/${id}/cancel`, { method: 'POST' })
}

/** 承認が必要な設定の承認済みの休暇の取消の申請(承認者を指定)。承認不要の設定・取消の申請中・締められた日を含む休暇は422。応答は元の休暇の申請(cancellation付き)。 */
export function requestCompensatoryLeaveCancellation(id: string, input: RequestLeaveCancellationInput): Promise<CompensatoryLeaveRequest> {
  return apiFetch(`/compensatory-leave/requests/${id}/cancellation-requests`, { method: 'POST', body: input })
}

/** 管理者・人事担当者が対象社員の代休消化記録(usage)一覧を取得する(使用日の新しい順)。 */
export function fetchCompensatoryLeaveUsagesForUser(userId: string): Promise<CompensatoryLeaveUsage[]> {
  return apiFetch(`/compensatory-leave/usages/user/${userId}`)
}

/** 管理者による代休申請の取消(本人以外も対象)。承認済み(approved)の申請のみ取消可能で、
 *  紐づく消化記録(usage)をすべて一括で取り消す。 */
export function adminCancelCompensatoryLeaveRequest(requestId: string): Promise<CompensatoryLeaveRequest> {
  return apiFetch(`/compensatory-leave/requests/${requestId}/admin-cancel`, { method: 'POST' })
}

export interface GrantCompensatoryLeaveInput {
  user_id: string
  /** 休日出勤の実績日。この日が休日出勤でなければサーバー側で422になる。 */
  work_date: string
  expires_on?: string
  grant_reason?: string
}

/** 管理者による代休の手動付与。日数はサーバーが実績から導出するため入力しない。 */
export function grantCompensatoryLeave(input: GrantCompensatoryLeaveInput): Promise<CompensatoryLeaveGrant> {
  return apiFetch('/compensatory-leave/grants', { method: 'POST', body: input })
}

export interface BulkGrantCompensatoryLeaveInput {
  /** 再送を二重付与にしない識別子(UUID)。付与IDはこの値と利用者IDから決まる。 */
  request_id: string
  /** 個人の指定だけ(代休はグループの指定を受けない)。 */
  user_ids: string[]
  work_date: string
  expires_on?: string
  grant_reason?: string
}

/** 代休の手動付与の一括(全部か無しか)。1人でも付与できないと422(`bulk_operation_rejected`)で何も付与しない。 */
export function bulkGrantCompensatoryLeave(input: BulkGrantCompensatoryLeaveInput): Promise<ManualBulkGrantResponse> {
  return apiFetch('/compensatory-leave/grants/bulk', { method: 'POST', body: input })
}

export function fetchCompensatoryLeaveGrantsForUser(userId: string): Promise<CompensatoryLeaveGrant[]> {
  return apiFetch(`/compensatory-leave/grants/user/${userId}`)
}

/** 使用日数が0の付与のみ取消可能(422で拒否される場合がある)。付与元(自動導出/手動)を問わず利用できる。 */
export function revokeCompensatoryLeaveGrant(grantId: string, reason?: string): Promise<CompensatoryLeaveGrant> {
  return apiFetch(`/compensatory-leave/grants/${grantId}/revoke`, { method: 'POST', body: { reason } })
}

/** 自分の代休履歴(付与・申請・承認・差戻し・取消・消化)を新しい順に取得する。 */
export function fetchMyCompensatoryLeaveHistory(): Promise<StoredEvent[]> {
  return apiFetch('/compensatory-leave/history/mine')
}

/** 管理者・人事担当者が対象社員の代休履歴を取得する。 */
export function fetchCompensatoryLeaveHistoryForUser(userId: string): Promise<StoredEvent[]> {
  return apiFetch(`/compensatory-leave/history/user/${userId}`)
}
