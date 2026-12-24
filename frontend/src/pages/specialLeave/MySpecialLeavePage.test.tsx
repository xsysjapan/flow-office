import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as specialLeaveApi from '../../api/specialLeave'
import * as shiftApi from '../../api/employeeShiftAssignments'
import * as usersApi from '../../api/users'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type { Paginated, SpecialLeaveGrant, SpecialLeaveRequest, SpecialLeaveType, User, EmployeeShiftAssignment, WorkflowRequest } from '../../api/types'
import { AppSettingsContext } from '../../contexts/AppSettingsContext'
import { pickDate } from '../../test-support/pickerInteractions'
import { MySpecialLeavePage } from './MySpecialLeavePage'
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

const birthdayType: SpecialLeaveType = { id: '0196a5c4-1111-7000-8000-000000000001', name: '誕生日休暇', is_active: true, requires_grant: true }

const submittedRequest: SpecialLeaveRequest = {
  id: 'request-1',
  user_id: 'user-1',
  special_leave_type_id: birthdayType.id,
  special_leave_type_name: birthdayType.name,
  status: 'submitted',
  leave_type: 'full',
  target_date: '2026-08-10',
  dates: ['2026-08-10'],
  hours: null,
  requested_days: 1,
  reason: null,
  submitted_at: '2026-08-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  workflow_request_id: null,
}

