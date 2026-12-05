/**
 * Dateを実行環境のローカル日付の"YYYY-MM-DD"にする。`toISOString()`はUTCの暦日になるため、
 * JSTの早朝・深夜の実行で日付が前日・翌日にずれる(E2Eの日付は必ずこの関数で作る)。
 */
export function toLocalIsoDate(date: Date): string {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

/**
 * Dateを実行環境のローカル日時の"YYYY-MM-DDTHH:mm"にする。`toISOString().slice(0, 16)`は
 * UTCの時刻になるため、JSTの早朝・深夜の実行で日付が前日・翌日にずれる。
 */
export function toLocalIsoDateTimeMinutes(date: Date): string {
  const hours = String(date.getHours()).padStart(2, '0')
  const minutes = String(date.getMinutes()).padStart(2, '0')
  return `${toLocalIsoDate(date)}T${hours}:${minutes}`
}
