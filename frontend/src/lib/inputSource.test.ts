import { describe, expect, it } from 'vitest'
import { labelForOperationRoute, labelForPunchSource } from './inputSource'

describe('labelForPunchSource', () => {
  it('maps web to Web', () => {
    expect(labelForPunchSource('web')).toBe('Web')
  })

  it('maps integration sources by client type', () => {
    expect(labelForPunchSource('integration:mcp_client')).toBe('AI連携')
    expect(labelForPunchSource('integration:ai_application')).toBe('AI連携')
    expect(labelForPunchSource('integration:api_client')).toBe('API連携')
    expect(labelForPunchSource('integration:external_application')).toBe('API連携')
  })

  it('maps integration without client type, and unknown client types, to 連携', () => {
    expect(labelForPunchSource('integration')).toBe('連携')
    expect(labelForPunchSource('integration:')).toBe('連携')
    expect(labelForPunchSource('integration:other_kind')).toBe('連携')
  })

  it('maps device sources to the existing device type label', () => {
    expect(labelForPunchSource('device:nfc_reader')).toBe('NFCリーダー')
    expect(labelForPunchSource('device:android')).toBe('Android')
  })

  it('maps device sources with an unknown device type to 端末', () => {
    expect(labelForPunchSource('device:unknown_kind')).toBe('端末')
    expect(labelForPunchSource('device:toString')).toBe('端末')
  })

  it('shows unknown values as-is and an empty value as 不明', () => {
    expect(labelForPunchSource('legacy_source')).toBe('legacy_source')
    expect(labelForPunchSource('')).toBe('不明')
  })
})

describe('labelForOperationRoute', () => {
  it('maps each route', () => {
    expect(labelForOperationRoute('web', null)).toBe('Web')
    expect(labelForOperationRoute('device', null)).toBe('端末')
    expect(labelForOperationRoute('system', null)).toBe('システム')
  })

  it('maps integration by client type', () => {
    expect(labelForOperationRoute('integration', 'mcp_client')).toBe('AI連携')
    expect(labelForOperationRoute('integration', 'ai_application')).toBe('AI連携')
    expect(labelForOperationRoute('integration', 'api_client')).toBe('API連携')
    expect(labelForOperationRoute('integration', 'external_application')).toBe('API連携')
    expect(labelForOperationRoute('integration', null)).toBe('連携')
    expect(labelForOperationRoute('integration', undefined)).toBe('連携')
  })

  it('shows null (past events and events without a route) and unknown routes as 不明', () => {
    expect(labelForOperationRoute(null, null)).toBe('不明')
    expect(labelForOperationRoute(undefined, undefined)).toBe('不明')
    expect(labelForOperationRoute('something_else', null)).toBe('不明')
  })
})
