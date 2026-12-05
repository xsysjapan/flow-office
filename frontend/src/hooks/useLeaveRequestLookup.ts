import { useQuery } from '@tanstack/react-query'
import { ApiError } from '../api/client'
import { fetchCompensatoryLeaveRequest } from '../api/compensatoryLeave'
import { fetchPaidLeaveRequest } from '../api/paidLeave'
import { fetchSpecialLeaveRequest } from '../api/specialLeave'
import type { CompensatoryLeaveRequest, PaidLeaveRequest, SpecialLeaveRequest } from '../api/types'
import type { LeaveKind } from '../components/LeaveCancelDialog/LeaveCancelDialog'

export type MyLeaveRequest = PaidLeaveRequest | SpecialLeaveRequest | CompensatoryLeaveRequest

const FETCHERS: Record<LeaveKind, (id: string) => Promise<MyLeaveRequest>> = {
  paid: (id) => fetchPaidLeaveRequest(id),
  special: (id) => fetchSpecialLeaveRequest(id),
  compensatory: (id) => fetchCompensatoryLeaveRequest(id),
}

/**
 * 自分の休暇の申請を個別取得する。他人の申請と存在しないIDは404(存在を知らせない)なので、
 * 見つからないことを表す null を返す。一覧は走査しない。
 */
export async function fetchMyLeaveRequest(kind: LeaveKind, id: string): Promise<MyLeaveRequest | null> {
  try {
    return await FETCHERS[kind](id)
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) return null
    throw error
  }
}

/** 休暇の申請をIDで取得する(本人の申請のみ。見つからなければ data は null)。 */
export function useMyLeaveRequestLookup(kind: LeaveKind, id: string | null) {
  return useQuery({
    queryKey: [kind, 'leave-request-lookup', id],
    queryFn: () => fetchMyLeaveRequest(kind, id as string),
    enabled: Boolean(id),
  })
}
