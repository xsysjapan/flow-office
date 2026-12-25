import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as compensatoryLeaveApi from '../../api/compensatoryLeave'
import * as shiftApi from '../../api/employeeShiftAssignments'
import * as usersApi from '../../api/users'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type {
  CompensatoryLeaveBalance,
  CompensatoryLeaveGrant,
  CompensatoryLeaveRequest,
  CompensatoryLeaveRequestResponse,
  Paginated,
  User,
  EmployeeShiftAssignment,
  WorkflowRequest,
} from '../../api/types'
import { AppSettingsContext } from '../../contexts/AppSettingsContext'
import { pickDate } from '../../test-support/pickerInteractions'
import { MyCompensatoryLeavePage } from './MyCompensatoryLeavePage'
import { notify } from '../../lib/notify'

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const approverSearchResult: Paginated<User> = {
  data: [approver],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

const submittedRequest: CompensatoryLeaveRequest = {
  id: 'request-1',
  user_id: 'user-1',
  status: 'submitted',
  leave_type: 'full',
  target_date: '2026-08-10',
  dates: ['2026-08-10'],
  hours: null,
  requested_days: 1,
  requested_minutes: null,
  reason: null,
  submitted_at: '2026-08-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  workflow_request_id: null,
}

const submittedResponse: CompensatoryLeaveRequestResponse = { ...submittedRequest, warnings: [] }

const PARTIAL_WARNING = '使える確定済みの付与が足りないため、未充当として申請されます。休日出勤した月の月次勤怠を提出すると充当されます。'

/** 残数APIの応答(compensatory)。指定しない項目は0・空。 */
function balanceOf(overrides: Partial<CompensatoryLeaveBalance> = {}): CompensatoryLeaveBalance {
  return {
    total_remaining_days: 0,
    total_remaining_minutes: 0,
    provisional_remaining_days: 0,
    provisional_remaining_minutes: 0,
    unallocated_days: 0,
    unallocated_minutes: 0,
    grants: [],
    ...overrides,
  }
}

/** 付与の1件(既定は確定済み・1日)。 */
function grantOf(overrides: Partial<CompensatoryLeaveGrant> = {}): CompensatoryLeaveGrant {
  return {
    id: 'grant-1',
    user_id: 'user-1',
    source: 'attendance',
    attendance_day_id: 'day-1',
    work_date: '2026-07-05',
    status: 'confirmed',
    granted_days: 1,
    granted_minutes: null,
    used_days: 0,
    used_minutes: null,
    remaining_days: 1,
    remaining_minutes: null,
    confirmed_at: '2026-07-06T00:00:00+09:00',
    expires_on: '2026-12-31',
    grant_reason: null,
    is_provisional: false,
    ...overrides,
  }
}

/** 「申請し直す」の元の申請(却下)。再申請の画面に前回の却下理由を出す。 */
const rejectedOriginWorkflowRequest: WorkflowRequest = {
  id: 'wf-1',
  title: '代休申請',
  status: 'rejected',
  form_data: {},
  approver,
  submitted_at: null,
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  rejected_at: '2026-08-02T00:00:00+09:00',
  rejection_reason: '金額が規程を超えています',
  created_at: null,
}

function LocationProbe() {
  const location = useLocation()
  return <div data-testid="location-search">{location.search}</div>
}

function renderPage(
  requests: CompensatoryLeaveRequest[] = [],
  compensatoryLeaveRequiresApproval = true,
  initialPath = '/compensatory-leave',
  requestsPaging = { last_page: 1, total: requests.length },
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(shiftApi, 'fetchShiftAssignments').mockImplementation(async () => scheduleDays)
  vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approverSearchResult)
  vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveBalance').mockImplementation(async () => balance)
  vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveRequests').mockImplementation(async (params) => ({
    data: requests,
    meta: { current_page: params?.page ?? 1, ...requestsPaging },
  }))

  return render(
    <QueryClientProvider client={queryClient}>
      <AppSettingsContext.Provider
        value={{
          systemSettings: {
            paid_leave_requires_approval: true,
            special_leave_requires_approval: true,
            shift_swap_requires_approval: true,
            attendance_requires_approval: true,
            expense_claim_requires_approval: true,
            compensatory_leave_requires_approval: compensatoryLeaveRequiresApproval,
            default_timezone: 'Asia/Tokyo',
            default_work_style_id: null,
            default_work_style: null,
            attendance_submission_deadline_day: 5,
            attendance_month_close_deadline_day: 10,
          },
          isLoading: false,
        }}
      >
        <MemoryRouter initialEntries={[initialPath]}>
          <MyCompensatoryLeavePage />
          <LocationProbe />
        </MemoryRouter>
      </AppSettingsContext.Provider>
    </QueryClientProvider>,
  )
}

