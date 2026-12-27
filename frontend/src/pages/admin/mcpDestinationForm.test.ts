import { describe, expect, it } from 'vitest'
import {
  DESTINATION_URL_MAX_LENGTH,
  refreshTokenPolicyLabel,
  validateDestinationLabel,
  validateDestinationUrl,
} from './mcpDestinationForm'

describe('validateDestinationUrl', () => {
  it('accepts an https URL with a path, including the full callback path', () => {
    expect(validateDestinationUrl('https://agent.meta.ai/api/hatch/oauth/callback')).toBeNull()
  })

  it('accepts http only for localhost and 127.0.0.1', () => {
    expect(validateDestinationUrl('http://localhost:3000/callback')).toBeNull()
    expect(validateDestinationUrl('http://127.0.0.1/callback')).toBeNull()
    expect(validateDestinationUrl('http://example.com/callback')).not.toBeNull()
  })

  it('trims surrounding spaces before checking', () => {
    expect(validateDestinationUrl('  https://example.com/cb  ')).toBeNull()
  })

  it('requires a value', () => {
    expect(validateDestinationUrl('   ')).toBe('接続先のURLを入力してください。')
  })

  it('rejects a query, a fragment and a wildcard', () => {
    expect(validateDestinationUrl('https://example.com/cb?x=1')).toContain('クエリ')
    expect(validateDestinationUrl('https://example.com/cb#top')).toContain('フラグメント')
    expect(validateDestinationUrl('https://example.com/*')).toContain('ワイルドカード')
  })

  it('rejects a non-URL and a non-https scheme', () => {
    expect(validateDestinationUrl('example.com/callback')).toContain('https://')
    expect(validateDestinationUrl('ftp://example.com/cb')).toContain('https://')
  })

  it('rejects a URL longer than the limit', () => {
    const long = `https://example.com/${'a'.repeat(DESTINATION_URL_MAX_LENGTH)}`
    expect(validateDestinationUrl(long)).toBe(`接続先のURLは${DESTINATION_URL_MAX_LENGTH}文字以内で入力してください。`)
  })
})

describe('validateDestinationLabel', () => {
  it('requires a non-blank name', () => {
    expect(validateDestinationLabel('  ')).toBe('名前を入力してください。')
    expect(validateDestinationLabel('Muse')).toBeNull()
  })
})

describe('refreshTokenPolicyLabel', () => {
  it('maps rotate and reuse to the display names', () => {
    expect(refreshTokenPolicyLabel('rotate')).toBe('入れ替える')
    expect(refreshTokenPolicyLabel('reuse')).toBe('入れ替えなし')
  })
})
