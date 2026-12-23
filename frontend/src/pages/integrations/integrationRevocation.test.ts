import { describe, expect, it } from 'vitest'
import { revokedReasonMessage } from './integrationRevocation'

/** docs/changesets/20261223-integration-revocation-sync §2.1 7''の表示文言(backendの理由の値と対応)。 */
const EXPECTED: Record<string, string> = {
  mcp_token_revoked: '接続が無効になりました。AIアプリから接続し直すと再び使えます。',
  account_inactive: 'アカウントが無効になったため停止しました。',
  replaced: '新しい接続に置き換えられました。',
  user: '停止しました。',
  admin: '管理者が停止しました。',
  unlinked: '接続が完了しなかったため停止しました。',
  revoke_all: '一括停止されました。',
}

describe('revokedReasonMessage', () => {
  it.each(Object.entries(EXPECTED))('returns the message for reason %s', (reason, message) => {
    expect(revokedReasonMessage(reason)).toBe(message)
  })

  it('returns null for null (legacy events and active integrations)', () => {
    expect(revokedReasonMessage(null)).toBeNull()
  })

  it.each(['', 'unknown_reason', 'MCP_TOKEN_REVOKED', 'constructor', 'toString', '__proto__'])(
    'returns null for the unknown value %j',
    (reason) => {
      expect(revokedReasonMessage(reason)).toBeNull()
    },
  )
})