/** 日本語ロケールのreact-day-pickerの日付ボタンのaria-labelを組み立てる(pickerInteractions.tsのdayButtonLabelと同様)。 */
function dayButtonLabel(date: Date): string {
  return `${date.getFullYear()}年${date.getMonth() + 1}月${date.getDate()}日${date.toLocaleDateString('ja-JP', {
    weekday: 'long',
  })}`
}

async function navigateToMonth(user: ReturnType<typeof userEvent.setup>, targetYear: number, targetMonthIndex: number): Promise<void> {
  const grid = screen.getByRole('grid')
  const label = grid.getAttribute('aria-label')
  if (!label) throw new Error('カレンダーのaria-labelから年月を読み取れませんでした。')

  const match = label.match(/(\d{4})年(\d{1,2})月/)
  if (!match) throw new Error(`カレンダーの年月を読み取れませんでした: ${label}`)
  const currentYear = Number(match[1])
  const currentMonthIndex = Number(match[2]) - 1
  const diff = (targetYear - currentYear) * 12 + (targetMonthIndex - currentMonthIndex)
  if (diff === 0) return

  const button = screen.getByRole('button', { name: diff < 0 ? '前の月へ' : '次の月へ' })
  for (let i = 0; i < Math.abs(diff); i++) {
    // eslint-disable-next-line no-await-in-loop
    await user.click(button)
  }
}

/** `DateRangePicker`のトリガーボタンをクリックし、指定した"YYYY-MM-DD"〜"YYYY-MM-DD"の範囲を選ぶ。 */
async function pickDateRange(
  user: ReturnType<typeof userEvent.setup>,
  triggerName: string,
  fromIso: string,
  toIso: string,
): Promise<void> {
  await user.click(screen.getByRole('button', { name: triggerName }))
  const from = new Date(`${fromIso}T00:00:00`)
  const to = new Date(`${toIso}T00:00:00`)
  await navigateToMonth(user, from.getFullYear(), from.getMonth())
  await user.click(await screen.findByRole('button', { name: dayButtonLabel(from) }))
  await navigateToMonth(user, to.getFullYear(), to.getMonth())
  await user.click(await screen.findByRole('button', { name: dayButtonLabel(to) }))
  await user.click(await screen.findByRole('button', { name: '適用' }))
}

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: { id: 'user-1' } }) }))

/** 勤務予定の無い日(所定の休日)を返す勤怠の予定の応答。 */
function offDay(date: string): EmployeeShiftAssignment {
  return { work_date: date, is_working_day: false } as EmployeeShiftAssignment
}

// fetchShiftAssignmentsが返す勤務予定(テストごとに差し替える。空なら全日が申請できる)。
let scheduleDays: EmployeeShiftAssignment[] = []
// fetchMyCompensatoryLeaveBalanceが返す残数(テストごとに差し替える)。
let balance: CompensatoryLeaveBalance = balanceOf()

