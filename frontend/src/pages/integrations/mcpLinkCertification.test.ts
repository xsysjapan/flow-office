import { describe, expect, it } from 'vitest'
import { canRequestCertification } from './mcpLinkCertification'

const unverifiedUser = {
  verified: false,
  can_certify: false,
  certified_by_org: false,
  pending_trust_request: null,
}

describe('canRequestCertification', () => {
  it('allows a request for an unverified client with no pending request and no certify permission', () => {
    expect(canRequestCertification(unverifiedUser)).toBe(true)
  })

  it('does not allow a request when the user can certify (the certify action is used instead)', () => {
    expect(canRequestCertification({ ...unverifiedUser, can_certify: true })).toBe(false)
  })

  it('does not allow a request when the organization has already certified the client', () => {
    expect(canRequestCertification({ ...unverifiedUser, verified: true, certified_by_org: true })).toBe(false)
  })

  it('does not allow a request when a request is already pending', () => {
    expect(canRequestCertification({ ...unverifiedUser, pending_trust_request: { workflow_request_id: 'wr-1' } })).toBe(false)
  })

  it('does not allow a request for a client verified by mcp itself', () => {
    expect(canRequestCertification({ ...unverifiedUser, verified: true })).toBe(false)
  })
})
