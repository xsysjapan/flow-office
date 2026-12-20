import { Badge } from '../ui/badge'

export interface InputSourceBadgeProps {
  /** 表示ラベル。`lib/inputSource.ts`の変換関数で作る(打刻は`labelForPunchSource`、監査ログは`labelForOperationRoute`)。 */
  label: string
}

/**
 * 操作経路(入力元)を示す小さいバッジ。色で区別せず、ラベルの文字で入力元を示す。
 * ラベルの意味づけはこのコンポーネントに持たせない(汎用の表示部品に保つ)。
 */
export function InputSourceBadge({ label }: InputSourceBadgeProps) {
  return <Badge variant="outline">{label}</Badge>
}
