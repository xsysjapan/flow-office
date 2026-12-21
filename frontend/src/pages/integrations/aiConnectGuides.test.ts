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
    ['muse', 2],
  ] as const)('has %s steps = %i', (service, count) => {
    expect(getEmployeeGuide(service, options)).toHaveLength(count)
  })
})

describe('getAdminGuide', () => {
  it.each([
    ['claude', 3],
    ['chatgpt', 3],
    ['muse', 3],
  ] as const)('has %s steps = %i', (service, count) => {
    expect(getAdminGuide(service, options)).toHaveLength(count)
  })
})

describe('connection URL placement', () => {
  it('has no URL-only first step in any wizard', () => {
    const guides = [
      getAdminGuide('claude', options),
      getAdminGuide('chatgpt', options),
      getEmployeeGuide('muse', options),
    ]
    for (const guide of guides) {
      expect(guide[0].title).not.toBe('接続用URLをコピー')
      expect(guide.some((step) => step.title === '接続用URLをコピー')).toBe(false)
    }
  })

  it('puts the connection URL copy value on the Claude connector-adding step', () => {
    const step = getAdminGuide('claude', options)[0]
    expect(step.title).toBe('Claudeにコネクターを追加する')
    expect(step.copyValues).toEqual([{ label: '接続用URL', value: MCP_URL }])
  })

  it('puts the connection URL copy value on the ChatGPT MCP server step', () => {
    const step = getAdminGuide('chatgpt', options)[0]
    expect(step.title).toBe('ChatGPTにMCPサーバーを追加する')
    expect(step.copyValues).toEqual([{ label: '接続用URL', value: MCP_URL }])
  })

  it('starts the Muse employee guide with the request text that contains the URL', () => {
    const steps = getEmployeeGuide('muse', options)
    expect(steps).toHaveLength(2)
    expect(steps[0].title).toBe('Museに依頼する')
    expect(steps[0].copyValues).toHaveLength(1)
    expect(steps[0].copyValues?.[0].value).toContain(`Remote MCP endpoint: ${MCP_URL}`)
    expect(steps.flatMap((step) => step.copyValues ?? []).some((v) => v.value === MCP_URL)).toBe(false)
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
    expect(getEmployeeGuide('muse', options)[0].copyValues?.[0].value).toContain(`Remote MCP endpoint: ${MCP_URL}`)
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
