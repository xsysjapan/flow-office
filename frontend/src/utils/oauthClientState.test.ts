import { describe, expect, it } from 'vitest'
import type { OAuthClientState } from '../api/types'
import {
  blockLabel,
  isReusePolicy,
  refreshPolicyLabel,
  trustBasisLabel,
  trustBasisLine,
  trustLabel,
  unconnectedTrustLabel,
} from './oauthClientState'

function state(overrides: Partial<OAuthClientState> = {}): OAuthClientState {
  return {
    client_id: 'c1',
    client_name: 'Muse',
    redirect_uris: ['https://agent.meta.ai/cb'],
    recorded: true,
    trusted: true,
    trust_basis: 'rule',
    rule_snapshots: [{ redirect_url: 'https://agent.meta.ai/cb', label: 'Muse' }],
    blocked: false,
    refresh_token_policy: 'rotate',
    is_confidential: false,
    trusted_changed_by_name: null,
    trusted_changed_at: null,
    blocked_changed_by_name: null,
    blocked_changed_at: null,
    rule_match: null,
    ...overrides,
  }
}

describe('oauthClientState', () => {
  it('labels trust and block states', () => {
    expect(trustLabel(true)).toBe('信頼済み')
    expect(trustLabel(false)).toBe('未信頼')
    expect(blockLabel(true)).toBe('ブロック中')
    expect(blockLabel(false)).toBe('通常')
  })

  it('labels the refresh policy and marks confidential clients', () => {
    expect(refreshPolicyLabel('rotate')).toBe('入れ替える')
    expect(refreshPolicyLabel('reuse')).toBe('入れ替えない')
    expect(refreshPolicyLabel('rotate', true)).toBe('入れ替えない(機密)')
    expect(isReusePolicy('reuse')).toBe(true)
    expect(isReusePolicy('rotate', true)).toBe(true)
    expect(isReusePolicy('rotate', false)).toBe(false)
  })

  it('shows the rule snapshot label as the trust basis for rule-based trust', () => {
    expect(trustBasisLabel(state())).toBe('自動信頼ルール「Muse」')
    expect(trustBasisLabel(state({ rule_snapshots: [] }))).toBe('自動信頼ルール')
  })

  it('labels the other bases and returns null without a basis', () => {
    expect(trustBasisLabel(state({ trust_basis: 'pre_registered' }))).toBe('事前登録')
    expect(trustBasisLabel(state({ trust_basis: 'admin_registered' }))).toBe('管理者の登録')
    expect(trustBasisLabel(state({ trust_basis: 'manual' }))).toBe('手動の操作')
    expect(trustBasisLabel(state({ trust_basis: 'migrated' }))).toBe('以前の設定からの移行')
    expect(trustBasisLabel(state({ trust_basis: 'none', trusted: false }))).toBeNull()
    expect(trustBasisLabel(state({ trust_basis: null }))).toBeNull()
  })

  it('adds who and when to the basis line', () => {
    expect(trustBasisLine(state({ trust_basis: 'manual', trusted_changed_by_name: '山田 太郎', trusted_changed_at: '2026-12-27T08:10:00+09:00' }))).toMatch(
      /^手動の操作\(山田 太郎・\d+\/\d+ \d+:\d{2}\)$/,
    )
    expect(trustBasisLine(state({ trust_basis: 'none' }))).toBeNull()
  })

  it('tells whether an unconnected client matches an auto-trust rule', () => {
    expect(unconnectedTrustLabel(state({ recorded: false, rule_match: 'matches' }))).toBe('未接続(自動信頼ルールに一致します)')
    expect(unconnectedTrustLabel(state({ recorded: false, rule_match: 'no_match' }))).toBe('未接続(自動信頼ルールに一致しません)')
    expect(unconnectedTrustLabel(state({ recorded: false, rule_match: null }))).toBe('未接続')
  })
})
