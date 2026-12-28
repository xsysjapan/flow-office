import type { OAuthClientState, OAuthRefreshTokenPolicy, OAuthTrustBasis } from '../api/types'

/** 「固定」を選んだとき・表示するときの警告。管理画面・許可画面・API・MCP連携で同じ文言を使う。 */
export const REUSE_POLICY_WARNING =
  'このOAuth2クライアントを使う全員に適用されます。アプリが新しいリフレッシュトークンを保存しない場合にだけ「固定」を使ってください。リフレッシュトークンが漏れると、30日間、気づかずに使われる恐れがあります。'

/** 自動信頼ルールの初期の更新方式を「固定」にするときの警告。 */
export const RULE_REUSE_POLICY_WARNING =
  'このリダイレクトURLで新しく登録される全てのOAuth2クライアントに適用されます。アプリが新しいリフレッシュトークンを保存しない場合にだけ「固定」を使ってください。リフレッシュトークンが漏れると、30日間、気づかずに使われる恐れがあります。'

/** 自動信頼ルールの注意書き。ルールが使われるタイミングと、すでに登録されたOAuth2クライアントに影響しないことを書く。 */
export const RULE_NOTICE =
  'ルールは、OAuth2クライアントが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたOAuth2クライアントの信頼は変わりません。新しいリダイレクトURLは、未信頼のルールが自動で作られます。'

/** ブロックの確認ダイアログの本文。無効化・削除とは別の操作であることを書く。 */
export const BLOCK_CONFIRM_DESCRIPTION =
  'このOAuth2クライアントの新しい許可を止め、すでにある連携の呼び出しも止めます。トークンは失効しません。解除すると元に戻ります。無効化・削除とは別の操作です。'

/** ブロックの限界の説明。ブロックの確認ダイアログに添える。 */
export const BLOCK_LIMIT_NOTE =
  'ブロックはこのOAuth2クライアントだけに効きます。接続のたびに新しい client_id を作るアプリ(Museなど)は、自動信頼ルールのタブでルールを削除するか初期の信頼を未信頼に戻してください。'

/** 信頼の状態の表示名。 */
export function trustLabel(trusted: boolean): '信頼済み' | '未信頼' {
  return trusted ? '信頼済み' : '未信頼'
}

/** ブロックの状態の表示名。 */
export function blockLabel(blocked: boolean): 'ブロック中' | '通常' {
  return blocked ? 'ブロック中' : '通常'
}

/**
 * リフレッシュトークンの更新方式の表示名。機密クライアントは常に固定(設定は変えられない)ので「固定(機密)」。
 * 値が不明なときはそのまま返す(新しい値がAPIに増えても画面が壊れない)。
 */
export function refreshPolicyLabel(policy: OAuthRefreshTokenPolicy, isConfidential: boolean | null = null): string {
  if (isConfidential === true) return '固定(機密)'
  if (policy === 'reuse') return '固定'
  if (policy === 'rotate') return '毎回更新'
  return String(policy)
}

/** リフレッシュトークンの更新方式を注意の色で見せるか(固定)。 */
export function isReusePolicy(policy: OAuthRefreshTokenPolicy, isConfidential: boolean | null = null): boolean {
  return policy === 'reuse' || isConfidential === true
}

const TRUST_BASIS_LABELS: Record<Exclude<OAuthTrustBasis, 'rule' | 'none'>, string> = {
  pre_registered: '事前登録',
  admin_registered: '管理者の登録',
  manual: '手動の操作',
  migrated: '以前の設定からの移行',
}

/**
 * 信頼の根拠の表示名。自動信頼ルールのときは、評価に使ったルールの名前の写し(`rule_snapshots`)を添える
 * (ルールを削除した後でも、根拠を表示できる)。未信頼・根拠なしはnull。
 */
export function trustBasisLabel(state: OAuthClientState): string | null {
  const basis = state.trust_basis
  if (basis === null || basis === 'none') return null
  if (basis === 'rule') {
    const labels = state.rule_snapshots.map((snapshot) => `「${snapshot.label}」`)
    return labels.length > 0 ? `自動信頼ルール${labels.join('')}` : '自動信頼ルール'
  }
  return TRUST_BASIS_LABELS[basis] ?? String(basis)
}

/** 未接続(`recorded=false`)のOAuth2クライアントの、自動信頼ルールとの一致の表示(「未接続」の下に小さく出す)。不明はnull。 */
export function unconnectedRuleMatchLabel(state: OAuthClientState): string | null {
  if (state.rule_match === 'matches') return 'ルールに一致'
  if (state.rule_match === 'no_match') return 'ルールに不一致'
  return null
}

/** `12/27 8:10`の形(年は出さない。一覧の根拠・日時の表示用)。 */
export function formatShortDateTime(value: string): string {
  return new Date(value).toLocaleString('ja-JP', {
    month: 'numeric',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    hour12: false,
  })
}

/** `12/27`の形。 */
export function formatShortDate(value: string): string {
  return new Date(value).toLocaleDateString('ja-JP', { month: 'numeric', day: 'numeric' })
}

/** 信頼の根拠の1行(「自動信頼ルール「Muse」(12/27 8:10)」「手動の操作(山田 太郎・12/27 8:10)」)。根拠が無ければnull。 */
export function trustBasisLine(state: OAuthClientState): string | null {
  const basis = trustBasisLabel(state)
  if (basis === null) return null
  const parts = [state.trusted_changed_by_name, state.trusted_changed_at ? formatShortDateTime(state.trusted_changed_at) : null].filter(
    (part): part is string => part !== null,
  )
  return parts.length > 0 ? `${basis}(${parts.join('・')})` : basis
}
