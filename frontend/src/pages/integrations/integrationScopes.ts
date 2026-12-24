import type { IntegrationScopeType } from '../../api/types'

/** 常に許可される必須スコープ。外せない。 */
export const REQUIRED_SCOPE: IntegrationScopeType = 'profile:self:read'

/** 更新系(書き込みを伴う)スコープ。バックエンドの McpLinkScopePolicy::WRITE_SCOPES と揃える。 */
const WRITE_SCOPES: ReadonlySet<IntegrationScopeType> = new Set<IntegrationScopeType>([
  'attendance:self:clock',
  'attendance:self:draft',
  'attendance:self:update',
  'attendance:self:validate',
  'attendance:self:submit',
  'attendance:self:punch_correct',
  'leave:self:create',
  'report:self:import',
  'approvals:self:decide',
])

/** 「連携を始める」(個人トークンの発行)と「許可する操作を変更」で選べるスコープ(必須を除く)。 */
export const SELECTABLE_SCOPES: Array<{ value: IntegrationScopeType; label: string }> = [
  { value: 'attendance:self:read', label: '自分の勤怠を閲覧する' },
  { value: 'attendance:self:clock', label: '自分の打刻を行う' },
  { value: 'attendance:self:punch_correct', label: '自分の打刻を訂正・削除する' },
  { value: 'attendance:self:draft', label: '自分の月次勤怠下書きを作成・編集する' },
  { value: 'attendance:self:update', label: '自分の日次勤怠を編集する' },
  { value: 'attendance:self:validate', label: '自分の月次勤怠下書きを検証する' },
  { value: 'attendance:self:submit', label: '自分の月次勤怠を提出する' },
  { value: 'leave:self:read', label: '自分の休暇(有給・特別休暇・代休)を閲覧する' },
  { value: 'leave:self:create', label: '自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する' },
  { value: 'schedule:self:read', label: '自分の勤務予定を閲覧する' },
  { value: 'approver:search', label: '承認者候補(氏名・所属)を検索する' },
  { value: 'report:self:import', label: '作業報告書を取り込む' },
  { value: 'notifications:self:read', label: '自分の通知を閲覧する' },
  { value: 'tasks:self:read', label: '自分の申請・タスクを閲覧する' },
  { value: 'approvals:self:read', label: '自分が承認者の申請を閲覧する' },
  { value: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する' },
]

/** 項目ごとの注意書き。許可画面・連携の作成・許可する操作の変更で、その項目の下に出す。 */
const SCOPE_NOTES: Record<string, string> = {
  'approvals:self:decide':
    '承認は取り消せません。この連携から承認すると、申請の処理(休暇の付与消化など)がそのまま進みます。',
}

/**
 * 画面に表示する選択肢。付与できるスコープ(`grantable`)だけを残す。ただし既に付与済み(`granted`)のものは
 * 付与できる一覧に無くても残す(外せるようにするため)。
 */
export function visibleSelectableScopes(
  grantable: readonly string[],
  granted: readonly string[] = [],
): Array<{ value: IntegrationScopeType; label: string }> {
  return SELECTABLE_SCOPES.filter((scope) => grantable.includes(scope.value) || granted.includes(scope.value))
}

export function scopeNote(scope: string): string | undefined {
  return SCOPE_NOTES[scope]
}

export const SCOPE_LABELS: Record<IntegrationScopeType, string> = {
  'profile:self:read': '自分のプロフィールを閲覧する',
  ...Object.fromEntries(SELECTABLE_SCOPES.map((s) => [s.value, s.label])),
} as Record<IntegrationScopeType, string>

export function isWriteScope(scope: IntegrationScopeType): boolean {
  return WRITE_SCOPES.has(scope)
}

/**
 * 許可する操作として新たに選べるか。更新系は、その連携で更新系を許可できる(`canGrantWrite`)か、
 * すでに許可済み(`granted`。外す=縮小は常に可)のときだけ選べる。
 */
export function isScopeSelectable(
  scope: IntegrationScopeType,
  options: { canGrantWrite: boolean; granted: boolean },
): boolean {
  return !isWriteScope(scope) || options.canGrantWrite || options.granted
}

/** 順序を無視して、同じスコープの集合かどうか。 */
export function isSameScopeSet(a: readonly string[], b: readonly string[]): boolean {
  const setA = new Set(a)
  const setB = new Set(b)
  return setA.size === setB.size && [...setA].every((scope) => setB.has(scope))
}
