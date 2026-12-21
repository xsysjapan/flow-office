import { describe, expect, it } from 'vitest'
import { SCOPE_LABELS, SELECTABLE_SCOPES, isScopeSelectable, isWriteScope } from './integrationScopes'

describe('integrationScopes (新しい読み取りスコープ)', () => {
  it('lists notifications:self:read and tasks:self:read as selectable with the agreed labels', () => {
    const notifications = SELECTABLE_SCOPES.find((scope) => scope.value === 'notifications:self:read')
    const tasks = SELECTABLE_SCOPES.find((scope) => scope.value === 'tasks:self:read')

    expect(notifications?.label).toBe('自分の通知の参照')
    expect(tasks?.label).toBe('自分の申請・タスクの参照')
    expect(SCOPE_LABELS['notifications:self:read']).toBe('自分の通知の参照')
    expect(SCOPE_LABELS['tasks:self:read']).toBe('自分の申請・タスクの参照')
  })

  it('treats the new read scopes as read-only, so they are selectable without write permission', () => {
    for (const scope of ['notifications:self:read', 'tasks:self:read'] as const) {
      expect(isWriteScope(scope)).toBe(false)
      expect(isScopeSelectable(scope, { canGrantWrite: false, granted: false })).toBe(true)
    }
  })
})
