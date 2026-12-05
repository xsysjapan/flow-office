import { UserPicker, type UserPickerProps } from '../UserPicker/UserPicker'

/** 承認を実行できる(approval.execute)社員だけを候補にする、承認者の選択で使う権限。 */
export const APPROVER_PERMISSION = 'approval.execute'

export type ApproverPickerProps = Pick<UserPickerProps, 'id' | 'value' | 'onChange' | 'placeholder'>

/**
 * 承認者を選ぶ入力。`UserPicker`を包み、承認を実行できる社員(承認ルートが通す人。globalと承認タスクスコープの
 * どちらでも可)だけを候補にする。承認者を選ぶ画面は`UserPicker`を直接使わずこの部品を使う。
 * 将来「承認種類ごとの承認者」へ変えるときも、差し替えはここ1か所で済む。
 */
export function ApproverPicker({ id, value, onChange, placeholder }: ApproverPickerProps) {
  return (
    <UserPicker
      id={id}
      value={value}
      onChange={onChange}
      placeholder={placeholder}
      permission={APPROVER_PERMISSION}
      matchesAnyScope
    />
  )
}
