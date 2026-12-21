import { describe, expect, it } from 'vitest'
import { SCOPE_LABELS, SELECTABLE_SCOPES, isScopeSelectable, isWriteScope } from './integrationScopes'

/** スコープの表示名の統一表(docs/changesets/20261221-ui-polish-wizard-warnings-labels/spec.md §1.3)。backendのUnitテストと同じ文字列。 */
const UNIFIED_LABELS: Record<string, string> = {
  'profile:self:read': '自分のプロフィールを閲覧する',
  'attendance:self:read': '自分の勤怠を閲覧する',
  'attendance:self:clock': '自分の打刻を行う',
  'attendance:self:draft': '自分の月次勤怠下書きを作成・編集する',
  'attendance:self:update': '自分の日次勤怠を編集する',
  'attendance:self:validate': '自分の月次勤怠下書きを検証する',
  'attendance:self:submit': '自分の月次勤怠を提出する',
  'leave:self:read': '自分の休暇(有給・特別休暇・代休)を閲覧する',
  'leave:self:create': '自分の有給・特別休暇を申請する',
  'schedule:self:read': '自分の勤務予定を閲覧する',
  'approver:search': '承認者候補(氏名・所属)を検索する',
  'report:self:import': '作業報告書を取り込む',
  'notifications:self:read': '自分の通知を閲覧する',
  'tasks:self:read': '自分の申請・タスクを閲覧する',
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
})