/** 「申請し直す」の元の申請(却下)。再申請の画面に前回の却下理由を出す。 */
const rejectedOriginWorkflowRequest: WorkflowRequest = {
  id: 'wf-1',
  title: '特別休暇申請',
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
  requests: SpecialLeaveRequest[] = [],
  types: SpecialLeaveType[] = [birthdayType],
  specialLeaveRequiresApproval = true,
  initialPath = '/special-leave',
  requestsPaging = { last_page: 1, total: requests.length },
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(shiftApi, 'fetchShiftAssignments').mockImplementation(async () => scheduleDays)
  vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approverSearchResult)
  vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveTypes').mockResolvedValue(types)
  vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveRequests').mockImplementation(async (params) => ({
    data: requests,
    meta: { current_page: params?.page ?? 1, ...requestsPaging },
  }))

  return render(
    <QueryClientProvider client={queryClient}>
      <AppSettingsContext.Provider
        value={{
          systemSettings: {
            paid_leave_requires_approval: true,
            special_leave_requires_approval: specialLeaveRequiresApproval,
            shift_swap_requires_approval: true,
            attendance_requires_approval: true,
            expense_claim_requires_approval: true,
            compensatory_leave_requires_approval: true,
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
          <MySpecialLeavePage />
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

describe('MySpecialLeavePage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    scheduleDays = []
  })

  it('shows an empty state when there are no grants', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage()

    expect(await screen.findByText('特別休暇の付与はまだありません。')).toBeInTheDocument()
  })

  it('shows the remaining days grouped by special leave type', async () => {
    const grants: SpecialLeaveGrant[] = [
      {
        id: 'grant-1',
        user_id: 'user-1',
        special_leave_type_id: birthdayType.id,
        special_leave_type_name: birthdayType.name,
        granted_on: '2026-07-01',
        expires_on: null,
        granted_days: 3,
        used_days: 1,
        remaining_days: 2,
        grant_reason: '誕生月付与',
        status: 'active',
        revoked_at: null,
        revoked_by_user_id: null,
        revoke_reason: null,
      },
    ]
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue(grants)

    renderPage()

    expect(await screen.findByText(/誕生日休暇: 残り/)).toBeInTheDocument()
    expect(screen.getByText('2026-07-01')).toBeInTheDocument()
    expect(screen.getByText('なし')).toBeInTheDocument()
    expect(screen.getByText('誕生月付与')).toBeInTheDocument()
  })

  it('submits a full-day special leave request with the selected type', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockResolvedValue(submittedRequest)

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    await userEvent.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() =>
      expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).toHaveBeenCalledWith({
        special_leave_type_id: birthdayType.id,
        dates: ['2026-08-10'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
      }),
    )
  })

  it('shows each 422 message once under its field and the heading above the button (hourly leave)', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockRejectedValue(
      new ApiError(422, '最初のエラーの文です。', {
        special_leave_type_id: ['種類のエラー'],
        dates: ['対象日のエラー'],
        leave_type: ['取得単位のエラー'],
        hours: ['取得時間のエラー'],
        approver_user_id: ['承認者のエラー'],
        reason: ['理由のエラー'],
        unknown_key: ['その他のエラー'],
      }),
    )

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    await userEvent.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.selectOptions(screen.getByLabelText('取得単位'), '時間休')
    await userEvent.type(screen.getByLabelText('取得時間'), '2')
    await userEvent.click(screen.getByLabelText('承認者'))
    await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    for (const message of [
      '種類のエラー',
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
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveRequest').mockResolvedValue(submittedRequest)
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest')

    renderPage([], [birthdayType], false)
    await screen.findByText('特別休暇申請はまだありません。')

    expect(screen.queryByText('承認者')).not.toBeInTheDocument()
    expect(screen.getByText(/承認は不要です/)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await pickDate(userEvent.setup(), '対象日', '2026-08-10')
    await userEvent.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() =>
      expect(specialLeaveApi.createSpecialLeaveRequest).toHaveBeenCalledWith({
        special_leave_type_id: birthdayType.id,
        dates: ['2026-08-10'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: undefined,
        reason: undefined,
      }),
    )
    // 承認不要の設定では直接の申請の入口を呼び、ワークフローの入口は呼ばない。
    expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).not.toHaveBeenCalled()
  })

  async function fillApprover(user: ReturnType<typeof userEvent.setup>) {
    await user.click(screen.getByLabelText('承認者'))
    await user.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
    await user.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
  }

  it('sends a date range once as one request with the expanded dates', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockResolvedValue(submittedRequest)

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')
    expect(screen.getByText('3日分を1つの申請として送信します。')).toBeInTheDocument()
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).toHaveBeenCalledTimes(1))
    expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).toHaveBeenCalledWith({
        special_leave_type_id: birthdayType.id,
        dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
    })
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('3日分の特別休暇申請を送信しました'))
  })

  it('sends individually selected (non-consecutive) dates once as one request', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockResolvedValue(submittedRequest)

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await pickDate(user, '対象日', '2026-08-12')
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    await waitFor(() => expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).toHaveBeenCalledTimes(1))
    expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).toHaveBeenCalledWith({
        special_leave_type_id: birthdayType.id,
        dates: ['2026-08-10', '2026-08-12'],
        leave_type: 'full',
        hours: undefined,
        approver_user_id: approver.id,
        reason: undefined,
    })
  })

  it('shows a date without a work schedule on the spot and blocks submitting', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockResolvedValue(submittedRequest)
    scheduleDays = [offDay('2026-08-11')]

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')
    await fillApprover(user)

    expect(await screen.findByText('2026-08-11は勤務予定日ではないため申請できません。')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '申請する' })).toBeDisabled()
    expect(specialLeaveApi.createSpecialLeaveWorkflowRequest).not.toHaveBeenCalled()
  })

  it('shows the 422 message about a non-working date under the dates field once', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest').mockRejectedValue(
      new ApiError(422, '2026-08-10は勤務予定日ではないため申請できません。', {
        dates: ['2026-08-10は勤務予定日ではないため申請できません。'],
      }),
    )

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('特別休暇の種類'), '誕生日休暇')
    await pickDate(user, '対象日', '2026-08-10')
    await fillApprover(user)
    await user.click(screen.getByRole('button', { name: '申請する' }))

    expect(await screen.findAllByText('2026-08-10は勤務予定日ではないため申請できません。')).toHaveLength(1)
  })

  it('hides the leave-type select once the target date range spans multiple days', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

    expect(screen.getByLabelText('取得単位')).toBeInTheDocument()

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('対象日の指定方法'), '期間を指定')
    await pickDateRange(user, '対象日(期間)', '2026-08-10', '2026-08-12')

    expect(screen.queryByLabelText('取得単位')).not.toBeInTheDocument()
    expect(screen.getByText('複数日をまとめて申請する場合、取得単位は全休固定になります。')).toBeInTheDocument()
  })

  it('prefills the target date from the ?date= URL query param', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage([], [birthdayType], true, '/special-leave?date=2026-08-20')
    await screen.findByText('特別休暇申請はまだありません。')

    expect(screen.getByText('2026-08-20')).toBeInTheDocument()
  })

  it('adds a date as a chip and clears the picker when a date is selected', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage()
    await screen.findByText('特別休暇申請はまだありません。')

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
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(specialLeaveApi, 'cancelSpecialLeaveRequest').mockResolvedValue({ ...submittedRequest, status: 'cancelled' })

    renderPage([submittedRequest])

    expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getAllByText('誕生日休暇').length).toBeGreaterThan(0)
    expect(screen.getByText('申請中')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '取消' }))
    await userEvent.click(await screen.findByRole('button', { name: '取消する' }))

    await waitFor(() => expect(specialLeaveApi.cancelSpecialLeaveRequest).toHaveBeenCalledWith(submittedRequest.id))
  })

  it('says the origin was rejected and shows the previous rejection reason when resubmitting a rejected request', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(rejectedOriginWorkflowRequest)

    renderPage([], [birthdayType], true, '/special-leave?resubmissionOf=wf-1')

    expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
    expect(screen.getByText('前回の却下理由')).toBeInTheDocument()
    expect(screen.getByText('金額が規程を超えています')).toBeInTheDocument()
    expect(screen.queryByText('差し戻された申請を元にしています')).not.toBeInTheDocument()
  })

  it('keeps the returned notice and hides the rejection reason when the origin was returned', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue({
      ...rejectedOriginWorkflowRequest,
      status: 'returned',
      returned_at: '2026-08-02T00:00:00+09:00',
      rejected_at: null,
      rejection_reason: null,
    })

    renderPage([], [birthdayType], true, '/special-leave?resubmissionOf=wf-1')

    expect(await screen.findByText('差し戻された申請を元にしています')).toBeInTheDocument()
    expect(screen.queryByText('却下された申請を元にしています')).not.toBeInTheDocument()
    expect(screen.queryByText('前回の却下理由')).not.toBeInTheDocument()
  })

  describe('差し戻された取消の申請の「申請し直す」(cancelRequest)', () => {
    const approved = { ...submittedRequest, status: 'approved' as const, approved_at: '2026-08-02T00:00:00+09:00' }
    const query = `cancelRequest=request-1&reason=${encodeURIComponent('私用')}&approver=${approver.id}`

    beforeEach(() => {
      // 取消の申請の「申請し直す」は元の休暇を個別取得する(一覧は走査しない)。
      vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveRequest').mockResolvedValue(approved)
    })

    it('opens the cancel dialog prefilled with the reason and approver', async () => {
      vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
      vi.spyOn(specialLeaveApi, 'requestSpecialLeaveCancellation').mockResolvedValue(approved)

      renderPage([approved], [birthdayType], true, `/special-leave?${query}`)

      const dialog = await screen.findByRole('dialog')
      expect(screen.getByText('差し戻された申請を元にしています')).toBeInTheDocument()
      expect(within(dialog).getByLabelText('理由(任意)')).toHaveValue('私用')
      expect(await within(dialog).findByText('承認者花子(hanako@example.com)')).toBeInTheDocument()

      await userEvent.click(within(dialog).getByRole('button', { name: '取消を申請する' }))

      await waitFor(() =>
        expect(specialLeaveApi.requestSpecialLeaveCancellation).toHaveBeenCalledWith('request-1', { approver_user_id: approver.id, reason: '私用' }),
      )
    })

    it('shows the reason instead of the dialog when the leave is already cancelled', async () => {
      vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

      vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveRequest').mockResolvedValue({ ...approved, status: 'cancelled' as const })

      renderPage([approved], [birthdayType], true, `/special-leave?${query}`)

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
      vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])
    })

    it('cancels directly after confirming when approval is not required', async () => {
      vi.spyOn(specialLeaveApi, 'cancelSpecialLeaveRequest').mockResolvedValue({ ...approvedRequest, status: 'cancelled' })
      vi.spyOn(specialLeaveApi, 'requestSpecialLeaveCancellation')

      renderPage([approvedRequest], [birthdayType], false)

      expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消を申請する' })).not.toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      expect(await screen.findByText('2026-08-10の誕生日休暇を取り消しますか?')).toBeInTheDocument()
      expect(screen.getByText('取り消すと、消化した残数が戻ります。')).toBeInTheDocument()
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: '取り消す' }))

      await waitFor(() => expect(specialLeaveApi.cancelSpecialLeaveRequest).toHaveBeenCalledTimes(1))
      expect(specialLeaveApi.cancelSpecialLeaveRequest).toHaveBeenCalledWith(approvedRequest.id)
      expect(specialLeaveApi.requestSpecialLeaveCancellation).not.toHaveBeenCalled()
    })

    it('requests the cancellation with an approver once when approval is required', async () => {
      vi.spyOn(specialLeaveApi, 'cancelSpecialLeaveRequest')
      vi.spyOn(specialLeaveApi, 'requestSpecialLeaveCancellation').mockResolvedValue(approvedRequest)

      renderPage([approvedRequest], [birthdayType], true)

      expect(await screen.findByText('2026-08-10')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取り消す' })).not.toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))

      expect(await screen.findByText('2026-08-10の誕生日休暇の取消を申請します。')).toBeInTheDocument()
      expect(screen.getByText('承認されると休暇が取り消され、消化した残数が戻ります。')).toBeInTheDocument()
      const dialog = screen.getByRole('dialog')
      expect(within(dialog).getByRole('button', { name: '取消を申請する' })).toBeDisabled()

      await pickApprover()
      await userEvent.click(within(dialog).getByRole('button', { name: '取消を申請する' }))

      await waitFor(() => expect(specialLeaveApi.requestSpecialLeaveCancellation).toHaveBeenCalledTimes(1))
      expect(specialLeaveApi.requestSpecialLeaveCancellation).toHaveBeenCalledWith(approvedRequest.id, { approver_user_id: approver.id, reason: undefined })
      expect(specialLeaveApi.cancelSpecialLeaveRequest).not.toHaveBeenCalled()
    })

    it('shows a 422 from the cancellation request in the dialog and keeps it open', async () => {
      vi.spyOn(specialLeaveApi, 'requestSpecialLeaveCancellation').mockRejectedValue(
        new ApiError(422, '取消の申請中の休暇は取消を申請できません。', {}),
      )

      renderPage([approvedRequest], [birthdayType], true)

      await screen.findByText('2026-08-10')
      await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))
      await pickApprover()
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: '取消を申請する' }))

      expect(await within(screen.getByRole('dialog')).findByText(/取消の申請中の休暇は取消を申請できません。/)).toBeInTheDocument()
    })

    it('shows 取消を申請中 with a link to the request detail and no operation while the cancellation is pending', async () => {
      renderPage([{ ...approvedRequest, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'submitted' } }], [birthdayType], true)

      expect(await screen.findByText('取消を申請中')).toBeInTheDocument()
      expect(screen.getByRole('link', { name: '申請詳細を開く' })).toHaveAttribute('href', '/requests/cancel-wf-1')
      expect(screen.queryByRole('button', { name: '取り消す' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消を申請する' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '取消' })).not.toBeInTheDocument()
    })
  })

  it('shows the pagination below the request list', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage([], [birthdayType], true, '/special-leave', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
  })

  it('reads the requestPage URL query param and moves between pages', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage([], [birthdayType], true, '/special-leave?requestPage=2&date=2026-08-20', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 2 / 2 ページ')).toBeInTheDocument()
    expect(specialLeaveApi.fetchMySpecialLeaveRequests).toHaveBeenCalledWith({ page: 2 })

    await userEvent.click(screen.getByRole('button', { name: '前のページ' }))

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
    expect(specialLeaveApi.fetchMySpecialLeaveRequests).toHaveBeenCalledWith({ page: 1 })
    // 既存の date クエリは残る。
    expect(screen.getByText('2026-08-20')).toBeInTheDocument()
  })

  it('drops the requestPage query param when returning to the first page', async () => {
    vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveGrants').mockResolvedValue([])

    renderPage([], [birthdayType], true, '/special-leave?requestPage=2&date=2026-08-20', { last_page: 2, total: 21 })

    expect(await screen.findByText('21件中 2 / 2 ページ')).toBeInTheDocument()
    expect(screen.getByTestId('location-search')).toHaveTextContent('requestPage=2')

    await userEvent.click(screen.getByRole('button', { name: '前のページ' }))

    expect(await screen.findByText('21件中 1 / 2 ページ')).toBeInTheDocument()
    expect(screen.getByTestId('location-search').textContent).not.toContain('requestPage')
    expect(screen.getByTestId('location-search').textContent).toContain('date=2026-08-20')
  })
})
