import { describe, expect, it } from 'vitest'
import {
  CLAUDE_REDIRECT_URI,
  GUIDE_NOTICE,
  MUSE_REDIRECT_URI,
  getAdminGuide,
  getEmployeeGuide,
  type ServiceKey,
} from './aiConnectGuides'

const MCP_URL = 'https://example.com/flow-office/mcp'
const options = { mcpUrl: MCP_URL }

const services: ServiceKey[] = ['claude', 'chatgpt', 'muse']

describe('getEmployeeGuide', () => {
  it.each([
    ['claude', 3],
    ['chatgpt', 3],
    ['muse', 3],
  ] as const)('has %s steps = %i', (service, count) => {
    expect(getEmployeeGuide(service, options)).toHaveLength(count)
  })
})

describe('getAdminGuide', () => {
  it.each([
    ['claude', 4],
    ['chatgpt', 4],
    ['muse', 3],
  ] as const)('has %s steps = %i', (service, count) => {
    expect(getAdminGuide(service, options)).toHaveLength(count)
  })
})

describe('guide content', () => {
  const allGuides = services.flatMap((service) => [
    ...getEmployeeGuide(service, options),
    ...getAdminGuide(service, options),
  ])

  it('gives every step a title and at least one body paragraph', () => {
    for (const step of allGuides) {
      expect(step.title.trim()).not.toBe('')
      expect(step.body.length).toBeGreaterThan(0)
      for (const paragraph of step.body) {
        expect(paragraph.trim()).not.toBe('')
      }
    }
  })

  it('injects the MCP URL into the copyable values', () => {
    const values = allGuides.flatMap((step) => step.copyValues ?? [])
    const urlValues = values.filter((v) => v.value.includes(MCP_URL))
    expect(urlValues.length).toBeGreaterThan(0)
    expect(getEmployeeGuide('muse', options)[1].copyValues?.[0].value).toContain(`Remote MCP endpoint: ${MCP_URL}`)
  })

  it('includes the Claude redirect URI in the admin guide', () => {
    const values = getAdminGuide('claude', options).flatMap((step) => step.copyValues ?? [])
    expect(values.map((v) => v.value)).toContain('https://claude.ai/api/mcp/auth_callback')
    expect(CLAUDE_REDIRECT_URI).toBe('https://claude.ai/api/mcp/auth_callback')
  })

  it('includes the Muse redirect URI in the admin guide for the fallback client ID', () => {
    expect(MUSE_REDIRECT_URI).toBe('https://agent.meta.ai/api/hatch/oauth/callback')
    const fallback = getAdminGuide('muse', options)[2]
    expect(fallback.copyValues?.map((v) => v.value)).toEqual([MUSE_REDIRECT_URI])
    expect(fallback.body.join('\n')).toContain(`php artisan mcp:register-client "Muse" "<下のredirect URI>"`)
  })

  it('states that no organization registration or client ID is needed for Muse', () => {
    const adminText = getAdminGuide('muse', options).flatMap((step) => step.body).join('\n')
    expect(adminText).toContain('組織に登録する必要はありません')
    expect(adminText).toContain('クライアントIDも不要')
    const employeeText = getEmployeeGuide('muse', options).flatMap((step) => step.body).join('\n')
    expect(employeeText).toContain('クライアントIDは通常不要')
  })

  it('defines the guide notice', () => {
    expect(GUIDE_NOTICE).toBe('画面名・ボタン名は各社の更新で異なる場合があります(実機未確認)')
  })
})
