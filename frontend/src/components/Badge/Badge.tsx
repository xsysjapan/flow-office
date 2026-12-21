import type { ReactNode } from 'react'
import { Badge as UiBadge, type BadgeProps as UiBadgeProps } from '../ui/badge'

export type BadgeTone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

const toneMap: Record<BadgeTone, UiBadgeProps['variant']> = {
  neutral: 'neutral',
  info: 'info',
  success: 'success',
  warning: 'warning',
  danger: 'destructive',
}

export interface BadgeProps {
  tone?: BadgeTone
  children: ReactNode
  /** 長い文言を折り返す必要がある場合に指定する(既定は折り返さない)。 */
  className?: string
}

export function Badge({ tone = 'neutral', children, className }: BadgeProps) {
  return (
    <UiBadge
      role="status"
      aria-label={typeof children === 'string' ? children : undefined}
      variant={toneMap[tone]}
      className={className}
    >
      {children}
    </UiBadge>
  )
}
