/** 分数を「H時間M分」の表記にする(時間が0なら「M分」、分が0なら「H時間」)。 */
export function formatMinutesAsDuration(minutes: number): string {
  const hours = Math.floor(minutes / 60)
  const remainingMinutes = minutes % 60

  if (hours === 0) return `${remainingMinutes}分`
  if (remainingMinutes === 0) return `${hours}時間`
  return `${hours}時間${remainingMinutes}分`
}

/**
 * 代休の残数・未充当の日数と分を画面の文言にする。0のものは出さず、両方あるときは「・」で続ける。
 * 両方とも0なら「0日」。
 */
export function formatCompensatoryAmount(days: number, minutes: number): string {
  const parts: string[] = []
  if (days > 0) parts.push(`${days}日`)
  if (minutes > 0) parts.push(formatMinutesAsDuration(minutes))
  return parts.length > 0 ? parts.join('・') : '0日'
}
