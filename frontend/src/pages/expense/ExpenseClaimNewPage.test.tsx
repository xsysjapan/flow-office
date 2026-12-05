import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation, useSearchParams } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as attachmentsApi from '../../api/attachments'
import { ApiError } from '../../api/client'
import * as attendanceApi from '../../api/attendance'
import * as expenseCategoriesApi from '../../api/expenseCategories'
import * as expenseClaimsApi from '../../api/expenseClaims'
import * as expenseEntryPresetsApi from '../../api/expenseEntryPresets'
import * as usersApi from '../../api/users'
import type { ExpenseCategory, ExpenseClaim, ExpenseEntryPreset, User } from '../../api/types'
import { AppSettingsContext } from '../../contexts/AppSettingsContext'
import { notify } from '../../lib/notify'
import { pickDate } from '../../test-support/pickerInteractions'
import { ExpenseClaimNewPage } from './ExpenseClaimNewPage'

const applicant: User = {
  id: 'applicant-1',
  name: '申請者太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: applicant }),
}))

const transportCategory: ExpenseCategory = {
  id: 1,
  code: 'transportation',
  name: '交通費',
  description: null,
  evidence_type_default: 'fact_reference_available',
  entry_mode: 'batch',
  field_definitions: null,
  receipt_required_threshold: null,
  approval_skip_threshold: null,
  is_active: true,
}

const lodgingCategory: ExpenseCategory = {
  id: 2,
  code: 'lodging',
  name: '宿泊費',
  description: null,
  evidence_type_default: 'receipt_required',
  entry_mode: 'single',
  field_definitions: null,
  receipt_required_threshold: 0,
  approval_skip_threshold: null,
  is_active: true,
}

function draftClaim(overrides: Partial<ExpenseClaim> = {}): ExpenseClaim {
  return {
    id: 'claim-1',
    employee_id: 'applicant-1',
    period_from: null,
    period_to: null,
    status: 'draft',
    workflow_request_id: null,
    approver_user_id: null,
    total_amount: 0,
    submitted_at: null,
    approved_at: null,
    items: [],
    ...overrides,
  }
}

/** テスト検証専用: 現在のURLクエリ文字列を表示する。`MemoryRouter`は`window.location`を
 *  更新しないため、`?category=`の書き込みは`useSearchParams`経由でこの表示を通じて確認する。 */
function LocationSearchProbe() {
  const [searchParams] = useSearchParams()
  return <div data-testid="location-search">{searchParams.toString()}</div>
}

function ListSearchProbe() {
  return <p data-testid="list-search">{useLocation().search}</p>
}

function renderPage(
  categories: ExpenseCategory[] = [transportCategory, lodgingCategory],
  initialPath: string | { pathname: string; state?: unknown } = '/expenses/new',
  presets: ExpenseEntryPreset[] = [],
  expenseClaimRequiresApproval = true,
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(expenseCategoriesApi, 'fetchExpenseCategories').mockResolvedValue(categories)
  // プリセットの経費区分での絞り込みはAPI側(definition item側のcategory_id)で行うため、
  // モックでも同じ絞り込みを再現する。
  vi.spyOn(expenseEntryPresetsApi, 'fetchExpenseEntryPresets').mockImplementation((filters = {}) => {
    const matched = filters.category_id
      ? presets.filter((preset) => preset.definition.some((item) => item.category_id === filters.category_id))
      : presets
    return Promise.resolve({
      data: matched,
      meta: { current_page: 1, last_page: 1, total: matched.length },
      links: { next: null, prev: null },
    })
  })
  vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])
  vi.spyOn(usersApi, 'fetchUsers').mockResolvedValue({
    data: [],
    meta: { current_page: 1, last_page: 1, total: 0 },
    links: { next: null, prev: null },
  })

  return render(
    <QueryClientProvider client={queryClient}>
      <AppSettingsContext.Provider
        value={{
          systemSettings: {
            paid_leave_requires_approval: true,
            special_leave_requires_approval: true,
            shift_swap_requires_approval: true,
            attendance_requires_approval: true,
            expense_claim_requires_approval: expenseClaimRequiresApproval,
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
          <Routes>
            <Route
              path="/expenses"
              element={
                <>
                  <p>経費精算一覧</p>
                  <ListSearchProbe />
                </>
              }
            />
            <Route
              path="/expenses/new"
              element={
                <>
                  <ExpenseClaimNewPage />
                  <LocationSearchProbe />
                </>
              }
            />
            <Route
              path="/expenses/:id/edit"
              element={
                <>
                  <ExpenseClaimNewPage />
                  <LocationSearchProbe />
                </>
              }
            />
            <Route path="/expenses/:id" element={<p>経費精算詳細ページ</p>} />
          </Routes>
        </MemoryRouter>
      </AppSettingsContext.Provider>
    </QueryClientProvider>,
  )
}

/** 「個別に経費登録」を選び、経費区分選択ステップへ進む。多くのテストは登録方法の
 *  選択自体ではなく、その先の区分選択・入力フォームの挙動を検証するために使う。 */
async function selectIndividualEntryMode() {
  await userEvent.click(await screen.findByRole('button', { name: '個別に登録する' }))
}

/** 「まとめて経費登録」を選び、タイトルを決めて区分選択ステップまで進める。交通費
 *  (entry_mode='batch')は「まとめて登録」のときだけ表形式(複数行)の入力になるため、
 *  表形式入力そのものを検証するテストはこのヘルパーを使う。呼び出し側で
 *  createExpenseClaim・updateExpenseClaimTitle・fetchExpenseClaimをあらかじめ
 *  モックしておくこと。 */
async function selectBulkEntryMode(title = 'テスト用タイトル') {
  await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))
  await userEvent.type(await screen.findByLabelText('タイトル'), title)
  await userEvent.click(screen.getByRole('button', { name: '次へ' }))
}

