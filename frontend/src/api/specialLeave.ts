import { apiFetch } from './client'
import type {
  Paginated,
  PaidLeaveType,
  SpecialLeaveGrant,
  SpecialLeaveGrantRule,
  SpecialLeaveGrantRuleTargetUser,
  SpecialLeaveRequest,
  RequestLeaveCancellationInput,
  SpecialLeaveType,
  SpecialLeaveUsage,
  StoredEvent,
  ManualBulkGrantResponse,
  ManualGrantTargetInput,
} from './types'

export function fetchSpecialLeaveTypes(): Promise<SpecialLeaveType[]> {
  return apiFetch('/special-leave/types')
}

export interface CreateSpecialLeaveTypeInput {
  name: string
  is_active?: boolean
  /** falseの場合、事前の付与(残数)が無くても申請できる(忌引・代休等)。省略時はtrue。 */
  requires_grant?: boolean
}

export function createSpecialLeaveType(input: CreateSpecialLeaveTypeInput): Promise<SpecialLeaveType> {
  return apiFetch('/special-leave/types', { method: 'POST', body: input })
}

export interface UpdateSpecialLeaveTypeInput {
  name: string
  is_active?: boolean
  requires_grant?: boolean
}

export function updateSpecialLeaveType(id: string, input: UpdateSpecialLeaveTypeInput): Promise<SpecialLeaveType> {
  return apiFetch(`/special-leave/types/${id}`, { method: 'PUT', body: input })
}

export function fetchMySpecialLeaveGrants(): Promise<SpecialLeaveGrant[]> {
  return apiFetch('/special-leave/grants/mine')
}

export function fetchSpecialLeaveGrantsForUser(userId: string): Promise<SpecialLeaveGrant[]> {
  return apiFetch(`/special-leave/grants/user/${userId}`)
}

export function fetchSpecialLeaveGrantRules(): Promise<SpecialLeaveGrantRule[]> {
  return apiFetch('/special-leave/grant-rules')
}

export interface CreateSpecialLeaveGrantRuleInput {
  special_leave_type_id: string
  name: string
  work_style_id?: string
  min_attendance_rate?: number
  first_grant_after_months?: number
  grant_cycle_months?: number
  expires_after_months?: number
  is_active?: boolean
  steps?: Array<{ continuous_service_months: number; grant_days: number }>
}

export function createSpecialLeaveGrantRule(input: CreateSpecialLeaveGrantRuleInput): Promise<SpecialLeaveGrantRule> {
  return apiFetch('/special-leave/grant-rules', { method: 'POST', body: input })
}

/** ルールの対象条件(雇用形態/勤務体系)にマッチする社員の軽量一覧を取得する(対象社員セクション用)。 */
export function fetchSpecialLeaveGrantRuleTargetUsers(ruleId: string): Promise<SpecialLeaveGrantRuleTargetUser[]> {
  return apiFetch(`/special-leave/grant-rules/${ruleId}/target-users`)
}

export interface GrantSpecialLeaveInput {
  user_id: string
  special_leave_type_id: string
  granted_on: string
  /** 未指定の場合は失効しない付与になる。 */
  expires_on?: string
  granted_days: number
  grant_reason?: string
}

export function grantSpecialLeave(input: GrantSpecialLeaveInput): Promise<SpecialLeaveGrant> {
  return apiFetch('/special-leave/grants', { method: 'POST', body: input })
}

export type BulkGrantSpecialLeaveInput = ManualGrantTargetInput & {
  /** 再送を二重付与にしない識別子(UUID)。付与IDはこの値と利用者IDから決まる。 */
  request_id: string
  special_leave_type_id: string
  granted_on: string
  /** 未指定の場合は失効しない付与になる。 */
  expires_on?: string
  granted_days: number
  grant_reason?: string
}

/** 特別休暇の手動付与の一括(全部か無しか)。1人でも付与できないと422(`bulk_operation_rejected`)で何も付与しない。 */
export function bulkGrantSpecialLeave(input: BulkGrantSpecialLeaveInput): Promise<ManualBulkGrantResponse> {
  return apiFetch('/special-leave/grants/bulk', { method: 'POST', body: input })
}

/** 使用日数が0の付与のみ取消可能(422で拒否される場合がある)。 */
/** 取り消していない付与の付与日数を変更する(使用済みの日数を下回る場合は422)。 */
export function changeSpecialLeaveGrantedDays(grantId: string, grantedDays: number, reason?: string): Promise<SpecialLeaveGrant> {
  return apiFetch(`/special-leave/grants/${grantId}/granted-days`, { method: 'PUT', body: { granted_days: grantedDays, reason } })
}

