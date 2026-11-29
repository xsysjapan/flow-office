import { useMemo } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import type { RequestLeaveCancellationInput } from '../api/types'
import {
  adminCancelSpecialLeaveRequest,
  bulkGrantSpecialLeave,
  cancelSpecialLeaveRequest,
  requestSpecialLeaveCancellation,
  createSpecialLeaveGrantRule,
  createSpecialLeaveRequest,
  createSpecialLeaveWorkflowRequest,
  createSpecialLeaveType,
  fetchMySpecialLeaveGrants,
  fetchMySpecialLeaveHistory,
  fetchMySpecialLeaveRequests,
  fetchSpecialLeaveGrantRules,
  fetchSpecialLeaveGrantRuleTargetUsers,
  fetchSpecialLeaveGrantsForUser,
  fetchSpecialLeaveHistoryForUser,
  fetchSpecialLeaveTypes,
  fetchSpecialLeaveUsagesForUser,
  grantSpecialLeave,
  changeSpecialLeaveGrantedDays,
  revokeSpecialLeaveGrant,
  updateSpecialLeaveType,
  type BulkGrantSpecialLeaveInput,
  type CreateSpecialLeaveGrantRuleInput,
  type CreateSpecialLeaveRequestInput,
  type CreateSpecialLeaveTypeInput,
  type GrantSpecialLeaveInput,
  type UpdateSpecialLeaveTypeInput,
  type FetchMySpecialLeaveRequestsParams,
} from '../api/specialLeave'

const TYPES_KEY = ['special-leave', 'types']
const RULES_KEY = ['special-leave', 'grant-rules']
const MY_GRANTS_KEY = ['special-leave', 'grants', 'mine']
const MY_REQUESTS_KEY = ['special-leave', 'requests', 'mine']

/** 特別休暇メニューの表示可否(有効な種別が1件以上あるか)の判定にも使う。 */
export function useSpecialLeaveTypes(enabled = true) {
  return useQuery({ queryKey: TYPES_KEY, queryFn: fetchSpecialLeaveTypes, enabled })
}

/** 勤怠の休暇ビュー(leaves)は種別名を持たないため、種別ID→種別名の対応を表示用に返す。 */
export function useSpecialLeaveTypeNames(): Map<string, string> {
  const { data } = useSpecialLeaveTypes()
  return useMemo(() => new Map((data ?? []).map((type) => [type.id, type.name])), [data])
}

export function useCreateSpecialLeaveType() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CreateSpecialLeaveTypeInput) => createSpecialLeaveType(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: TYPES_KEY })
    },
  })
}

export function useUpdateSpecialLeaveType() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: UpdateSpecialLeaveTypeInput }) => updateSpecialLeaveType(id, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: TYPES_KEY })
    },
  })
}

export function useMySpecialLeaveGrants() {
  return useQuery({ queryKey: MY_GRANTS_KEY, queryFn: fetchMySpecialLeaveGrants })
}

export function useSpecialLeaveGrantsForUser(userId: string) {
  return useQuery({
    queryKey: ['special-leave', 'grants', 'user', userId],
    queryFn: () => fetchSpecialLeaveGrantsForUser(userId),
    enabled: Boolean(userId),
  })
}

export function useSpecialLeaveGrantRules() {
  return useQuery({ queryKey: RULES_KEY, queryFn: fetchSpecialLeaveGrantRules })
}

/** 付与ルールの対象社員一覧(対象社員セクション用)。展開時にのみ取得すればよいので `enabled` で制御する。 */
export function useSpecialLeaveGrantRuleTargetUsers(ruleId: string, enabled = true) {
  return useQuery({
    queryKey: ['special-leave', 'grant-rules', ruleId, 'target-users'],
    queryFn: () => fetchSpecialLeaveGrantRuleTargetUsers(ruleId),
    enabled,
  })
}

export function useCreateSpecialLeaveGrantRule() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CreateSpecialLeaveGrantRuleInput) => createSpecialLeaveGrantRule(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: RULES_KEY })
    },
  })
}

