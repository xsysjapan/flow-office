import { useState, type ReactNode } from 'react'
import { Button } from '../Button/Button'

export interface WizardStep {
  title: string
  content: ReactNode
}

export interface StepWizardProps {
  steps: WizardStep[]
  /** 最終ステップの完了ボタンを押したときに呼ぶ。 */
  onFinish: () => void
  /** 最終ステップの完了ボタンの文言。既定は「閉じる」。 */
  finishLabel?: string
  /** そのステップから次へ(完了)進めるか。falseなら次へ(完了)ボタンをdisabledにする。既定は常にtrue。 */
  canProceed?: (stepIndex: number) => boolean
  /**
   * 次へを押したときに呼ぶ(最終ステップの前のステップで、発行などの副作用が要る場合に使う)。
   * falseを返す、または例外になった場合は進まない。Promiseの完了を待つ間は次へをdisabledにする。
   */
  onBeforeNext?: (stepIndex: number) => Promise<boolean> | boolean
}

export function StepWizard({ steps, onFinish, finishLabel = '閉じる', canProceed, onBeforeNext }: StepWizardProps) {
  const [index, setIndex] = useState(0)
  const [isChecking, setIsChecking] = useState(false)

  const isFirst = index === 0
  const isLast = index === steps.length - 1
  const current = steps[index]
  const allowed = canProceed ? canProceed(index) : true
  const actionDisabled = !allowed || isChecking

  async function handleNext() {
    if (onBeforeNext) {
      setIsChecking(true)
      let ok = false
      try {
        ok = await onBeforeNext(index)
      } catch {
        ok = false
      } finally {
        setIsChecking(false)
      }
      if (!ok) return
    }
    setIndex((i) => i + 1)
  }

  return (
    <div className="flex flex-col gap-4">
      <ol aria-label="手順" className="flex flex-wrap gap-2 text-xs text-muted-foreground">
        {steps.map((step, i) => (
          <li
            key={i}
            aria-current={i === index ? 'step' : undefined}
            className={i === index ? 'font-semibold text-foreground' : undefined}
          >
            <span aria-hidden="true">{i + 1}. </span>
            {step.title}
          </li>
        ))}
      </ol>

      <div className="flex flex-col gap-2">
        <h3 className="text-base font-semibold text-foreground">
          ステップ {index + 1}/{steps.length}: {current.title}
        </h3>
        <div className="text-sm text-foreground">{current.content}</div>
      </div>

      <div className="flex justify-between gap-2 border-t pt-4">
        <Button variant="secondary" disabled={isFirst || isChecking} onClick={() => setIndex((i) => i - 1)}>
          戻る
        </Button>
        {isLast ? (
          <Button disabled={actionDisabled} onClick={onFinish}>
            {finishLabel}
          </Button>
        ) : (
          <Button disabled={actionDisabled} onClick={handleNext}>
            次へ
          </Button>
        )}
      </div>
    </div>
  )
}