export function revokeSpecialLeaveGrant(grantId: string, reason?: string): Promise<SpecialLeaveGrant> {
  return apiFetch(`/special-leave/grants/${grantId}/revoke`, { method: 'POST', body: { reason } })
}

export interface FetchMySpecialLeaveRequestsParams {
  page?: number
  /** 指定するとその日(Y-m-d)の申請だけを返す。 */
  targetDate?: string
}

/** 自分の申請一覧。対象日の降順に20件ずつのページング。 */
export function fetchMySpecialLeaveRequests(params: FetchMySpecialLeaveRequestsParams = {}): Promise<Pick<Paginated<SpecialLeaveRequest>, 'data' | 'meta'>> {
  return apiFetch('/special-leave/requests/mine', { query: { page: params.page, target_date: params.targetDate } })
}

/** 自分の特別休暇申請を1件取得する(本人以外・存在しないIDは404)。 */
export function fetchSpecialLeaveRequest(id: string): Promise<SpecialLeaveRequest> {
  return apiFetch(`/special-leave/requests/${id}`)
}

export interface CreateSpecialLeaveRequestInput {
  special_leave_type_id: string
  /** 申請する日(Y-m-d、1日以上、昇順)。2日以上は取得単位が全休だけで、1回の送信が1つの申請になる。 */
  dates: string[]
  leave_type: PaidLeaveType
  hours?: number
  /** system_settings.special_leave_requires_approval が false の場合は省略可(承認不要)。 */
  approver_user_id?: string
  reason?: string
  /** 「申請し直す」の元の(差戻しされた)申請のワークフローID(承認が必要な設定の申請だけが使う)。 */
  resubmission_of?: string
}

/** 承認不要の設定(special_leave_requires_approval=false)の直接の申請。承認が必要な設定では422になる。 */
export function createSpecialLeaveRequest(input: CreateSpecialLeaveRequestInput): Promise<SpecialLeaveRequest> {
  return apiFetch('/special-leave/requests', { method: 'POST', body: input })
}

/** 承認が必要な設定(special_leave_requires_approval=true)の申請(承認者を指定してワークフローを作る)。承認不要の設定では422になる。 */
export function createSpecialLeaveWorkflowRequest(input: CreateSpecialLeaveRequestInput): Promise<SpecialLeaveRequest> {
  return apiFetch('/special-leave/requests/workflow', { method: 'POST', body: input })
}

export function cancelSpecialLeaveRequest(id: string): Promise<SpecialLeaveRequest> {
  return apiFetch(`/special-leave/requests/${id}/cancel`, { method: 'POST' })
}

/** 承認が必要な設定の承認済みの休暇の取消の申請(承認者を指定)。承認不要の設定・取消の申請中・締められた日を含む休暇は422。応答は元の休暇の申請(cancellation付き)。 */
export function requestSpecialLeaveCancellation(id: string, input: RequestLeaveCancellationInput): Promise<SpecialLeaveRequest> {
  return apiFetch(`/special-leave/requests/${id}/cancellation-requests`, { method: 'POST', body: input })
}

/** 管理者・人事担当者が対象社員の特別休暇消化記録(usage)一覧を取得する(使用日の新しい順)。 */
export function fetchSpecialLeaveUsagesForUser(userId: string): Promise<SpecialLeaveUsage[]> {
  return apiFetch(`/special-leave/usages/user/${userId}`)
}

/** 管理者による特別休暇申請の取消(本人以外も対象)。承認済み(approved)の申請のみ取消可能で、
 *  紐づく消化記録(usage)をすべて一括で取り消す。 */
export function adminCancelSpecialLeaveRequest(requestId: string): Promise<SpecialLeaveRequest> {
  return apiFetch(`/special-leave/requests/${requestId}/admin-cancel`, { method: 'POST' })
}

/** 自分の特別休暇履歴(付与・申請・承認・差戻し・取消・消化)を新しい順に取得する。 */
export function fetchMySpecialLeaveHistory(): Promise<StoredEvent[]> {
  return apiFetch('/special-leave/history/mine')
}

/** 管理者・人事担当者が対象社員の特別休暇履歴を取得する。 */
export function fetchSpecialLeaveHistoryForUser(userId: string): Promise<StoredEvent[]> {
  return apiFetch(`/special-leave/history/user/${userId}`)
}