describe('MyCompensatoryLeavePage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    scheduleDays = []
    balance = balanceOf()
  })

  it('shows an empty state when there are no grants', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage()

    expect(await screen.findByText('代休の付与はまだありません。')).toBeInTheDocument()
  })

  it('shows the total remaining days, days column, and minutes column (hyphen when null)', async () => {
    const grants: CompensatoryLeaveGrant[] = [
      {
        id: 'grant-1',
        user_id: 'user-1',
        source: 'attendance',
        attendance_day_id: 'day-1',
        work_date: '2026-07-05',
        status: 'confirmed',
        granted_days: 1,
        granted_minutes: null,
        used_days: 0,
        used_minutes: null,
        remaining_days: 1,
        remaining_minutes: null,
        confirmed_at: '2026-07-06T00:00:00+09:00',
        expires_on: '2026-12-31',
        grant_reason: null,
        is_provisional: false,
      },
      {
        id: 'grant-2',
        user_id: 'user-1',
        source: 'attendance',
        attendance_day_id: 'day-2',
        work_date: '2026-07-20',
        status: 'confirmed',
        granted_days: 0.25,
        granted_minutes: 120,
        used_days: 0,
        used_minutes: 0,
        remaining_days: 0.25,
        remaining_minutes: 120,
        confirmed_at: '2026-07-21T00:00:00+09:00',
        expires_on: '2026-12-31',
        grant_reason: null,
        is_provisional: false,
      },
    ]
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue(grants)
    balance = balanceOf({ total_remaining_days: 1.25 })

    renderPage()

    expect(await screen.findByText('1.25')).toBeInTheDocument()
    expect(screen.getByText('2026-07-05')).toBeInTheDocument()
    expect(screen.getByText('2026-07-20')).toBeInTheDocument()
    expect(screen.getByText('120')).toBeInTheDocument()
    expect(screen.getByText('-')).toBeInTheDocument()
  })

  it('shows the remaining days from the balance API as is, not summed from the grants', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([grantOf({ remaining_days: 0.5 })])
    balance = balanceOf({ total_remaining_days: 3 })

    renderPage()

    expect(await screen.findByText('3')).toBeInTheDocument()
    expect(screen.queryByText('0.5')).toBeInTheDocument()
  })

  it('shows the provisional breakdown in days when it is above 0', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ total_remaining_days: 3, provisional_remaining_days: 1 })

    renderPage()

    expect(await screen.findByText('(うち仮付与 1日)')).toBeInTheDocument()
  })

  it('shows the provisional breakdown in time notation when only minutes are provisional', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ total_remaining_minutes: 120, provisional_remaining_minutes: 120 })

    renderPage()

    expect(await screen.findByText('(うち仮付与 2時間)')).toBeInTheDocument()
  })

  it('hides the provisional breakdown when the provisional remaining is 0', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ total_remaining_days: 1 })

    renderPage()

    await screen.findByText('1')
    expect(screen.queryByText(/うち仮付与/)).not.toBeInTheDocument()
  })

  it('marks provisional grants with 仮 and explains when they are confirmed', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([
      grantOf({ id: 'grant-p', work_date: '2026-08-02', status: 'draft', expires_on: null, is_provisional: true }),
      grantOf({ id: 'grant-c', work_date: '2026-07-05' }),
    ])

    renderPage()

    expect(await screen.findByText('2026-08-02')).toBeInTheDocument()
    expect(screen.getAllByRole('status', { name: '仮' })).toHaveLength(1)
    expect(screen.getByText('「仮」の付与は月次勤怠の提出で確定します。')).toBeInTheDocument()
  })

  it('shows the unallocated banner in days when unallocated days are above 0', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ unallocated_days: 1 })

    renderPage()

    expect(
      await screen.findByText(
        '付与の確定を待っている代休が 1日あります。休日出勤した月の月次勤怠を提出すると充当されます。',
      ),
    ).toBeInTheDocument()
  })

  it('shows the unallocated banner in time notation when only unallocated minutes are above 0', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ unallocated_minutes: 120 })

    renderPage()

    expect(await screen.findByText(/付与の確定を待っている代休が 2時間あります。/)).toBeInTheDocument()
  })

  it('hides the unallocated banner when both unallocated values are 0', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    balance = balanceOf({ total_remaining_days: 1 })

    renderPage()

    await screen.findByText('1')
    expect(screen.queryByText(/付与の確定を待っている代休/)).not.toBeInTheDocument()
  })

  it('shows the warnings from a successful workflow request as an alert after the submission', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue({
      ...submittedRequest,
      warnings: [PARTIAL_WARNING],
    })

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('1日分の代休申請を送信しました'))
    expect(screen.getByText(PARTIAL_WARNING)).toBeInTheDocument()
  })

  it('shows no warning alert when the submitted request has no warnings', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue(submittedResponse)

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('1日分の代休申請を送信しました'))
    expect(screen.queryByText(PARTIAL_WARNING)).not.toBeInTheDocument()
  })

  it('shows an empty state when there are no requests', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage()

    expect(await screen.findByText('代休申請はまだありません。')).toBeInTheDocument()
  })

  it('submits a full-day leave request with the entered values', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue(submittedResponse)

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() =>
      expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).toHaveBeenCalledWith({
        dates: ['2026-08-10'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
      }),
    )
  })

  it('shows each 422 message once under its field and the heading above the button (hourly leave)', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockRejectedValue(
      new ApiError(422, '最初のエラーの文です。', {
        dates: ['対象日のエラー'],
        leave_type: ['取得単位のエラー'],
        hours: ['取得時間のエラー'],
        approver_user_id: ['承認者のエラー'],
        reason: ['理由のエラー'],
        unknown_key: ['その他のエラー'],
      }),
    )

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.selectOptions(screen.getByLabelText('取得単位'), '時間休')
    await userEvent.type(screen.getByLabelText('取得時間'), '2')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    for (const message of [
      '対象日のエラー',
      '取得単位のエラー',
      '取得時間のエラー',
      '承認者のエラー',
      '理由のエラー',
      'その他のエラー',
    ]) {
      expect(await screen.findAllByText(message)).toHaveLength(1)
    }
    expect(screen.getAllByText('入力内容を確認してください。')).toHaveLength(1)
    expect(screen.queryByText('最初のエラーの文です。')).not.toBeInTheDocument()
  })

  it('allows submitting without an approver when approval is not required', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveRequest').mockResolvedValue(submittedResponse)
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest')

    renderPage([], false)
    await screen.findByText('代休申請はまだありません。')

    expect(screen.queryByText('承認者')).not.toBeInTheDocument()
    expect(screen.getByText(/承認は不要です/)).toBeInTheDocument()

    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() =>
      expect(compensatoryLeaveApi.createCompensatoryLeaveRequest).toHaveBeenCalledWith({
        dates: ['2026-08-10'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: undefined,
        reason: undefined,
      }),
    )
    // 承認不要の設定では直接の申請の入口を呼び、ワークフローの入口は呼ばない。
    expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).not.toHaveBeenCalled()
  })

  async function fillApprover(user: ReturnType<typeof userEvent.setup>) {
    await user.click(screen.getByLabelText('承認者'))
    await user.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await user.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
  }

  it('sends a date range once as one request with the expanded dates', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue(submittedResponse)

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')
    expect(screen.getByText('3日分を1つの申請として送信します。')).toBeInTheDocument()
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).toHaveBeenCalledTimes(1))
    expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).toHaveBeenCalledWith({
        dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
    })
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('3日分の代休申請を送信しました'))
  })

  it('sends individually selected (non-consecutive) dates once as one request', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue(submittedResponse)

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await pickDate(user, '対象日', '2026-08-12')
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).toHaveBeenCalledTimes(1))
    expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).toHaveBeenCalledWith({
        dates: ['2026-08-10', '2026-08-12'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
    })
  })

  it('shows a date without a work schedule on the spot and blocks submitting', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockResolvedValue(submittedResponse)
    scheduleDays = [offDay('2026-08-11')]

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')
    await fillApprover(user)

    expect(await screen.findByText('2026-08-11は勤務予定日ではないため申請できません。')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '申請する' })).toBeDisabled()
    expect(compensatoryLeaveApi.createCompensatoryLeaveWorkflowRequest).not.toHaveBeenCalled()
  })

  it('shows the 422 message about a non-working date under the dates field once', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest').mockRejectedValue(
      new ApiError(422, '2026-08-10は勤務予定日ではないため申請できません。', {
        dates: ['2026-08-10は勤務予定日ではないため申請できません。'],
      }),
    )

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    expect(await screen.findAllByText('2026-08-10は勤務予定日ではないため申請できません。')).toHaveLength(1)
  })

  it('hides the leave-type select once the target date range spans multiple days', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    expect(screen.getByLabelText('取得単位')).toBeInTheDocument()

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')

    expect(screen.queryByLabelText('取得単位')).not.toBeInTheDocument()
    expect(screen.getByText('複数日をまとめて申請する場合、取得単位は全休固定になります。')).toBeInTheDocument()
  })

  it('prefills the target date from the ?date= URL query param', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage([], true, '/compensatory-leave?date=2026-08-20')
    await screen.findByText('代休申請はまだありません。')

    expect(screen.getByText('2026-08-20')).toBeInTheDocument()
  })

  it('adds a date as a chip and clears the picker when a date is selected', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage()
    await screen.findByText('代休申請はまだありません。')

    const user = userEvent.setup()
    await pickDate(user, '対象日', '2026-08-10')
    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '対象日' })).toHaveTextContent('日付を選択')

    await pickDate(user, '対象日', '2026-08-12')
    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByText('2026-08-12')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: '2026-08-10を削除' }))
    expect(screen.queryByText('2026-08-10')).not.toBeInTheDocument()
    expect(screen.getByText('2026-08-12')).toBeInTheDocument()
  })

  it('shows submitted requests and cancels them', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest').mockResolvedValue({
      ...submittedRequest,
      status: 'cancelled',
    })

    renderPage([submittedRequest])

    expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByText('申請中')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '取消' }))
    await userEvent.click(await screen.findByRole('button', { name: '取消する' }))

    await waitFor(() => expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).toHaveBeenCalledWith(submittedRequest.id))
  })

  it('says the origin was rejected and shows the previous rejection reason when resubmitting a rejected request', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(rejectedOriginWorkflowRequest)

    renderPage([], true, '/compensatory-leave?resubmissionOf=wf-1')

    expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
    expect(screen.getByText('前回の却下理由')).toBeInTheDocument()
    expect(screen.getByText('金額が規程を超えています')).toBeInTheDocument()
    expect(screen.queryByText('差し戻された申請を元にしています')).not.toBeInTheDocument()
  })

  it('keeps the returned notice and hides the rejection reason when the origin was returned', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue({
      ...rejectedOriginWorkflowRequest,
      status: 'returned',
      returned_at: '2026-08-02T00:00:00+09:00',
      rejected_at: null,
      rejection_reason: null,
    })

    renderPage([], true, '/compensatory-leave?resubmissionOf=wf-1')

    expect(await screen.findByText('差し戻された申請を元にしています')).toBeInTheDocument()
    expect(screen.queryByText('却下された申請を元にしています')).not.toBeInTheDocument()
    expect(screen.queryByText('前回の却下理由')).not.toBeInTheDocument()
  })

  describe('差し戻された取消の申請の「申請し直す」(cancelRequest)', () => {
    const approved = { ...submittedRequest, status: 'approved' as const, approved_at: '2026-08-02T00:00:00+09:00' }
    const query = `cancelRequest=request-1&reason=${encodeURIComponent('私用')}&approver=${approver.id}`

    beforeEach(() => {
      // 取消の申請の「申請し直す」は元の休暇を個別取得する(一覧は走査しない)。
      vi.spyOn(compensatoryLeaveApi, 'fetchCompensatoryLeaveRequest').mockResolvedValue(approved)
    })

    it('opens the cancel dialog prefilled with the reason and approver', async () => {
      vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
      vi.spyOn(compensatoryLeaveApi, 'requestCompensatoryLeaveCancellation').mockResolvedValue(approved)

      renderPage([approved], true, `/compensatory-leave?${query}`)

      const dialog = await screen.findByRole('dialog')
      expect(screen.getByText('差し戻された申請を元にしています')).toBeInTheDocument()
      expect(within(dialog).getByLabelText('理由(任意)')).toHaveValue('私用')
      expect(await within(dialog).findByText('承認者花子(hanako@example.com)')).toBeInTheDocument()

      await userEvent.click(within(dialog).getByRole('button', { name: '取消を申請する' }))

      await waitFor(() =>
        expect(compensatoryLeaveApi.requestCompensatoryLeaveCancellation).toHaveBeenCalledWith('request-1', { approver_user_id: approver.id, reason: '私用' }),
      )
    })

    it('shows the reason instead of the dialog when the leave is already cancelled', async () => {
      vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

      vi.spyOn(compensatoryLeaveApi, 'fetchCompensatoryLeaveRequest').mockResolvedValue({ ...approved, status: 'cancelled' as const })

      renderPage([approved], true, `/compensatory-leave?${query}`)

      expect(await screen.findByText('元の休暇は既に取り消されているため、取消を申請できません。')).toBeInTheDocument()
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })
  })

  describe('承認済みの休暇の取消', () => {
    const approvedRequest = { ...submittedRequest, status: 'approved' as const, approved_at: '2026-08-02T00:00:00+09:00' }

    async function pickApprover() {
      await userEvent.click(within(screen.getByRole('dialog')).getByLabelText('承認者'))
      await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
      await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    }

    beforeEach(() => {
      vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])
    })

    it('cancels directly after confirming when approval is not required', async () => {
      vi.spyOn(compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest').mockResolvedValue({ ...approvedRequest, status: 'cancelled' })
      vi.spyOn(compensatoryLeaveApi, 'requestCompensatoryLeaveCancellation')

      renderPage([approvedRequest], false)

      expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消を申請する' })).not.toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      expect(await screen.findByText('2026-08-10の代休を取り消しますか?')).toBeInTheDocument()
      expect(screen.getByText('取り消すと、消化した残数が戻ります。')).toBeInTheDocument()
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: '取り消す' }))

      await waitFor(() => expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).toHaveBeenCalledTimes(1))
      expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).toHaveBeenCalledWith(approvedRequest.id)
      expect(compensatoryLeaveApi.requestCompensatoryLeaveCancellation).not.toHaveBeenCalled()
    })

    it('requests the cancellation with an approver once when approval is required', async () => {
      vi.spyOn(compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest')
      vi.spyOn(compensatoryLeaveApi, 'requestCompensatoryLeaveCancellation').mockResolvedValue(approvedRequest)

      renderPage([approvedRequest], true)

      expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取り消す' })).not.toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))

      expect(await screen.findByText('2026-08-10の代休の取消を申請します。')).toBeInTheDocument()
      expect(screen.getByText('承認されると休暇が取り消され、消化した残数が戻ります。')).toBeInTheDocument()
      const dialog = screen.getByRole('dialog')
      expect(within(dialog).getByRole('button', { name: '取消を申請する' })).toBeDisabled()

      await pickApprover()
      await userEvent.click(within(dialog).getByRole('button', { name: '取消を申請する' }))

      await waitFor(() => expect(compensatoryLeaveApi.requestCompensatoryLeaveCancellation).toHaveBeenCalledTimes(1))
      expect(compensatoryLeaveApi.requestCompensatoryLeaveCancellation).toHaveBeenCalledWith(approvedRequest.id, { approver_user_id: approver.id, reason: undefined })
      expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).not.toHaveBeenCalled()
    })

    it('shows a 422 from the cancellation request in the dialog and keeps it open', async () => {
      vi.spyOn(compensatoryLeaveApi, 'requestCompensatoryLeaveCancellation').mockRejectedValue(
        new ApiError(422, '取消の申請中の休暇は取消を申請できません。', {}),
      )

      renderPage([approvedRequest], true)

      await screen.findByText('2026-08-10')
      await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))
      await pickApprover()
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: '取消を申請する' }))

      expect(await within(screen.getByRole('dialog')).findByText(/取消の申請中の休暇は取消を申請できません。/)).toBeInTheDocument()
    })

    it('shows 取消を申請中 with a link to the request detail and no operation while the cancellation is pending', async () => {
      renderPage([{ ...approvedRequest, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'submitted' } }], true)

      expect(await screen.findByText('取消を申請中')).toBeInTheDocument()
      expect(screen.getByRole('link', { name: '申請詳細を開く' })).toHaveAttribute('href', '/requests/cancel-wf-1')
      expect(screen.queryByRole('button', { name: '取り消す' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消を申請する' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消' })).not.toBeInTheDocument()
    })
  })

  it('shows the pagination below the request list', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage([], true, '/compensatory-leave', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
  })

  it('reads the requestPage URL query param and moves between pages', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage([], true, '/compensatory-leave?requestPage=2&date=2026-08-20', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 2 / 2 ページ')).toBeInTheDocument()
    expect(compensatoryLeaveApi.fetchMyCompensatoryLeaveRequests).toHaveBeenCalledWith({ page: 2 })

    await userEvent.click(screen.getByRole('button', { name: '前のページ' }))

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
    expect(compensatoryLeaveApi.fetchMyCompensatoryLeaveRequests).toHaveBeenCalledWith({ page: 1 })
    // 既存の date クエリは残る。
    expect(screen.getByText('2026-08-20')).toBeInTheDocument()
  })

  it('drops the requestPage query param when returning to the first page', async () => {
    vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveGrants').mockResolvedValue([])

    renderPage([], true, '/compensatory-leave?requestPage=2&date=2026-08-20', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 2 / 2 ページ')).toBeInTheDocument()
    expect(screen.getByTestId('location-search')).toHaveTextContent('requestPage=2')

    await userEvent.click(screen.getByRole('button', { name: '前のページ' }))

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
    expect(screen.getByTestId('location-search').textContent).not.toContain('requestPage')
    expect(screen.getByTestId('location-search').textContent).toContain('date=2026-08-20')
  })
})