export function useGrantSpecialLeave() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: GrantSpecialLeaveInput) => grantSpecialLeave(input),
    onSuccess: (_data, input) => {
      void queryClient.invalidateQueries({ queryKey: ['special-leave', 'grants', 'user', input.user_id] })
    },
  })
}

/** 特別休暇の手動付与の一括(全部か無しか)。付与一覧を無効化する。 */
export function useBulkGrantSpecialLeave() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: BulkGrantSpecialLeaveInput) => bulkGrantSpecialLeave(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['special-leave', 'grants'] })
    },
  })
}

export function useChangeSpecialLeaveGrantedDays() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ grantId, grantedDays, reason }: { grantId: string; grantedDays: number; reason?: string }) =>
      changeSpecialLeaveGrantedDays(grantId, grantedDays, reason),
    onSuccess: (data) => {
      void queryClient.invalidateQueries({ queryKey: ['special-leave', 'grants', 'user', data.user_id] })
      void queryClient.invalidateQueries({ queryKey: ['special-leave', 'history', 'user', data.user_id] })
    },
  })
}

export function useRevokeSpecialLeaveGrant() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ grantId, reason }: { grantId: string; reason?: string }) => revokeSpecialLeaveGrant(grantId, reason),
    onSuccess: (data) => {
      void queryClient.invalidateQueries({ queryKey: ['special-leave', 'grants', 'user', data.user_id] })
    },
  })
}

export function useMySpecialLeaveRequests(params: FetchMySpecialLeaveRequestsParams = {}) {
  return useQuery({ queryKey: [...MY_REQUESTS_KEY, params], queryFn: () => fetchMySpecialLeaveRequests(params) })
}

/** 申請の入口は設定で分かれる: 承認が必要ならワークフローの入口、不要なら直接の申請(設定と違う入口は422)。 */
export function useCreateSpecialLeaveRequest(approvalRequired: boolean) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CreateSpecialLeaveRequestInput) =>
      approvalRequired ? createSpecialLeaveWorkflowRequest(input) : createSpecialLeaveRequest(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: MY_REQUESTS_KEY })
    },
  })
}

function useInvalidateSpecialLeaveRequests() {
  const queryClient = useQueryClient()

  return () => {
    void queryClient.invalidateQueries({ queryKey: MY_REQUESTS_KEY })
    void queryClient.invalidateQueries({ queryKey: MY_GRANTS_KEY })
  }
}

export function useCancelSpecialLeaveRequest() {
  const invalidate = useInvalidateSpecialLeaveRequests()

  return useMutation({
    mutationFn: (id: string) => cancelSpecialLeaveRequest(id),
    onSuccess: () => invalidate(),
  })
}

/** 承認が必要な設定の承認済みの休暇の取消の申請(承認者を指定)。 */
export function useRequestSpecialLeaveCancellation() {
  const invalidate = useInvalidateSpecialLeaveRequests()

  return useMutation({
    mutationFn: ({ id, ...input }: { id: string } & RequestLeaveCancellationInput) => requestSpecialLeaveCancellation(id, input),
    onSuccess: () => invalidate(),
  })
}

export function useMySpecialLeaveHistory() {
  return useQuery({ queryKey: ['special-leave', 'history', 'mine'], queryFn: fetchMySpecialLeaveHistory })
}

export function useSpecialLeaveHistoryForUser(userId: string) {
  return useQuery({
    queryKey: ['special-leave', 'history', 'user', userId],
    queryFn: () => fetchSpecialLeaveHistoryForUser(userId),
    enabled: Boolean(userId),
  })
}

function specialLeaveUsagesForUserKey(userId: string) {
  return ['special-leave', 'usages', 'user', userId]
}

export function useSpecialLeaveUsagesForUser(userId: string) {
  return useQuery({
    queryKey: specialLeaveUsagesForUserKey(userId),
    queryFn: () => fetchSpecialLeaveUsagesForUser(userId),
    enabled: Boolean(userId),
  })
}

/** 管理者による特別休暇申請の取消。取消対象社員のusages一覧を再取得する。 */
export function useAdminCancelSpecialLeaveRequest(userId: string) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (requestId: string) => adminCancelSpecialLeaveRequest(requestId),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: specialLeaveUsagesForUserKey(userId) })
    },
  })
}
