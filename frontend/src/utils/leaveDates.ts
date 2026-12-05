import { addDays } from './weekDates'

/** 1回の休暇申請で指定できる勤務日の上限。backend の LeaveRequestDates::MAX_DATES と同じ値にする。 */
export const LEAVE_REQUEST_MAX_DATES = 40

/** 選んだ日のうち勤務予定のある日の件数(勤務予定の無い日を除く)。 */
export function workingDateCount(dates: string[], nonWorkingDates: string[] = []): number {
  return dates.filter((date) => !nonWorkingDates.includes(date)).length
}

/** 勤務日の件数が上限(LEAVE_REQUEST_MAX_DATES)を超えているか。超えるときは送信できない。 */
export function exceedsLeaveDateLimit(dates: string[], nonWorkingDates: string[] = []): boolean {
  return workingDateCount(dates, nonWorkingDates) > LEAVE_REQUEST_MAX_DATES
}

/** 申請の応答から日の一覧を取り出す(`dates`が無い旧形式の応答は`target_date`だけの1日として扱う)。 */
export function leaveDatesOf(request: { dates?: string[] | null; target_date?: string | null }): string[] {
  if (request.dates && request.dates.length > 0) return request.dates
  return request.target_date ? [request.target_date] : []
}

/** 期間(開始日〜終了日)を暦日1日ずつの"YYYY-MM-DD"配列に列挙する(両端含む)。 */
export function enumerateDates(from: string, to: string): string[] {
  const dates: string[] = []
  let cursor = from
  while (cursor <= to) {
    dates.push(cursor)
    cursor = addDays(cursor, 1)
  }
  return dates
}

/**
 * 休暇の日の一覧を表示用の文にする。1日はその日、暦日が連続する2日以上は「開始〜終了(N日)」、
 * 飛び飛びの日は「日付、日付(N日)」。空なら空文字。
 */
export function formatLeavePeriod(dates: string[]): string {
  if (dates.length === 0) return ''
  if (dates.length === 1) return dates[0]

  const isContiguous = dates.every((date, index) => index === 0 || addDays(dates[index - 1], 1) === date)
  return isContiguous
    ? `${dates[0]}〜${dates[dates.length - 1]}(${dates.length}日)`
    : `${dates.join('、')}(${dates.length}日)`
}
