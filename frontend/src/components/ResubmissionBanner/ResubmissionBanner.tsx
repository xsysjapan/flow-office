import { Link } from 'react-router-dom'

export interface ResubmissionBannerProps {
  /** 元の(差戻しされた)ワークフローのID。指定すると「元の申請を開く」のリンクを出す。 */
  originId?: string
  /** 前回の差戻しの理由(新規申請画面など、理由を表示できる画面だけが渡す)。 */
  returned?: {
    comment: string | null
    returnedByName?: string | null
    returnedAt?: string | null
  }
  /** 前回の却下の理由(元の申請が却下されたときだけ渡す)。 */
  rejected?: {
    reason: string | null
    rejectedByName?: string | null
    rejectedAt?: string | null
  }
}

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString('ja-JP', { dateStyle: 'medium', timeStyle: 'short' })
}

/**
 * 「申請し直す」から遷移した画面の上部に出す表示。元の項目を入れた状態で開いていることと、
 * (あれば)前回の差戻し・却下の理由を示す。
 */
export function ResubmissionBanner({ originId, returned, rejected }: ResubmissionBannerProps) {
  return (
    <div className="flex flex-col gap-2">
      <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
        <p className="font-medium">{rejected ? '却下された申請を元にしています' : '差し戻された申請を元にしています'}</p>
        <p className="text-xs text-muted-foreground">
          元の申請の内容を入れています。確認して申請してください。
          {originId && (
            <>
              {' '}
              <Link to={`/requests/${originId}`} className="text-primary hover:underline">
                元の申請を開く
              </Link>
            </>
          )}
        </p>
      </div>
      {returned && (
        <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          <p className="font-medium">前回の差戻しの理由</p>
          <p>{returned.comment ?? '(コメントなし)'}</p>
          <p className="text-xs text-muted-foreground">
            {returned.returnedByName ?? '承認者'}
            {returned.returnedAt ? `・${formatDateTime(returned.returnedAt)}` : ''}
          </p>
        </div>
      )}
      {rejected && (
        <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          <p className="font-medium">前回の却下理由</p>
          <p>{rejected.reason ?? '(理由なし)'}</p>
          <p className="text-xs text-muted-foreground">
            {rejected.rejectedByName ?? '承認者'}
            {rejected.rejectedAt ? `・${formatDateTime(rejected.rejectedAt)}` : ''}
          </p>
        </div>
      )}
    </div>
  )
}
