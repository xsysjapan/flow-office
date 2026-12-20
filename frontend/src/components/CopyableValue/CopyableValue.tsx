import { useEffect, useRef, useState } from 'react'
import { Button } from '../Button/Button'
import { cn } from '../../lib/utils'

export interface CopyableValueProps {
  value: string
  /** 値の意味を表す名称。グループのaria-labelにも使う。 */
  label: string
  /** 長い文章(依頼文など)を折り返して表示する。 */
  multiline?: boolean
}

const COPIED_MESSAGE_MS = 2000

export function CopyableValue({ value, label, multiline = false }: CopyableValueProps) {
  const [status, setStatus] = useState<'idle' | 'copied' | 'failed'>('idle')
  const valueRef = useRef<HTMLElement>(null)

  useEffect(() => {
    if (status !== 'copied') return
    const timer = setTimeout(() => setStatus('idle'), COPIED_MESSAGE_MS)
    return () => clearTimeout(timer)
  }, [status])

  function selectValue() {
    const element = valueRef.current
    if (!element) return
    const range = document.createRange()
    range.selectNodeContents(element)
    const selection = window.getSelection()
    selection?.removeAllRanges()
    selection?.addRange(range)
  }

  async function handleCopy() {
    try {
      await navigator.clipboard.writeText(value)
      setStatus('copied')
    } catch {
      selectValue()
      setStatus('failed')
    }
  }

  return (
    <div role="group" aria-label={label} className="flex flex-col gap-2">
      <span className="text-xs text-muted-foreground">{label}</span>
      <div className="flex items-start gap-2">
        <code
          ref={valueRef}
          className={cn(
            'min-w-0 flex-1 rounded-md border bg-muted px-3 py-2 font-mono text-sm text-foreground',
            multiline ? 'whitespace-pre-wrap break-words' : 'break-all',
          )}
        >
          {value}
        </code>
        <Button variant="secondary" onClick={handleCopy}>
          コピー
        </Button>
      </div>
      <p aria-live="polite" className="min-h-4 text-xs text-muted-foreground">
        {status === 'copied' && 'コピーしました'}
        {status === 'failed' && 'コピーできませんでした。値を選択してコピーしてください'}
      </p>
    </div>
  )
}
