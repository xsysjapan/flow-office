import { describe, expect, it } from 'vitest'
import {
  GUIDE_NOTICE,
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

describe('connection URL placement', () => {
  it('has no URL-only first step in any wizard', () => {
    const guides = [
      getEmployeeGuide('claude', options),
      getEmployeeGuide('chatgpt', options),
      getEmployeeGuide('muse', options),
    ]
    for (const guide of guides) {
      expect(guide[0].title).not.toBe('接続用URLをコピー')
      expect(guide.some((step) => step.title === '接続用URLをコピー')).toBe(false)
    }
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

describe('admin connection URL', () => {
  it.each(['claude', 'chatgpt'] as const)('shows the copyable MCP URL in step 1 for %s', (service) => {
    const first = getEmployeeGuide(service, options)[0]
    expect(first.copyValues).toEqual([
      { label: '接続用URL(管理者がコネクターを登録するときに入力します)', value: MCP_URL },
    ])
  })
})

describe('guide content', () => {
  const allGuides = services.flatMap((service) => [
    ...getEmployeeGuide(service, options),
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
    expect(getEmployeeGuide('muse', options)[0].copyValues?.[0].value).toContain(`Remote MCP endpoint: ${MCP_URL}`)
  })

  it('states that the client ID is not needed for Muse', () => {
    const employeeText = getEmployeeGuide('muse', options).flatMap((step) => step.body).join('\n')
    expect(employeeText).toContain('クライアントIDの入力は不要')
  })

  it('defines the guide notice', () => {
    expect(GUIDE_NOTICE).toBe('画面名・ボタン名は各社の更新で異なる場合があります(実機未確認)')
  })
})
