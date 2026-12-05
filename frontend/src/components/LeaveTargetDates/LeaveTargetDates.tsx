import { X } from 'lucide-react'
import { LEAVE_REQUEST_MAX_DATES, exceedsLeaveDateLimit, workingDateCount } from '../../utils/leaveDates'

interface LeaveTargetDatesProps {
  /** 選んだ日(昇順)。 */
  dates: string[]
  /** 勤務予定の無い日(申請できない)。 */
  nonWorkingDates?: string[]
  /** 指定すると各日に削除ボタンを出す(期間の指定では出さない)。 */
  onRemove?: (date: string) => void
}

/** 休暇の申請で選んだ日の一覧。勤務予定の無い日はその場で示す(送信は呼び出し側で止める)。 */
export function LeaveTargetDates({ dates, nonWorkingDates = [], onRemove }: LeaveTargetDatesProps) {
  if (dates.length === 0) return null

  const workingCount = workingDateCount(dates, nonWorkingDates)
  const exceedsLimit = exceedsLeaveDateLimit(dates, nonWorkingDates)

  return (
    <div className="flex flex-col gap-1.5">
      <ul className="flex flex-wrap gap-1.5" aria-label={`選んだ日(${dates.length}日)`}>
        {dates.map((date) => (
          <li
            key={date}
            className={
              nonWorkingDates.includes(date)
                ? 'inline-flex items-center gap-1 rounded-md border border-destructive bg-muted/30 py-1 pr-2 pl-2 text-sm text-destructive'
                : 'inline-flex items-center gap-1 rounded-md border border-border bg-muted/30 py-1 pr-2 pl-2 text-sm text-foreground'
            }
          >
            {date}
            {onRemove && (
              <button
                type="button"
                aria-label={`${date}を削除`}
                className="rounded-sm p-0.5 text-muted-foreground hover:bg-accent hover:text-foreground"
                onClick={() => onRemove(date)}
              >
                <X className="size-3.5" aria-hidden="true" />
              </button>
            )}
          </li>
        ))}
      </ul>
      {dates.length > 1 && <p className="text-xs text-muted-foreground">{dates.length}日分を1つの申請として送信します。</p>}
      <p className={exceedsLimit ? 'text-xs text-destructive' : 'text-xs text-muted-foreground'}>
        勤務日 {workingCount}日 / 上限{LEAVE_REQUEST_MAX_DATES}日
      </p>
      {exceedsLimit && (
        <p role="alert" className="text-xs text-destructive">
          一度に申請できるのは{LEAVE_REQUEST_MAX_DATES}日までです。日付を減らしてから送信してください。
        </p>
      )}
      {nonWorkingDates.map((date) => (
        <p key={date} role="alert" className="text-xs text-destructive">
          {date}は勤務予定日ではないため申請できません。
        </p>
      ))}
    </div>
  )
}
