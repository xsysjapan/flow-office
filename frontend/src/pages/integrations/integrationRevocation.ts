/**
 * 失効した連携の理由(backend `IntegrationRevocationReason`)から、利用者に出す案内文を返す
 * (docs/changesets/20261223-integration-revocation-sync §2.1 7'')。
 *
 * 許可していない値(null・旧イベント由来・未知の値)は案内を出さないためnullを返す。
 * 対応表はMapで持ち、`constructor`などのプロトタイプ上の名前を誤って引かないようにする。
 */
const REVOKED_REASON_MESSAGES: ReadonlyMap<string, string> = new Map([
  ['mcp_token_revoked', '接続が無効になりました。AIアプリから接続し直すと再び使えます。'],
  ['account_inactive', 'アカウントが無効になったため停止しました。'],
  ['replaced', '新しい接続に置き換えられました。'],
  ['user', '停止しました。'],
  ['admin', '管理者が停止しました。'],
  ['unlinked', '接続が完了しなかったため停止しました。'],
  ['revoke_all', '一括停止されました。'],
])

/** 失効理由に応じた案内文。案内を出さないときはnull。 */
export function revokedReasonMessage(reason: string | null): string | null {
  if (reason === null) return null
  return REVOKED_REASON_MESSAGES.get(reason) ?? null
}
