import { useQuery } from '@tanstack/react-query'
import { fetchMyCompensatoryLeaveRequests } from '../api/compensatoryLeave'
import { fetchMyPaidLeaveRequests } from '../api/paidLeave'
import { fetchMySpecialLeaveRequests } from '../api/specialLeave'
import type { CompensatoryLeaveRequest, Paginated, PaidLeaveRequest, SpecialLeaveRequest } from '../api/types'
import type { LeaveKind } from '../components/LeaveCancelDialog/LeaveCancelDialog'

export type MyLeaveRequest = PaidLeaveRequest | SpecialLeaveRequest | CompensatoryLeaveRequest

type Page = Pick<Paginated<MyLeaveRequest>, 'data' | 'meta'>

const FETCHERS: Record<LeaveKind, (page: number) => Promise<Page>> = {
  paid: (page) => fetchMyPaidLeaveRequests({ page }),
  special: (page) => fetchMySpecialLeaveRequests({ page }),
  compensatory: (page) => fetchMyCompensatoryLeaveRequests({ page }),
}

/** 自分の休暇の申請の一覧(ページング)を先頭から探して、IDが一致する1件を返す(無ければnull)。 */
export async function findMyLeaveRequest(kind: LeaveKind, id: string): Promise<MyLeaveRequest | null> {
  const fetchPage = FETCHERS[kind]
  for (let page = 1; ; page++) {
    const result = await fetchPage(page)
    const found = result.data.find((request) => request.id === id)
    if (found) return found
    if (page >= result.meta.last_page) return null
  }
}

/** 休暇の申請をIDで取得する(個別取得のAPIが無いため、自分の申請の一覧から探す)。 */
export function useMyLeaveRequestLookup(kind: LeaveKind, id: string | null) {
  return useQuery({
    queryKey: [kind, 'leave-request-lookup', id],
    queryFn: () => findMyLeaveRequest(kind, id as string),
    enabled: Boolean(id),
  })
}
