import { useEffect, useState, type ReactNode } from 'react'
import { ApiError } from '../../api/client'
import { notify } from '../../lib/notify'
import { ConfirmActionDialog } from '../ConfirmActionDialog/ConfirmActionDialog'

export interface BulkActionFailure {
  id: string
  /** 失敗した対象の表示名(タスクのタイトルなど)。 */
  label: string
  /** 利用者向けの理由(`ApiError`のメッセージ)。内部例外の文言は渡さない。 */
  message: string
}

export interface BulkActionResult {
  succeededIds: string[]
  failures: BulkActionFailure[]
}

export const BULK_REJECTED_NOTICE =
  '選んだ対象のうち、処理できないものがあります。何も処理していません。対象を選び直してください。'

export interface BulkActionDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  /** 「〜しますか?」の形。 */
  title: string
  /** 対象の要約(「選択した3件」、内訳、変更不要の件数など)。インライン要素で渡す。 */
  summary: ReactNode
  /** 操作の結果の説明。 */
  description?: ReactNode
  /** 入力欄など。 */
  children?: ReactNode
  /** 「3件を〇〇」の形。 */
  confirmLabel: string
  confirmDisabled?: boolean
  /** 処理できない対象がある(`bulk_operation_rejected`)ときの結果表示のタイトル。省略時は「実行結果」。 */
  resultTitle?: string
  /**
   * 実行する。一括APIを1回呼び、全件成功なら`succeededIds`に対象のIDを詰めて返す。失敗時は例外を投げる
   * (ダイアログは開いたままErrorMessageを出し、選択も残る)。
   */
  onExecute: () => Promise<BulkActionResult>
  /** 成功した対象のID。呼び出し側が選択から外す。一部失敗でも成功分だけ即座に呼ばれる。 */
  onSucceeded: (succeededIds: string[]) => void
  /** 成功トーストの文言。 */
  successMessage: (count: number) => string
  /**
   * 結果の形。一括APIを1回呼ぶ全か無しの形だけを扱う(既定)。`onExecute`が返れば全件成功として閉じる。
   * `ApiError`の`code === 'bulk_operation_rejected'`なら失敗した対象と理由の一覧を出し、選択は残す
   * (`onSucceeded`を呼ばない)。それ以外のエラーは通常のエラー表示。
   */
  resultMode?: 'allOrNothing'
  /** `allOrNothing`で、応答に表示名が無い対象の表示名(ID→表示名)。 */
  itemLabels?: Record<string, string>
}

/**
 * 一括操作の確認・入力・結果表示を行うダイアログ(`ConfirmActionDialog`の制御モードの上に組む)。
 * 実行中は閉じられない。全件成功なら閉じて成功トースト。処理できない対象があれば(`bulk_operation_rejected`)
 * 開いたまま内訳を出し「閉じる」だけにする。例外は開いたままErrorMessageで出す。
 */
export function BulkActionDialog({
  open,
  onOpenChange,
  title,
  summary,
  description,
  children,
  confirmLabel,
  confirmDisabled = false,
  resultTitle = '実行結果',
  onExecute,
  onSucceeded,
  successMessage,
  itemLabels,
}: BulkActionDialogProps) {
  const [isRunning, setIsRunning] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const [rejected, setRejected] = useState<ApiError | null>(null)

  // 開き直すたびに前回の結果・エラーを消す
  useEffect(() => {
    if (open) {
      setError(null)
      setRejected(null)
    }
  }, [open])

  const handleOpenChange = (next: boolean) => {
    if (isRunning) return
    onOpenChange(next)
  }

  const handleExecute = async () => {
    setError(null)
    setIsRunning(true)
    try {
      const executed = await onExecute()
      onSucceeded(executed.succeededIds)
      if (executed.succeededIds.length > 0) notify.success(successMessage(executed.succeededIds.length))
      onOpenChange(false)
    } catch (e) {
      if (e instanceof ApiError && e.code === 'bulk_operation_rejected') {
        setRejected(e)
      } else {
        setError(e)
      }
    } finally {
      setIsRunning(false)
    }
  }

  if (rejected) {
    return (
      <ConfirmActionDialog
        open={open}
        onOpenChange={handleOpenChange}
        title={resultTitle}
        description={BULK_REJECTED_NOTICE}
        confirmLabel="閉じる"
        confirmVariant="secondary"
        hideCancel
        onConfirm={() => handleOpenChange(false)}
      >
        <ul className="list-disc pl-5 text-sm text-foreground">
          {(rejected.items ?? []).map((item, index) => (
            <li key={`${item.id}-${index}`}>
              {item.label ?? itemLabels?.[item.id] ?? '対象(名称不明)'}: {item.message}
            </li>
          ))}
        </ul>
      </ConfirmActionDialog>
    )
  }

  return (
    <ConfirmActionDialog
      open={open}
      onOpenChange={handleOpenChange}
      title={title}
      description={summary}
      confirmLabel={confirmLabel}
      confirmVariant="primary"
      confirmDisabled={confirmDisabled}
      isPending={isRunning}
      cancelDisabled={isRunning}
      error={error ?? undefined}
      onConfirm={() => void handleExecute()}
    >
      {children}
      {description && <p className="text-sm text-muted-foreground">{description}</p>}
    </ConfirmActionDialog>
  )
}