describe('ExpenseClaimNewPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('shows the entry mode selection step first when starting a brand new claim', async () => {
    renderPage()

    expect(await screen.findByRole('button', { name: '個別に登録する' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'まとめて登録する' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '交通費' })).not.toBeInTheDocument()
  })

  it('shows the category selection step after choosing 個別に経費登録, without asking for a target period', async () => {
    renderPage()
    await selectIndividualEntryMode()

    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '宿泊費' })).toBeInTheDocument()
    expect(screen.queryByLabelText('対象期間(開始)')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('対象期間(終了)')).not.toBeInTheDocument()
  })

  it('lets the user go back from category selection to the entry mode choice', async () => {
    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '登録方法の選択に戻る' }))

    expect(await screen.findByRole('button', { name: '個別に登録する' })).toBeInTheDocument()
  })

  it('shows a title step with clickable suggestions when choosing まとめて経費登録, and creates the claim with the chosen title', async () => {
    vi.setSystemTime(new Date('2026-07-15T00:00:00+09:00'))
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    const updateTitle = vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(
      draftClaim({ title: '2026年7月分交通費' }),
    )

    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))

    expect(await screen.findByLabelText('タイトル')).toHaveValue('')
    const suggestion = screen.getByRole('button', { name: '2026年7月分交通費' })
    await userEvent.click(suggestion)

    await waitFor(() => expect(createClaim).toHaveBeenCalledWith())
    await waitFor(() => expect(updateTitle).toHaveBeenCalledWith('claim-1', '2026年7月分交通費'))
    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()

    vi.useRealTimers()
  })

  it('lets the user type a custom title in the まとめて経費登録 flow', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    const updateTitle = vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())

    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))

    const nextButton = screen.getByRole('button', { name: '次へ' })
    expect(nextButton).toBeDisabled()

    await userEvent.type(await screen.findByLabelText('タイトル'), '大阪出張分')
    expect(nextButton).toBeEnabled()
    await userEvent.click(nextButton)

    await waitFor(() => expect(createClaim).toHaveBeenCalledWith())
    await waitFor(() => expect(updateTitle).toHaveBeenCalledWith('claim-1', '大阪出張分'))
  })

  it('lets the user go back from the title step to the entry mode choice', async () => {
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))
    await userEvent.click(await screen.findByRole('button', { name: '登録方法の選択に戻る' }))

    expect(await screen.findByRole('button', { name: '個別に登録する' })).toBeInTheDocument()
  })

  it('suggests a title from the first saved item when using 個別に経費登録', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockResolvedValue({
      id: 'item-1',
      category_id: 2,
      usage_date: '2026-07-10',
      description: 'ホテルABC',
      amount: 12000,
      project_id: null,
      evidence_type: 'receipt_required',
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: null,
    })
    const updateTitle = vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(
      draftClaim({ title: '宿泊費(2026-07-10)' }),
    )

    renderPage()
    await selectIndividualEntryMode()
    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
    await screen.findByLabelText('利用日')
    await pickDate(userEvent.setup(), '利用日', '2026-07-10')
    await userEvent.type(screen.getByLabelText('金額'), '12000')
    await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
    await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

    await waitFor(() =>
      expect(updateTitle).toHaveBeenCalledWith('claim-1', '宿泊費(2026-07-10)'),
    )
  })

  it('shows the batch table for 交通費 when registered via まとめて経費登録, without creating items yet', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    const addItemsBulk = vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk')

    renderPage()
    await selectBulkEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    expect(await screen.findByRole('button', { name: '行を追加' })).toBeInTheDocument()
    expect(addItemsBulk).not.toHaveBeenCalled()
  })

  it('shows a single-item form for 交通費 when registered via 個別に経費登録, without a batch table', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())

    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    expect(await screen.findByLabelText('出発地')).toBeInTheDocument()
    expect(await screen.findByLabelText('到着地')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '行を追加' })).not.toBeInTheDocument()
    expect(createClaim).not.toHaveBeenCalled()
  })

  it('lets a batch category be filled from a preset applicable to it, without showing presets for other categories', async () => {
    const presets: ExpenseEntryPreset[] = [
      {
        id: 1,
        visibility: 'personal',
        owner_user_id: 'applicant-1',
        name: '自宅⇔会社',
        description: null,
        preset_type: 'single_item',
        definition: [{ category_id: 1, description: '自宅 → 会社(電車)', amount: 420 }],
        is_active: true,
        usage_count: 3,
        last_used_at: null,
        created_by: 'applicant-1',
      },
      {
        id: 2,
        visibility: 'personal',
        owner_user_id: 'applicant-1',
        name: '技術書購入',
        description: null,
        preset_type: 'single_item',
        definition: [{ category_id: 2, description: '技術書購入', amount: 3000 }],
        is_active: true,
        usage_count: 1,
        last_used_at: null,
        created_by: 'applicant-1',
      },
    ]
    const applyPreset = vi.spyOn(expenseEntryPresetsApi, 'applyExpenseEntryPreset').mockResolvedValue({
      id: 1,
      visibility: 'personal',
      owner_user_id: 'applicant-1',
      name: '自宅⇔会社',
      description: null,
      preset_type: 'single_item',
      definition: [{ category_id: 1, description: '自宅 → 会社(電車)', amount: 420 }],
      is_active: true,
      usage_count: 4,
      last_used_at: null,
      created_by: 'applicant-1',
    })
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())

    renderPage([transportCategory, lodgingCategory], '/expenses/new', presets)
    await selectBulkEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    expect(await screen.findByRole('button', { name: '自宅⇔会社(1件)' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '技術書購入(1件)' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '自宅⇔会社(1件)' }))

    expect(applyPreset).toHaveBeenCalledWith(1)
    expect(await screen.findByDisplayValue('自宅 → 会社(電車)')).toBeInTheDocument()
    expect(screen.getByRole('spinbutton', { name: /1行目の金額/ })).toHaveValue(420)
  })

  it('adds only the selected category rows from a preset that spans multiple categories', async () => {
    const presets: ExpenseEntryPreset[] = [
      {
        id: 5,
        visibility: 'system',
        owner_user_id: null,
        name: '国内1泊出張',
        description: null,
        preset_type: 'multiple_items',
        definition: [
          { category_id: 1, description: '自宅 → 出張先(新幹線)', amount: 14000 },
          { category_id: 2, description: '出張先ホテル', amount: 9000 },
          { category_id: 1, description: '出張先 → 自宅(新幹線)', amount: 14000 },
        ],
        is_active: true,
        usage_count: 0,
        last_used_at: null,
        created_by: null,
      },
    ]
    vi.spyOn(expenseEntryPresetsApi, 'applyExpenseEntryPreset').mockResolvedValue(presets[0])
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())

    renderPage([transportCategory, lodgingCategory], '/expenses/new', presets)
    await selectBulkEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    // 交通費を選んでいるので、宿泊費の明細は件数にも追加行にも含めない。
    await userEvent.click(await screen.findByRole('button', { name: '国内1泊出張(2件)' }))

    expect(await screen.findByDisplayValue('自宅 → 出張先(新幹線)')).toBeInTheDocument()
    expect(screen.getByDisplayValue('出張先 → 自宅(新幹線)')).toBeInTheDocument()
    expect(screen.queryByDisplayValue('出張先ホテル')).not.toBeInTheDocument()
    expect(screen.getByText(/国内1泊出張には他の区分の明細が1件あります/)).toBeInTheDocument()
  })

  it('lets a single-entry category (e.g. 宿泊費) be prefilled from a preset applicable to it', async () => {
    const presets: ExpenseEntryPreset[] = [
      {
        id: 2,
        visibility: 'personal',
        owner_user_id: 'applicant-1',
        name: '技術書購入',
        description: null,
        preset_type: 'single_item',
        definition: [{ category_id: 1, description: '文具店での購入分', amount: 3000 }],
        is_active: true,
        usage_count: 1,
        last_used_at: null,
        created_by: 'applicant-1',
      },
      {
        id: 3,
        visibility: 'personal',
        owner_user_id: 'applicant-1',
        name: '出張ホテル',
        description: null,
        preset_type: 'single_item',
        definition: [
          {
            category_id: 2,
            description: 'ホテルABC - 素泊まり',
            amount: 12000,
            payee: 'ホテルABC',
            content: '素泊まり',
          },
        ],
        is_active: true,
        usage_count: 1,
        last_used_at: null,
        created_by: 'applicant-1',
      },
    ]
    const applyPreset = vi.spyOn(expenseEntryPresetsApi, 'applyExpenseEntryPreset').mockResolvedValue(presets[1])

    renderPage([transportCategory, lodgingCategory], '/expenses/new', presets)
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))

    expect(await screen.findByRole('button', { name: '出張ホテル' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '技術書購入' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '出張ホテル' }))

    expect(applyPreset).toHaveBeenCalledWith(3)
    expect(await screen.findByLabelText('金額')).toHaveValue(12000)
    // 内容だけでなく、区分ごとの入力補助欄(宿泊費なら宿泊先名)も埋まる。
    expect(screen.getByLabelText('宿泊先名')).toHaveValue('ホテルABC')
    expect(screen.getByLabelText('内容')).toHaveValue('素泊まり')
  })

  it('prefills 出発地/到着地 on the 交通費 single-item form from a preset', async () => {
    const presets: ExpenseEntryPreset[] = [
      {
        id: 4,
        visibility: 'personal',
        owner_user_id: 'applicant-1',
        name: '自宅⇔会社',
        description: null,
        preset_type: 'single_item',
        definition: [
          {
            category_id: 1,
            description: '自宅 → 会社(電車)',
            amount: 420,
            departure: '自宅',
            destination: '会社',
          },
        ],
        is_active: true,
        usage_count: 3,
        last_used_at: null,
        created_by: 'applicant-1',
      },
    ]
    vi.spyOn(expenseEntryPresetsApi, 'applyExpenseEntryPreset').mockResolvedValue(presets[0])

    renderPage([transportCategory, lodgingCategory], '/expenses/new', presets)
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))
    await userEvent.click(await screen.findByRole('button', { name: '自宅⇔会社' }))

    expect(await screen.findByLabelText('出発地')).toHaveValue('自宅')
    expect(screen.getByLabelText('到着地')).toHaveValue('会社')
    expect(screen.getByLabelText('内容')).toHaveValue('自宅 → 会社(電車)')
    expect(screen.getByLabelText('金額')).toHaveValue(420)
  })

  it('defers creating items via addExpenseItemsBulk until 明細を保存 is clicked, and reuses the claim created at the title step (batch category)', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    const addItemsBulk = vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk').mockResolvedValue([])
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())

    renderPage()
    await selectBulkEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))
    expect(addItemsBulk).not.toHaveBeenCalled()

    await userEvent.click(await screen.findByRole('button', { name: '行を追加' }))
    await pickDate(userEvent.setup(), '1行目の日付', '2026-07-04')
    await userEvent.type(screen.getByLabelText('1行目の金額'), '420')

    await userEvent.click(screen.getByRole('button', { name: /^明細を保存\(\d+件\)/ }))

    await waitFor(() =>
      expect(addItemsBulk).toHaveBeenCalledWith('claim-1', [
        expect.objectContaining({ usage_date: '2026-07-04', amount: 420, category_id: 1 }),
      ], [[]]),
    )
    // タイトル確定時に作成した下書きをそのまま使い、明細保存のたびに再作成しない。
    expect(createClaim).toHaveBeenCalledTimes(1)
  })

  it('shows the bulk save 422 (items.1.amount) under that row, not in the summary message', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', { 'items.1.amount': ['金額のエラー'] }),
    )

    renderPage()
    await selectBulkEntryMode()
    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    await userEvent.click(await screen.findByRole('button', { name: '行を追加' }))
    await userEvent.click(screen.getByRole('button', { name: '行を追加' }))
    await pickDate(userEvent.setup(), '1行目の日付', '2026-07-04')
    await pickDate(userEvent.setup(), '2行目の日付', '2026-07-05')
    await userEvent.type(screen.getByLabelText('1行目の金額'), '420')
    await userEvent.type(screen.getByLabelText('2行目の金額'), '300')

    await userEvent.click(screen.getByRole('button', { name: /^明細を保存\(\d+件\)/ }))

    expect(await screen.findByText('2行目: 金額のエラー')).toBeInTheDocument()
    expect(screen.queryByText('金額のエラー')).not.toBeInTheDocument()
    expect(screen.queryByRole('listitem')).not.toBeInTheDocument()
  })

  it('shows the bulk save 422 for a receipt (files.1.0) under that row and keeps the input', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', { 'files.1.0': ['ファイルのエラー'] }),
    )

    renderPage()
    await selectBulkEntryMode()
    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    await userEvent.click(await screen.findByRole('button', { name: '行を追加' }))
    await userEvent.click(screen.getByRole('button', { name: '行を追加' }))
    await pickDate(userEvent.setup(), '1行目の日付', '2026-07-04')
    await pickDate(userEvent.setup(), '2行目の日付', '2026-07-05')
    await userEvent.type(screen.getByLabelText('1行目の金額'), '420')
    await userEvent.type(screen.getByLabelText('2行目の金額'), '300')
    await userEvent.upload(screen.getByLabelText('2行目の領収書'), new File(['x'], 'bad.exe'))

    await userEvent.click(screen.getByRole('button', { name: /^明細を保存\(\d+件\)/ }))

    expect(await screen.findByText('2行目: ファイルのエラー')).toBeInTheDocument()
    expect(screen.getByLabelText('2行目の金額')).toHaveValue(300)
  })

  it('shows the single-item form for a single-entry category without creating a draft claim yet', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())

    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))

    expect(await screen.findByLabelText('利用日')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '行を追加' })).not.toBeInTheDocument()
    expect(createClaim).not.toHaveBeenCalled()
  })

  it('creates a draft claim only when the first single item is saved, then keeps reusing it', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockResolvedValue({
      id: 'item-1',
      category_id: 2,
      usage_date: '2026-07-10',
      description: 'ホテルABC',
      amount: 12000,
      project_id: null,
      evidence_type: 'receipt_required',
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: null,
    })

    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
    expect(expenseClaimsApi.createExpenseClaim).not.toHaveBeenCalled()

    await screen.findByLabelText('利用日')
    await pickDate(userEvent.setup(), '利用日', '2026-07-10')
    await userEvent.type(screen.getByLabelText('金額'), '12000')
    await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
    await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

    await waitFor(() => expect(expenseClaimsApi.createExpenseClaim).toHaveBeenCalledWith())
    await waitFor(() =>
      expect(expenseClaimsApi.addExpenseItem).toHaveBeenCalledWith('claim-1', expect.objectContaining({
        category_id: 2,
        usage_date: '2026-07-10',
        amount: 12000,
        description: 'ホテルABC',
      }), []),
    )

    expect(await screen.findByLabelText('宿泊先名')).toHaveValue('')
  })

  it('sends a receipt selected on the single-item form together with the item in one request', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockResolvedValue({
      id: 'item-1',
      category_id: 2,
      usage_date: '2026-07-10',
      description: 'ホテルABC',
      amount: 12000,
      project_id: null,
      evidence_type: 'receipt_required',
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: null,
    })
    const uploadAttachment = vi.spyOn(attachmentsApi, 'uploadAttachment')

    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
    await screen.findByLabelText('利用日')
    await pickDate(userEvent.setup(), '利用日', '2026-07-10')
    await userEvent.type(screen.getByLabelText('金額'), '12000')
    await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')

    const file = new File(['dummy'], 'receipt.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText('領収書(任意)'), file)
    await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

    await waitFor(() =>
      expect(expenseClaimsApi.addExpenseItem).toHaveBeenCalledWith('claim-1', expect.objectContaining({ amount: 12000 }), [file]),
    )
    // 添付は別のAPIでは送らない(明細と1回で送る)。
    expect(uploadAttachment).not.toHaveBeenCalled()
  })

  it('sends receipts selected per row on the batch table together with the items in one request, matched by row order', async () => {
    vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk').mockResolvedValue([
      {
        id: 'item-1',
        category_id: 1,
        usage_date: '2026-07-04',
        description: null,
        amount: 420,
        project_id: null,
        evidence_type: 'fact_reference_available',
        fact_reference_type: null,
        fact_reference_id: null,
        commuting_deduction_amount: null,
      },
      {
        id: 'item-2',
        category_id: 1,
        usage_date: '2026-07-05',
        description: null,
        amount: 800,
        project_id: null,
        evidence_type: 'fact_reference_available',
        fact_reference_type: null,
        fact_reference_id: null,
        commuting_deduction_amount: null,
      },
    ])
    const uploadAttachment = vi.spyOn(attachmentsApi, 'uploadAttachment')

    renderPage()
    await selectBulkEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))

    await userEvent.click(await screen.findByRole('button', { name: '行を追加' }))
    await pickDate(userEvent.setup(), '1行目の日付', '2026-07-04')
    await userEvent.type(screen.getByLabelText('1行目の金額'), '420')
    const file1 = new File(['dummy-1'], 'row1.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText('1行目の領収書'), file1)

    await userEvent.click(screen.getByRole('button', { name: '行を追加' }))
    await pickDate(userEvent.setup(), '2行目の日付', '2026-07-05')
    await userEvent.type(screen.getByLabelText('2行目の金額'), '800')
    // 2行目は領収書を選択しない(全行に必須ではないことの確認を兼ねる)。

    await userEvent.click(screen.getByRole('button', { name: /^明細を保存\(\d+件\)/ }))

    await waitFor(() =>
      expect(expenseClaimsApi.addExpenseItemsBulk).toHaveBeenCalledWith('claim-1', expect.any(Array), [[file1], []]),
    )
    expect(uploadAttachment).not.toHaveBeenCalled()
  })

  it('skips the category selection step when a ?category= shortcut param matches an active category', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())

    renderPage([transportCategory, lodgingCategory], '/expenses/new?category=lodging')

    expect(await screen.findByLabelText('利用日')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '宿泊費' })).not.toBeInTheDocument()
    expect(createClaim).not.toHaveBeenCalled()
  })

  it('ignores a ?category= shortcut param that does not match any active category', async () => {
    renderPage([transportCategory, lodgingCategory], '/expenses/new?category=unknown')

    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '宿泊費' })).toBeInTheDocument()
  })

  it('lets the user go back to category selection via 区分を変更する before anything is saved', async () => {
    renderPage([transportCategory, lodgingCategory], '/expenses/new?category=lodging')

    await screen.findByLabelText('利用日')
    await userEvent.click(screen.getByRole('button', { name: '区分を変更する' }))

    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '宿泊費' })).toBeInTheDocument()
  })

  it('reflects the selected category into ?category= so a reload/URL share keeps the same category', async () => {
    renderPage([transportCategory, lodgingCategory])
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
    await screen.findByLabelText('利用日')

    await waitFor(() => expect(screen.getByTestId('location-search')).toHaveTextContent('category=lodging'))

    await userEvent.click(screen.getByRole('button', { name: '区分を変更する' }))

    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    expect(screen.getByTestId('location-search')).not.toHaveTextContent('category=')
    expect(screen.getByTestId('location-search')).toHaveTextContent('mode=individual')
  })

  it('reflects the selected entry mode into ?mode= so a reload/URL share keeps the same mode', async () => {
    renderPage([transportCategory, lodgingCategory])

    await selectIndividualEntryMode()

    await waitFor(() => expect(screen.getByTestId('location-search')).toHaveTextContent('mode=individual'))

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))
    await screen.findByLabelText('利用日')

    await userEvent.click(screen.getByRole('button', { name: '区分を変更する' }))
    await screen.findByRole('button', { name: '交通費' })

    expect(screen.getByTestId('location-search')).toHaveTextContent('mode=individual')
  })

  it('skips the entry mode selection step when a ?mode= shortcut param matches a valid mode', async () => {
    renderPage([transportCategory, lodgingCategory], '/expenses/new?mode=individual')

    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '個別に登録する' })).not.toBeInTheDocument()
  })

  it('clears ?mode= from the URL when the user goes back to entry mode selection', async () => {
    renderPage([transportCategory, lodgingCategory], '/expenses/new?mode=individual')

    await userEvent.click(await screen.findByRole('button', { name: '交通費' }))
    await screen.findByLabelText('利用日')

    await userEvent.click(screen.getByRole('button', { name: '区分を変更する' }))
    await screen.findByRole('button', { name: '交通費' })

    await userEvent.click(screen.getByRole('button', { name: '登録方法の選択に戻る' }))

    expect(await screen.findByRole('button', { name: '個別に登録する' })).toBeInTheDocument()
    expect(screen.getByTestId('location-search')).not.toHaveTextContent('mode=')
  })

  it('lets the applicant set an optional title for the claim', async () => {
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    const updateTitle = vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())

    renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')

    const titleField = await screen.findByLabelText('申請タイトル')
    const saveButton = screen.getByRole('button', { name: '保存' })
    expect(saveButton).toBeDisabled()

    await userEvent.type(titleField, '大阪出張分')
    expect(saveButton).toBeEnabled()
    await userEvent.click(saveButton)

    await waitFor(() => expect(updateTitle).toHaveBeenCalledWith('claim-1', '大阪出張分'))
  })

  it('does not create a second claim when returning to pick another category (UC-X013)', async () => {
    const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockResolvedValue({
      id: 'item-1',
      category_id: 2,
      usage_date: '2026-07-10',
      description: 'ホテルABC',
      amount: 12000,
      project_id: null,
      evidence_type: 'receipt_required',
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: null,
    })

    renderPage()
    await selectIndividualEntryMode()

    await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
    await screen.findByLabelText('利用日')
    await pickDate(userEvent.setup(), '利用日', '2026-07-10')
    await userEvent.type(screen.getByLabelText('金額'), '12000')
    await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
    await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))
    await waitFor(() => expect(createClaim).toHaveBeenCalled())
    const callCountAfterFirstSave = createClaim.mock.calls.length

    await userEvent.click(await screen.findByRole('button', { name: '別の区分の明細を追加する' }))
    expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '交通費' }))
    await screen.findByLabelText('出発地')
    expect(createClaim.mock.calls.length).toBe(callCountAfterFirstSave)
  })

  it('allows submitting without an approver when expense_claim_requires_approval is false', async () => {
    const submitClaim = vi.spyOn(expenseClaimsApi, 'submitExpenseClaim').mockResolvedValue(
      draftClaim({ status: 'draft' }),
    )
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )

    renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit', [], false)

    expect(screen.queryByLabelText('承認者')).not.toBeInTheDocument()
    expect(await screen.findByText(/現在の設定では経費精算の申請に承認は不要です/)).toBeInTheDocument()
    const submitButton = screen.getByRole('button', { name: '申請する' })
    expect(submitButton).not.toBeDisabled()

    await userEvent.click(submitButton)

    await waitFor(() => expect(submitClaim).toHaveBeenCalledWith('claim-1', undefined))
  })

  it('lets the applicant delete an unwanted draft while resuming its edit', async () => {
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    const deleteClaim = vi.spyOn(expenseClaimsApi, 'deleteExpenseClaim').mockResolvedValue(undefined)

    renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')

    await userEvent.click(await screen.findByRole('button', { name: 'この下書きを削除する' }))
    expect(deleteClaim).not.toHaveBeenCalled()
    await userEvent.click(await screen.findByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteClaim).toHaveBeenCalledWith('claim-1'))
    expect(await screen.findByText('経費精算一覧')).toBeInTheDocument()
  })

  it('returns to the back target recorded by the deleted detail after deleting a draft opened from it', async () => {
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    const deleteClaim = vi.spyOn(expenseClaimsApi, 'deleteExpenseClaim').mockResolvedValue(undefined)

    renderPage([transportCategory, lodgingCategory], {
      pathname: '/expenses/claim-1/edit',
      state: {
        backTo: {
          pathname: '/expenses/claim-1',
          search: '',
          hash: '',
          backTo: { pathname: '/expenses', search: '?page=2', hash: '' },
        },
      },
    })

    await userEvent.click(await screen.findByRole('button', { name: 'この下書きを削除する' }))
    await userEvent.click(await screen.findByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteClaim).toHaveBeenCalledWith('claim-1'))
    expect(await screen.findByText('経費精算一覧')).toBeInTheDocument()
    expect(screen.getByTestId('list-search')).toHaveTextContent('?page=2')
  })

  it('asks for confirmation before deleting a saved expense item, and deletes it once confirmed', async () => {
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    const deleteItem = vi.spyOn(expenseClaimsApi, 'deleteExpenseItem').mockResolvedValue(undefined)

    renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')

    await userEvent.click(await screen.findByRole('button', { name: '削除' }))
    expect(deleteItem).not.toHaveBeenCalled()
    expect(await screen.findByText(/元に戻せません/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteItem).toHaveBeenCalledWith('claim-1', 'item-1'))
  })

  it('does not delete a saved expense item when the delete confirmation is cancelled', async () => {
    vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(
      draftClaim({
        items: [
          {
            id: 'item-1',
            category_id: 2,
            usage_date: '2026-07-10',
            description: 'ホテルABC',
            amount: 12000,
            project_id: null,
            evidence_type: 'receipt_required',
            fact_reference_type: null,
            fact_reference_id: null,
            commuting_deduction_amount: null,
          },
        ],
      }),
    )
    const deleteItem = vi.spyOn(expenseClaimsApi, 'deleteExpenseItem').mockResolvedValue(undefined)

    renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')

    await userEvent.click(await screen.findByRole('button', { name: '削除' }))
    await userEvent.click(await screen.findByRole('button', { name: 'キャンセル' }))

    expect(deleteItem).not.toHaveBeenCalled()
  })

  describe('定期区間控除額の入力', () => {
    const itemWithDeduction = {
      id: 'item-1',
      category_id: 1,
      usage_date: '2026-07-10',
      description: '客先訪問',
      amount: 1000,
      project_id: null,
      evidence_type: 'fact_reference_available' as const,
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: 200,
    }

    function setup() {
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim({ items: [itemWithDeduction] }))
      const updateItem = vi
        .spyOn(expenseClaimsApi, 'updateExpenseItem')
        .mockResolvedValue({ ...itemWithDeduction, commuting_deduction_amount: 250 })
      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')
      return updateItem
    }

    it('does not save or notify while typing, and saves once with one toast on blur', async () => {
      const updateItem = setup()

      const input = await screen.findByLabelText('2026-07-10の定期区間控除額')
      await userEvent.clear(input)
      await userEvent.type(input, '250')
      expect(updateItem).not.toHaveBeenCalled()
      expect(notify.success).not.toHaveBeenCalledWith('明細を保存しました')

      await userEvent.tab()

      await waitFor(() => expect(updateItem).toHaveBeenCalledTimes(1))
      expect(updateItem).toHaveBeenCalledWith(
        'claim-1',
        'item-1',
        expect.objectContaining({ commuting_deduction_amount: 250 }),
      )
      await waitFor(() => expect(notify.success).toHaveBeenCalledTimes(1))
      expect(notify.success).toHaveBeenCalledWith('明細を保存しました')
    })

    it('saves once on Enter, and does not save again when the value is unchanged', async () => {
      const updateItem = setup()

      const input = await screen.findByLabelText('2026-07-10の定期区間控除額')
      await userEvent.clear(input)
      await userEvent.type(input, '250{Enter}')
      await waitFor(() => expect(updateItem).toHaveBeenCalledTimes(1))
      expect(updateItem).toHaveBeenCalledTimes(1)
    })

    it('neither saves nor notifies when blurred without changing the value', async () => {
      const updateItem = setup()

      const input = await screen.findByLabelText('2026-07-10の定期区間控除額')
      await userEvent.click(input)
      await userEvent.tab()

      expect(updateItem).not.toHaveBeenCalled()
      expect(notify.success).not.toHaveBeenCalled()
    })
  })

  describe('下書きを作った後の読み込み(入力の保持)', () => {
    const unprocessable = new ApiError(422, '最初のエラーの文', { amount: ['金額のエラー'] })

    it('keeps the route inputs of the batch table when the first save fails and the draft is being loaded', async () => {
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockReturnValue(new Promise(() => undefined))
      vi.spyOn(expenseClaimsApi, 'addExpenseItemsBulk').mockRejectedValue(new ApiError(500, '最初のエラーの文'))

      // 表形式はまとめて登録(下書きはタイトルの手順で作られる)から入る。下書きの読み込みは終わらない。
      vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
      renderPage()
      await selectBulkEntryMode()
      await userEvent.click(await screen.findByRole('button', { name: '交通費' }))
      await userEvent.click(await screen.findByRole('button', { name: '行を追加' }))
      await pickDate(userEvent.setup(), '1行目の日付', '2026-07-04')
      await userEvent.type(screen.getByLabelText('1行目の金額'), '420')
      await userEvent.type(screen.getByLabelText('1行目の出発地'), '自宅')
      await userEvent.type(screen.getByLabelText('1行目の到着地'), '会社')
      await userEvent.click(screen.getByRole('button', { name: /^明細を保存\(\d+件\)/ }))

      expect(await screen.findByText('最初のエラーの文')).toBeInTheDocument()
      expect(screen.getByLabelText('1行目の出発地')).toHaveValue('自宅')
      expect(screen.getByLabelText('1行目の到着地')).toHaveValue('会社')
      expect(screen.getByLabelText('1行目の金額')).toHaveValue(420)
      expect(screen.getByRole('status')).toBeInTheDocument()
    })

    it('keeps the input and shows the fetch error at the saved items place when the draft fetch fails', async () => {
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockRejectedValue(new ApiError(500, '取得エラーの文'))
      vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockRejectedValue(unprocessable)

      renderPage([transportCategory, lodgingCategory], '/expenses/new?category=lodging')
      await screen.findByLabelText('利用日')
      await pickDate(userEvent.setup(), '利用日', '2026-07-10')
      await userEvent.type(screen.getByLabelText('金額'), '12000')
      await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
      await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

      expect(await screen.findByText('取得エラーの文')).toBeInTheDocument()
      expect(screen.getByLabelText('宿泊先名')).toHaveValue('ホテルABC')
      expect(screen.getByLabelText('金額')).toHaveValue(12000)
    })

    it('replaces the whole page with the error when opening an existing draft fails to load', async () => {
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockRejectedValue(new ApiError(500, '取得エラーの文'))

      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')

      expect(await screen.findByText('取得エラーの文')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '宿泊費' })).not.toBeInTheDocument()
    })

    it('keeps the bulk title step with its error and without a back button when the claim is created but the title fails', async () => {
      const createClaim = vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockReturnValue(new Promise(() => undefined))
      const updateTitle = vi
        .spyOn(expenseClaimsApi, 'updateExpenseClaimTitle')
        .mockRejectedValueOnce(new ApiError(422, '最初のエラーの文', { title: ['タイトルのエラー'] }))
        .mockResolvedValue(draftClaim())

      renderPage()
      await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))
      await userEvent.type(await screen.findByLabelText('タイトル'), '出張精算')
      await userEvent.click(screen.getByRole('button', { name: '次へ' }))

      expect(await screen.findByText('タイトルのエラー')).toBeInTheDocument()
      expect(screen.getByLabelText('タイトル')).toHaveValue('出張精算')
      expect(screen.queryByRole('button', { name: '登録方法の選択に戻る' })).not.toBeInTheDocument()

      // その場で再送信でき、下書きは作り直さない。成功すると区分の選択へ進む。
      await userEvent.click(screen.getByRole('button', { name: '次へ' }))
      await waitFor(() => expect(updateTitle).toHaveBeenCalledTimes(2))
      expect(createClaim).toHaveBeenCalledTimes(1)
      expect(await screen.findByRole('button', { name: '交通費' })).toBeInTheDocument()
    })

    it('ignores a failure of the suggested title after saving the first item', async () => {
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockRejectedValue(new ApiError(500, 'タイトルの失敗'))
      vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockResolvedValue({
        id: 'item-1',
        category_id: 2,
        usage_date: '2026-07-10',
        description: 'ホテルABC',
        amount: 12000,
        project_id: null,
        evidence_type: 'receipt_required',
        fact_reference_type: null,
        fact_reference_id: null,
        commuting_deduction_amount: null,
      })
      const unhandled = vi.fn()
      process.on('unhandledRejection', unhandled)

      renderPage([transportCategory, lodgingCategory], '/expenses/new?mode=individual&category=lodging')
      await screen.findByLabelText('利用日')
      await pickDate(userEvent.setup(), '利用日', '2026-07-10')
      await userEvent.type(screen.getByLabelText('金額'), '12000')
      await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
      await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

      await waitFor(() => expect(notify.success).toHaveBeenCalledWith('明細を保存しました'))
      await new Promise((resolve) => setTimeout(resolve, 20))
      process.off('unhandledRejection', unhandled)
      expect(unhandled).not.toHaveBeenCalled()
    })
  })

  describe('422の項目エラー', () => {
    const savedItem = {
      id: 'item-1',
      category_id: 1,
      usage_date: '2026-07-10',
      description: '客先訪問',
      amount: 1000,
      project_id: null,
      evidence_type: 'fact_reference_available' as const,
      fact_reference_type: null,
      fact_reference_id: null,
      commuting_deduction_amount: 200,
    }

    function expectEachOnce(errors: Record<string, string[]>) {
      for (const messages of Object.values(errors)) {
        expect(screen.getAllByText(messages[0])).toHaveLength(1)
      }
      expect(screen.getAllByText('入力内容を確認してください。')).toHaveLength(1)
      expect(screen.queryByText('最初のエラーの文')).not.toBeInTheDocument()
    }

    it('shows the title error under the title field in the まとめて経費登録 title step', async () => {
      const errors = { title: ['タイトルのエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage()
      await userEvent.click(await screen.findByRole('button', { name: 'まとめて登録する' }))
      await userEvent.type(await screen.findByLabelText('タイトル'), 'タイトル')
      await userEvent.click(screen.getByRole('button', { name: '次へ' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('shows the single-item form errors under their fields', async () => {
      const errors = {
        usage_date: ['利用日のエラー'],
        amount: ['金額のエラー'],
        payment_bearer: ['支払方法のエラー'],
        unknown_key: ['未知のキーのエラー'],
      }
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      // 下書きの無い状態の初回の保存。作成の後の読み込みを遅らせ、読み込み中の間も入力が残ることを確かめる。
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockReturnValue(new Promise(() => undefined))
      renderPage([transportCategory, lodgingCategory], '/expenses/new?mode=individual')
      await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
      await screen.findByLabelText('利用日')
      await pickDate(userEvent.setup(), '利用日', '2026-07-10')
      await userEvent.type(screen.getByLabelText('金額'), '12000')
      await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
      await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
      // 422のときは入力を残す(消さない)。取得中は保存済みの明細の場所だけが読み込み中になる。
      expect(screen.getByLabelText('宿泊先名')).toHaveValue('ホテルABC')
      expect(screen.getByRole('status')).toBeInTheDocument()
      // 離脱警告も効く(入力が残っているので、タブを閉じる・リロードの警告が有効)。
      const beforeUnload = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(beforeUnload)
      expect(beforeUnload.defaultPrevented).toBe(true)
    })

    it('shows the receipt file error under the receipt field of the single-item form', async () => {
      const errors = { 'files.0': ['ファイルのエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'createExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockResolvedValue(draftClaim())
      vi.spyOn(expenseClaimsApi, 'addExpenseItem').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage()
      await selectIndividualEntryMode()
      await userEvent.click(await screen.findByRole('button', { name: '宿泊費' }))
      await screen.findByLabelText('利用日')
      await pickDate(userEvent.setup(), '利用日', '2026-07-10')
      await userEvent.type(screen.getByLabelText('金額'), '12000')
      await userEvent.type(screen.getByLabelText('宿泊先名'), 'ホテルABC')
      await userEvent.upload(screen.getByLabelText('領収書(任意)'), new File(['dummy'], 'receipt.png', { type: 'image/png' }))
      await userEvent.click(screen.getByRole('button', { name: '明細を保存して続けて入力する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('shows the claim title error under the title field of the saved items section', async () => {
      const errors = { title: ['申請タイトルのエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim({ items: [savedItem] }))
      vi.spyOn(expenseClaimsApi, 'updateExpenseClaimTitle').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')
      await userEvent.type(await screen.findByLabelText('申請タイトル'), '大阪出張分')
      await userEvent.click(screen.getByRole('button', { name: '保存' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('shows the commuting deduction error under the item row', async () => {
      const errors = { commuting_deduction_amount: ['控除額のエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim({ items: [savedItem] }))
      vi.spyOn(expenseClaimsApi, 'updateExpenseItem').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')
      const input = await screen.findByLabelText('2026-07-10の定期区間控除額')
      await userEvent.clear(input)
      await userEvent.type(input, '250{Enter}')

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('shows the approver error under the approver field when approval is required', async () => {
      const errors = { approver_user_id: ['承認者のエラー'], unknown_key: ['未知のキーのエラー'] }
      const approver: User = { ...applicant, id: 'approver-1', name: '承認者花子', email: 'hanako@example.com' }
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim({ items: [savedItem] }))
      vi.spyOn(expenseClaimsApi, 'submitExpenseClaim').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({
        data: [approver],
        meta: { current_page: 1, last_page: 1, total: 1 },
        links: { next: null, prev: null },
      })

      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit')
      await userEvent.click(await screen.findByLabelText('承認者'))
      await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
      await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
      await userEvent.click(screen.getByRole('button', { name: '申請する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })

    it('keeps the approver error in the summary when no approver field is drawn', async () => {
      const errors = { approver_user_id: ['承認者のエラー'], unknown_key: ['未知のキーのエラー'] }
      vi.spyOn(expenseClaimsApi, 'fetchExpenseClaim').mockResolvedValue(draftClaim({ items: [savedItem] }))
      vi.spyOn(expenseClaimsApi, 'submitExpenseClaim').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))

      renderPage([transportCategory, lodgingCategory], '/expenses/claim-1/edit', [], false)
      await userEvent.click(await screen.findByRole('button', { name: '申請する' }))

      expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
      expectEachOnce(errors)
    })
  })
})
