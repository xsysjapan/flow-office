import { useAuth } from '../auth/useAuth'
import { useShiftAssignments } from './useEmployeeShiftAssignments'

/**
 * 選んだ日のうち、自分の勤務予定の無い日(休暇を申請できない日)を返す。
 * 勤務予定は勤怠の予定のAPI(`useShiftAssignments`)で選んだ日の最小〜最大の範囲を1回で取る。
 * 取得前・取得に失敗したときは判定できないので空(送信してサーバーの422を項目の下に出す)。
 */
export function useLeaveNonWorkingDates(dates: string[]): string[] {
  const { user } = useAuth()
  const sorted = [...dates].sort()
  const { data } = useShiftAssignments(user?.id ?? '', sorted[0] ?? '', sorted[sorted.length - 1] ?? '')

  if (!data) return []

  const byDate = new Map(data.map((assignment) => [assignment.work_date.slice(0, 10), assignment]))
  return sorted.filter((date) => byDate.get(date)?.is_working_day === false)
}
