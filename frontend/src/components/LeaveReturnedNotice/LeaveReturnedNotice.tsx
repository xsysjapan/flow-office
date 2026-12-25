import { Link } from 'react-router-dom'
import { useForwardState } from '../../navigation/backState'
import { Button } from '../Button/Button'

/**
 * 差し戻された休暇申請の案内と、その申請の申請詳細への導線。
 *
 * 差戻しは申請の終わりの結果(休暇は勤怠の休暇表示から外れる。提出も取消もできない)。申請者は申請詳細の
 * 「申請し直す」で、元の内容を入れた新しい申請を作る。
 * 導線は休暇申請の`workflow_request_id`(対応するワークフローのID)から申請詳細へ直接向ける。
 * `workflowRequestId`がnullのときは導線を出さない(案内の文だけ出す)。
 */
export function LeaveReturnedNotice({
  workflowRequestId,
  isRejection = false,
}: {
  workflowRequestId: string | null
  /** 承認者が却下したことによる差戻しか(`is_rejection`)。true のとき「却下されました」と表示する。 */
  isRejection?: boolean
}) {
  const forwardState = useForwardState()
  return (
    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
      <span>{isRejection ? '却下されました' : '差し戻されました'}。申請詳細の「申請し直す」で新しい申請を作れます。</span>
      {workflowRequestId !== null && (
        <Button asChild variant="secondary">
          <Link to={`/requests/${workflowRequestId}`} state={forwardState}>申請詳細を開く</Link>
        </Button>
      )}
    </div>
  )
}
