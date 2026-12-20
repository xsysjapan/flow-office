import { describe, expect, it } from 'vitest'

/**
 * 置換漏れの検出。承認者を選ぶ入力は`ApproverPicker`を使い、承認者の`id`を持つ`UserPicker`を画面に残さない。
 * 承認者以外の用途(対象社員・担当者・貸出先など)の`UserPicker`は`id`が承認者を含まないので対象外。
 */
const sources = import.meta.glob<string>('../../**/*.tsx', { query: '?raw', import: 'default', eager: true })

const isProductionSource = (path: string) =>
  !/\.(test|stories)\.tsx$/.test(path) && !path.includes('/components/UserPicker/') && !path.includes('/components/ApproverPicker/')

/** 承認者を選ぶ画面(`ApproverPicker`を使うこと)。 */
const APPROVER_SCREENS = [
  'pages/workflow/WorkflowRequestNewPage.tsx',
  'pages/paidLeave/MyPaidLeavePage.tsx',
  'pages/specialLeave/MySpecialLeavePage.tsx',
  'pages/compensatoryLeave/MyCompensatoryLeavePage.tsx',
  'pages/attendance/AttendanceDayPage.tsx',
  'pages/attendance/AttendanceMonthDetailPage.tsx',
  'pages/expense/ExpenseClaimNewPage.tsx',
  'pages/expense/ExpenseClaimDetailPage.tsx',
  'components/LeaveCancelDialog/LeaveCancelDialog.tsx',
  'pages/asset/AssetDetailPage.tsx',
  'pages/integrations/McpLinkPage.tsx',
]

describe('approver selection uses ApproverPicker', () => {
  it('leaves no UserPicker with an approver id in any screen', () => {
    const offenders: string[] = []
    for (const [path, source] of Object.entries(sources)) {
      if (!isProductionSource(path)) continue
      for (const match of source.matchAll(/<UserPicker\b[\s\S]*?\/>/g)) {
        if (/\bid=\{?["'`][^"'`]*approver/i.test(match[0])) offenders.push(path)
      }
    }
    expect(offenders).toEqual([])
  })

  it('narrows the MCP link approver candidates to mcp_client.trust holders', () => {
    const entry = Object.entries(sources).find(([path]) => path.endsWith('/pages/integrations/McpLinkPage.tsx'))
    expect(entry).toBeDefined()
    expect(entry![1]).toMatch(/<ApproverPicker[^>]*?permission="mcp_client\.trust"/)
  })

  it('renders ApproverPicker in each of the approver screens', () => {
    for (const screen of APPROVER_SCREENS) {
      const entry = Object.entries(sources).find(([path]) => path.endsWith(`/${screen.split('/').slice(-2).join('/')}`))
      expect(entry, screen).toBeDefined()
      expect(entry![1], screen).toContain('<ApproverPicker')
    }
  })
})
