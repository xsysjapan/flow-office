import { describe, expect, it } from 'vitest'
import {
  SCOPE_LABELS,
  SELECTABLE_SCOPES,
  isScopeSelectable,
  isWriteScope,
  scopeNote,
  visibleSelectableScopes,
} from './integrationScopes'

/** スコープの表示名の統一表(docs/changesets/20261221-ui-polish-wizard-warnings-labels/spec.md §1.3)。backendのUnitテストと同じ文字列。 */
const UNIFIED_LABELS: Record<string, string> = {
  'profile:self:read': '自分のプロフィールを閲覧する',
  'attendance:self:read': '自分の勤怠を閲覧する',
  'attendance:self:clock': '自分の打刻を行う',
  'attendance:self:punch_correct': '自分の打刻を訂正・削除する',
  'attendance:self:draft': '自分の月次勤怠下書きを作成・編集する',
  'attendance:self:update': '自分の日次勤怠を編集する',
  'attendance:self:validate': '自分の月次勤怠下書きを検証する',
  'attendance:self:submit': '自分の月次勤怠を提出する',
  'leave:self:read': '自分の休暇(有給・特別休暇・代休)を閲覧する',
  'leave:self:create': '自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する',
  'schedule:self:read': '自分の勤務予定を閲覧する',
  'approver:search': '承認者候補(氏名・所属)を検索する',
  'report:self:import': '作業報告書を取り込む',
  'notifications:self:read': '自分の通知を閲覧する',
  'tasks:self:read': '自分の申請・タスクを閲覧する',
  'approvals:self:read': '自分が承認者の申請を閲覧する',
  'approvals:self:decide': '自分が承認者の申請を承認・差戻し・却下する',
}

describe('integrationScopes (スコープ表示名の統一)', () => {
  it('uses the unified labels for every scope (profile included)', () => {
    expect(SCOPE_LABELS).toEqual(UNIFIED_LABELS)
  })

  it('lists notifications:self:read and tasks:self:read as selectable with the agreed labels', () => {
    const notifications = SELECTABLE_SCOPES.find((scope) => scope.value === 'notifications:self:read')
    const tasks = SELECTABLE_SCOPES.find((scope) => scope.value === 'tasks:self:read')

    expect(notifications?.label).toBe('自分の通知を閲覧する')
    expect(tasks?.label).toBe('自分の申請・タスクを閲覧する')
    expect(SCOPE_LABELS['notifications:self:read']).toBe('自分の通知を閲覧する')
    expect(SCOPE_LABELS['tasks:self:read']).toBe('自分の申請・タスクを閲覧する')
  })

  it('treats the new read scopes as read-only, so they are selectable without write permission', () => {
    for (const scope of ['notifications:self:read', 'tasks:self:read'] as const) {
      expect(isWriteScope(scope)).toBe(false)
      expect(isScopeSelectable(scope, { canGrantWrite: false, granted: false })).toBe(true)
    }
  })

  it('registers the punch-correct and approval scopes with the agreed labels', () => {
    expect(SCOPE_LABELS['attendance:self:punch_correct']).toBe('自分の打刻を訂正・削除する')
    expect(SCOPE_LABELS['approvals:self:read']).toBe('自分が承認者の申請を閲覧する')
    expect(SCOPE_LABELS['approvals:self:decide']).toBe('自分が承認者の申請を承認・差戻し・却下する')
    expect(SCOPE_LABELS['leave:self:create']).toBe('自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する')
  })

  it('classifies punch-correct and approval decide as write scopes, and approval read as read-only', () => {
    expect(isWriteScope('attendance:self:punch_correct')).toBe(true)
    expect(isWriteScope('approvals:self:decide')).toBe(true)
    expect(isWriteScope('approvals:self:read')).toBe(false)
    expect(isWriteScope('leave:self:create')).toBe(true)
  })

  it('does not let an unverified client newly grant the write scopes, but allows the read scope', () => {
    for (const scope of ['attendance:self:punch_correct', 'approvals:self:decide'] as const) {
      expect(isScopeSelectable(scope, { canGrantWrite: false, granted: false })).toBe(false)
      expect(isScopeSelectable(scope, { canGrantWrite: false, granted: true })).toBe(true)
      expect(isScopeSelectable(scope, { canGrantWrite: true, granted: false })).toBe(true)
    }
    expect(isScopeSelectable('approvals:self:read', { canGrantWrite: false, granted: false })).toBe(true)
  })

  it('keeps the new scopes in their group order (punch-correct after clock, approvals at the end)', () => {
    const values = SELECTABLE_SCOPES.map((scope) => scope.value)
    expect(values.indexOf('attendance:self:punch_correct')).toBe(values.indexOf('attendance:self:clock') + 1)
    expect(values.slice(-2)).toEqual(['approvals:self:read', 'approvals:self:decide'])
  })

  it('shows the irreversible-approval warning only for the decide scope', () => {
    expect(scopeNote('approvals:self:decide')).toBe(
      '承認は取り消せません。この連携から承認すると、申請の処理(休暇の付与消化など)がそのまま進みます。',
    )
    expect(scopeNote('approvals:self:read')).toBeUndefined()
    expect(scopeNote('attendance:self:clock')).toBeUndefined()
    expect(scopeNote('attendance:self:punch_correct')).toBeUndefined()
  })

  it('shows only the grantable scopes', () => {
    const values = visibleSelectableScopes(['attendance:self:read', 'leave:self:read']).map((scope) => scope.value)

    expect(values).toEqual(['attendance:self:read', 'leave:self:read'])
  })

  it('keeps an already granted scope visible even when it is not grantable', () => {
    const values = visibleSelectableScopes(['attendance:self:read'], ['approvals:self:read']).map((scope) => scope.value)

    expect(values).toEqual(['attendance:self:read', 'approvals:self:read'])
  })

  it('returns nothing when the grantable list is empty and nothing is granted', () => {
    expect(visibleSelectableScopes([])).toEqual([])
  })
})
