import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as calendarBulkOperationsApi from '../../api/calendarBulkOperations'
import * as usersApi from '../../api/users'
import * as workStylesApi from '../../api/workStyles'
import { notify } from '../../lib/notify'
import { pickDate } from '../../test-support/pickerInteractions'
import type { CalendarBulkOperation, CalendarBulkOperationPreview, Paginated, User, WorkStyle } from '../../api/types'
import { CalendarBulkOperationsPage } from './CalendarBulkOperationsPage'

const user: User = {
  id: 'user-1',
  name: '対象社員一郎',
  email: 'ichiro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const paginatedUsers: Paginated<User> = {
  data: [user],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

const workStyle: WorkStyle = {
  id: 'work-style-1',
  code: 'standard',
  name: '標準勤務',
  work_time_system: 'fixed',
  prescribed_daily_minutes: 480,
  prescribed_weekly_minutes: 2400,
  deemed_daily_minutes: null,
  default_start_time: '09:00',
  default_end_time: '18:00',
  default_break_minutes: 60,
  rounding_unit_minutes: null,
  rounding_mode: 'nearest',
  default_break_start_time: null,
  default_break_end_time: null,
  auto_break_enabled: false,
  company_calendar_id: 'calendar-1',
  is_shift_based: false,
  legal_holiday_rule: 'weekly',
  four_week_period_start_date: null,
  max_consecutive_work_days: null,
  settlement_start_day: null,
  core_time_enabled: false,
  core_time_start: null,
  core_time_end: null,
  flexible_time_start: null,
  flexible_time_end: null,
  is_default: false,
  is_system_generated: false,
  applied_employee_count: 3,
  active_shift_pattern_count: null,
  configuration_warnings: [],
  updated_at: '2026-07-01T09:00:00+09:00',
}

const previewResult: CalendarBulkOperationPreview = {
  targets: [
    {
      user_id: 'user-1',
      work_date: '2026-09-01',
      conflict: false,
      guard_blocked: false,
      attributes: {},
      result: 'applied',
    },
  ],
  conflict_count: 0,
  executable: true,
}

const appliedOperation: CalendarBulkOperation = {
  id: 'bulk-op-1',
  operation_type: 'calendar_apply',
  target_scope: {},
  conflict_policy: 'skip_existing',
  status: 'applied',
  requested_by_user_id: 'admin-1',
  applied_at: '2026-08-11T00:00:00+09:00',
  reverted_at: null,
  reason: '9月分の勤務予定を一括生成',
}

function renderPage(history: CalendarBulkOperation[] = []) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
  vi.spyOn(workStylesApi, 'fetchWorkStyles').mockResolvedValue([workStyle])
  vi.spyOn(calendarBulkOperationsApi, 'fetchCalendarBulkOperations').mockResolvedValue(history)

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/admin/calendar-bulk-operations']}>
        <CalendarBulkOperationsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

/** calendar_apply の入力を埋めてプレビューを押す(既存の「プレビューと適用」テストと同じ入力)。 */
async function previewCalendarApply() {
  await userEvent.type(screen.getByLabelText('理由'), '9月分の勤務予定を一括生成')
  await pickDate(userEvent.setup(), '対象期間(開始)', '2026-09-01')
  await pickDate(userEvent.setup(), '対象期間(終了)', '2026-09-30')
  await userEvent.selectOptions(screen.getByLabelText('勤務形態'), 'work-style-1')
  const comboboxes = screen.getAllByRole('combobox')
  await userEvent.click(comboboxes[comboboxes.length - 1])
  await userEvent.click(await screen.findByRole('option', { name: '対象社員一郎(ichiro@example.com)' }))
  await userEvent.click(screen.getByRole('button', { name: 'プレビューする' }))
}

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

describe('CalendarBulkOperationsPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  it('shows an empty history state', async () => {
    renderPage()

    expect(await screen.findByText('一括操作の履歴はまだありません。')).toBeInTheDocument()
  })

  it('previews and then applies a calendar_apply operation', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'previewCalendarBulkOperation').mockResolvedValue(previewResult)
    vi.spyOn(calendarBulkOperationsApi, 'createCalendarBulkOperation').mockResolvedValue(appliedOperation)

    renderPage()

    await userEvent.type(screen.getByLabelText('理由'), '9月分の勤務予定を一括生成')
    await pickDate(userEvent.setup(), '対象期間(開始)', '2026-09-01')
    await pickDate(userEvent.setup(), '対象期間(終了)', '2026-09-30')
    await userEvent.selectOptions(screen.getByLabelText('勤務形態'), 'work-style-1')

    const comboboxes = screen.getAllByRole('combobox')
    await userEvent.click(comboboxes[comboboxes.length - 1])
    await userEvent.click(await screen.findByRole('option', { name: '対象社員一郎(ichiro@example.com)' }))

    await userEvent.click(screen.getByRole('button', { name: 'プレビューする' }))

    await waitFor(() =>
      expect(calendarBulkOperationsApi.previewCalendarBulkOperation).toHaveBeenCalledWith({
        operation_type: 'calendar_apply',
        target_scope: { user_ids: ['user-1'], from: '2026-09-01', to: '2026-09-30', work_style_id: 'work-style-1' },
        conflict_policy: 'skip_existing',
        reason: '9月分の勤務予定を一括生成',
      }),
    )

    expect(await screen.findByText('実行可能')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'この内容で確定適用する' }))
    // 確認ダイアログを経由するまでは適用しない。
    const dialog = await screen.findByRole('dialog', { name: 'この内容で確定適用しますか?' })
    expect(calendarBulkOperationsApi.createCalendarBulkOperation).not.toHaveBeenCalled()
    await userEvent.click(within(dialog).getByRole('button', { name: '確定適用する' }))

    await waitFor(() => expect(calendarBulkOperationsApi.createCalendarBulkOperation).toHaveBeenCalled())
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('一括操作を適用しました'))
  })

  it('shows each 422 message once under its field and the heading above the button', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'previewCalendarBulkOperation').mockRejectedValue(
      new ApiError(422, '最初のエラーの文です。', {
        operation_type: ['操作種別のエラー'],
        conflict_policy: ['競合方針のエラー'],
        reason: ['理由のエラー'],
        'target_scope.from': ['開始のエラー'],
        'target_scope.to': ['終了のエラー'],
        'target_scope.work_style_id': ['勤務形態のエラー'],
        'target_scope.user_ids': ['対象社員のエラー'],
        'target_scope.user_ids.0': ['対象社員0のエラー'],
        unknown_key: ['その他のエラー'],
      }),
    )
    renderPage()

    await userEvent.type(screen.getByLabelText('理由'), '理由')
    await pickDate(userEvent.setup(), '対象期間(開始)', '2026-09-01')
    await pickDate(userEvent.setup(), '対象期間(終了)', '2026-09-30')
    await userEvent.selectOptions(screen.getByLabelText('勤務形態'), 'work-style-1')
    const comboboxes = screen.getAllByRole('combobox')
    await userEvent.click(comboboxes[comboboxes.length - 1])
    await userEvent.click(await screen.findByRole('option', { name: '対象社員一郎(ichiro@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: 'プレビューする' }))

    for (const message of [
      '操作種別のエラー',
      '競合方針のエラー',
      '理由のエラー',
      '開始のエラー',
      '終了のエラー',
      '勤務形態のエラー',
      '対象社員のエラー',
      '対象社員0のエラー',
      'その他のエラー',
    ]) {
      expect(await screen.findAllByText(message)).toHaveLength(1)
    }
    expect(screen.getByText('入力内容を確認してください。')).toBeInTheDocument()
    expect(screen.queryByText('最初のエラーの文です。')).not.toBeInTheDocument()
  })

  it('shows the work day kind of bulk edit rows as Japanese labels while keeping the values', async () => {
    renderPage()

    await userEvent.selectOptions(screen.getByLabelText('操作種別'), 'bulk_edit')

    const select = screen.getByLabelText('勤務区分')
    expect(within(select).getByRole('option', { name: '勤務日' })).toHaveValue('WORK')
    expect(within(select).getByRole('option', { name: '休日' })).toHaveValue('OFF')
    expect(within(select).getByRole('option', { name: '休暇日' })).toHaveValue('LEAVE')
    expect(within(select).queryByRole('option', { name: 'WORK' })).not.toBeInTheDocument()
    expect(within(select).queryByRole('option', { name: 'OFF' })).not.toBeInTheDocument()
    expect(within(select).queryByRole('option', { name: 'LEAVE' })).not.toBeInTheDocument()
  })

  it('shows the resolved user name instead of the user id in the preview table', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'previewCalendarBulkOperation').mockResolvedValue(previewResult)

    renderPage()
    await previewCalendarApply()

    expect(await screen.findByRole('columnheader', { name: '社員' })).toBeInTheDocument()
    expect(screen.queryByRole('columnheader', { name: '社員ID' })).not.toBeInTheDocument()
    // プレビュー前は表が無いので、プレビュー表はこの1つだけ。
    const previewTable = screen.getByRole('table')
    expect(await within(previewTable).findByRole('cell', { name: '対象社員一郎' })).toBeInTheDocument()
    expect(within(previewTable).queryByRole('cell', { name: 'user-1' })).not.toBeInTheDocument()
  })

  it('shows the unknown-user label instead of the user id when the name cannot be resolved', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'previewCalendarBulkOperation').mockResolvedValue(previewResult)

    renderPage()
    // IDでの社員名の解決だけ空にする(社員の検索は通常どおり返す)。
    vi.mocked(usersApi.searchUsers).mockImplementation(async (_query, _perPage, _permission, ids) =>
      ids
        ? { data: [], meta: { current_page: 1, last_page: 1, total: 0 }, links: { next: null, prev: null } }
        : paginatedUsers,
    )
    await previewCalendarApply()

    expect(await screen.findByRole('cell', { name: '社員(名前不明)' })).toBeInTheDocument()
    expect(screen.queryByRole('cell', { name: 'user-1' })).not.toBeInTheDocument()
  })

  it('shows the loading label instead of the user id while the user name is being fetched', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'previewCalendarBulkOperation').mockResolvedValue(previewResult)

    renderPage()
    // IDでの社員名の解決を未解決のままにして、取得中の表示を確かめる。
    vi.mocked(usersApi.searchUsers).mockImplementation(async (_query, _perPage, _permission, ids) =>
      ids ? new Promise(() => {}) : paginatedUsers,
    )
    await previewCalendarApply()

    const previewTable = await screen.findByRole('table')
    expect(await within(previewTable).findByRole('cell', { name: '読み込み中…' })).toBeInTheDocument()
    expect(within(previewTable).queryByRole('cell', { name: 'user-1' })).not.toBeInTheDocument()
    expect(within(previewTable).queryByRole('cell', { name: '社員(名前不明)' })).not.toBeInTheDocument()
  })

  it('reverts an applied operation from the history list', async () => {
    vi.spyOn(calendarBulkOperationsApi, 'revertCalendarBulkOperation').mockResolvedValue({
      ...appliedOperation,
      status: 'reverted',
    })

    renderPage([appliedOperation])

    await userEvent.click(await screen.findByRole('button', { name: '取消す' }))
    await userEvent.click(await screen.findByRole('button', { name: '取り消す' }))

    await waitFor(() => expect(calendarBulkOperationsApi.revertCalendarBulkOperation).toHaveBeenCalledWith('bulk-op-1'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('一括操作を取り消しました'))
  })
})
