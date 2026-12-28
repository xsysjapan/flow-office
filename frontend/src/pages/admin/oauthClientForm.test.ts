import { describe, expect, it } from 'vitest'
import { clientTypeLabel, registrationTypeLabel } from './oauthClientForm'

describe('clientTypeLabel', () => {
  it('shows the public client as 公開', () => {
    expect(clientTypeLabel('none')).toBe('公開')
  })

  it('shows confidential clients with the method they authenticate with', () => {
    expect(clientTypeLabel('client_secret_basic')).toBe('機密(Basic)')
    expect(clientTypeLabel('client_secret_post')).toBe('機密(Post)')
  })

  it('shows 不明 for an orphan whose authentication method is unknown', () => {
    expect(clientTypeLabel(null)).toBe('不明')
  })
})

describe('registrationTypeLabel', () => {
  it('shows 自動(DCR) for dynamic registration and 事前登録 for pre-registered clients', () => {
    expect(registrationTypeLabel('dynamic')).toBe('自動(DCR)')
    expect(registrationTypeLabel('pre_registered')).toBe('事前登録')
    expect(registrationTypeLabel('unknown')).toBe('不明')
  })
})
