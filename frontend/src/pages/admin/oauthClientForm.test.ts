import { describe, expect, it } from 'vitest'
import { clientTypeLabel } from './oauthClientForm'

describe('clientTypeLabel', () => {
  it('shows the public client without authentication as 公開(認証なし)', () => {
    expect(clientTypeLabel('none')).toBe('公開(認証なし)')
  })

  it('shows confidential clients with the method they authenticate with', () => {
    expect(clientTypeLabel('client_secret_basic')).toBe('機密(Basic)')
    expect(clientTypeLabel('client_secret_post')).toBe('機密(Post)')
  })

  it('shows 不明 for an orphan whose authentication method is unknown', () => {
    expect(clientTypeLabel(null)).toBe('不明')
  })
})
