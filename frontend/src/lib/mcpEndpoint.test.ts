import { describe, expect, it } from 'vitest'
import { getMcpEndpointUrl } from './mcpEndpoint'

describe('getMcpEndpointUrl', () => {
  it('joins origin, a sub-path base URL and mcp', () => {
    expect(getMcpEndpointUrl('https://example.com', '/flow-office/')).toBe('https://example.com/flow-office/mcp')
  })

  it('uses /mcp directly under the origin when the base URL is /', () => {
    expect(getMcpEndpointUrl('https://example.com', '/')).toBe('https://example.com/mcp')
  })

  it('accepts a base URL without leading or trailing slashes and an origin with a trailing slash', () => {
    expect(getMcpEndpointUrl('https://example.com', 'flow-office')).toBe('https://example.com/flow-office/mcp')
    expect(getMcpEndpointUrl('https://example.com/', '/flow-office/')).toBe('https://example.com/flow-office/mcp')
  })
})
