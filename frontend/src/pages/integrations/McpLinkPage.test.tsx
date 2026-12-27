import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import * as usersApi from '../../api/users'
import type { McpLinkRequest, Paginated, UserSearchResult } from '../../api/types'
import { notify } from '../../lib/notify'
import { McpLinkPage } from './McpLinkPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const baseRequest: McpLinkRequest = {
  client_name: 'Claude',
  verified: true,
  certified_by_org: false,
  can_certify: false,
  redirect_host: 'claude.ai',
  redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
  is_destination_trusted: false,
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠を閲覧する', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻を行う', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠を編集する', required: false, write: true },
  ],
  cancel_url: 'https://claude.ai/callback?error=access_denied&nonce=abc',
  pending_trust_request: null,
}

const assign = vi.fn()
const originalLocation = window.location

function renderPage(url = '/mcp-link?request=signed.jwt.value') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[url]}>
        <McpLinkPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

function mockRequest(overrides: Partial<McpLinkRequest> = {}) {
  vi.spyOn(integrationsApi, 'getMcpLinkRequest').mockResolvedValue({ data: { ...baseRequest, ...overrides } })
}

describe('McpLinkPage', () => {
  beforeEach(() => {
    assign.mockReset()
    vi.mocked(notify.success).mockClear()
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: { ...originalLocation, assign },
    })
  })

  afterEach(() => {
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation })
    vi.restoreAllMocks()
  })

  it('shows the client name, verified badge, host and the self-declared notice', async () => {
    mockRequest()
    renderPage()

    expect(await screen.findByText('この接続先が、あなたのflow-officeに接続しようとしています。')).toBeInTheDocument()
    expect(screen.getByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(screen.getByText('Claude')).toBeInTheDocument()
    expect(screen.getByText('検証済み')).toBeInTheDocument()
    expect(screen.getByText(/名乗っている名前は接続先が自己申告したものです/)).toBeInTheDocument()
    expect(screen.getByText('他の社員の勤怠・承認・設定には一切アクセスできません。')).toBeInTheDocument()
    expect(screen.queryByText('attendance:self:read')).not.toBeInTheDocument()
  })

  it('keeps the required scope on and disabled, and lets a verified client select everything', async () => {
    const user = userEvent.setup()
    mockRequest()
    renderPage()

    const required = await screen.findByLabelText(/自分のプロフィールを閲覧する/)
    expect(required).toBeChecked()
    expect(required).toBeDisabled()

    await user.click(screen.getByLabelText('すべて選択'))

    expect(screen.getByLabelText(/自分の勤怠を閲覧する/)).toBeChecked()
    expect(screen.getByLabelText(/自分の打刻/)).toBeChecked()
    expect(screen.getByLabelText(/自分の日次勤怠を編集する/)).toBeChecked()
    expect(required).toBeChecked()

    await user.click(screen.getByLabelText('すべて選択'))
    expect(screen.getByLabelText(/自分の勤怠を閲覧する/)).not.toBeChecked()
    expect(required).toBeChecked()
  })

  it('disables write scopes for an unverified client and 「すべて選択」 only turns on read scopes', async () => {
    const user = userEvent.setup()
    mockRequest({ verified: false })
    renderPage()

    expect(await screen.findByText('未検証')).toBeInTheDocument()
    expect(screen.getByLabelText(/自分の打刻/)).toBeDisabled()
    expect(screen.getByLabelText(/自分の日次勤怠を編集する/)).toBeDisabled()

    await user.click(screen.getByLabelText('すべて選択'))

    expect(screen.getByLabelText(/自分の勤怠を閲覧する/)).toBeChecked()
    expect(screen.getByLabelText(/自分の打刻/)).not.toBeChecked()
    expect(screen.getByLabelText(/自分の日次勤怠を編集する/)).not.toBeChecked()
  })

  it('authorizes with the selected scopes (plus the required one) and navigates to the redirect url', async () => {
    const user = userEvent.setup()
    mockRequest()
    const authorizeSpy = vi
      .spyOn(integrationsApi, 'authorizeMcpLink')
      .mockResolvedValue({ data: { redirect_url: 'https://claude.ai/callback?code=xyz' } })
    renderPage()

    await screen.findByText('検証済み')
    await user.click(screen.getByLabelText(/自分の打刻/))
    await user.click(screen.getByRole('button', { name: '許可する' }))

    await vi.waitFor(() => {
      expect(assign).toHaveBeenCalledWith('https://claude.ai/callback?code=xyz')
    })
    expect(authorizeSpy).toHaveBeenCalledWith({
      request: 'signed.jwt.value',
      scopes: ['profile:self:read', 'attendance:self:clock'],
    })
  })

  it('navigates to the cancel url without calling the authorize API', async () => {
    const user = userEvent.setup()
    mockRequest()
    const authorizeSpy = vi.spyOn(integrationsApi, 'authorizeMcpLink')
    renderPage()

    await screen.findByText('検証済み')
    await user.click(screen.getByRole('button', { name: 'キャンセル' }))

    expect(assign).toHaveBeenCalledWith('https://claude.ai/callback?error=access_denied&nonce=abc')
    expect(authorizeSpy).not.toHaveBeenCalled()
  })

  it('shows a Japanese error when the authorize call fails and does not navigate', async () => {
    const user = userEvent.setup()
    mockRequest()
    vi.spyOn(integrationsApi, 'authorizeMcpLink').mockRejectedValue(new ApiError(422, '許可できない操作が含まれています。'))
    renderPage()

    await screen.findByText('検証済み')
    await user.click(screen.getByRole('button', { name: '許可する' }))

    expect(await screen.findByText('許可できない操作が含まれています。')).toBeInTheDocument()
    expect(assign).not.toHaveBeenCalled()
  })

  it('shows the unverified note with the approved wording and no certify button for a user without mcp_client.trust', async () => {
    mockRequest({ verified: false, can_certify: false })
    renderPage()

    expect(await screen.findByText('未検証')).toBeInTheDocument()
    expect(
      screen.getByText('未検証のアプリは参照のみ使えます。管理者が認定すると、打刻・下書き作成などの更新操作も使えます。'),
    ).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '組織でこのアプリの利用を認める' })).not.toBeInTheDocument()
  })

  it('shows every redirect URI of the client as the primary display', async () => {
    mockRequest({
      redirect_uris: ['https://a.example.com/cb', 'https://b.example.com/cb'],
    })
    renderPage()

    expect(await screen.findByText('https://a.example.com/cb')).toBeInTheDocument()
    expect(screen.getByText('https://b.example.com/cb')).toBeInTheDocument()
  })

  it('shows 認定済みの接続先です and no certify or request actions when the destination is trusted', async () => {
    mockRequest({ verified: true, certified_by_org: false, can_certify: true, is_destination_trusted: true })
    renderPage()

    expect(await screen.findByText('認定済みの接続先です。')).toBeInTheDocument()
    expect(screen.getByText('認定済み')).toBeInTheDocument()
    expect(screen.queryByText(/未検証のアプリは参照のみ使えます/)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '組織でこのアプリの利用を認める' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'このアプリの利用を管理者に依頼する' })).not.toBeInTheDocument()
  })

  it('shows the 認定済み badge when the organization has certified the client', async () => {
    mockRequest({ verified: true, certified_by_org: true })
    renderPage()

    expect(await screen.findByText('認定済み')).toBeInTheDocument()
    expect(screen.queryByText('検証済み')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '組織でこのアプリの利用を認める' })).not.toBeInTheDocument()
  })

  it('lets a certified-by-org client select write scopes and shows no unverified note', async () => {
    const user = userEvent.setup()
    mockRequest({ verified: true, certified_by_org: true })
    renderPage()

    await screen.findByText('認定済み')
    expect(screen.queryByText(/未検証のアプリは参照のみ使えます/)).not.toBeInTheDocument()
    await user.click(screen.getByLabelText('すべて選択'))
    expect(screen.getByLabelText(/自分の打刻/)).toBeChecked()
  })

  it('shows the certify button for an unverified client when can_certify is true', async () => {
    mockRequest({ verified: false, can_certify: true })
    renderPage()

    expect(await screen.findByRole('button', { name: '組織でこのアプリの利用を認める' })).toBeInTheDocument()
  })

  it('confirms with the host, the self-declared name and the all-members warning before certifying', async () => {
    const user = userEvent.setup()
    mockRequest({ verified: false, can_certify: true })
    const certifySpy = vi.spyOn(integrationsApi, 'certifyMcpLink').mockResolvedValue({ data: { client_id: 'c-1', certified: true } })
    renderPage()

    await user.click(await screen.findByRole('button', { name: '組織でこのアプリの利用を認める' }))
    const dialog = screen.getByRole('dialog')

    expect(within(dialog).getByText('組織でこのアプリの利用を認めますか?')).toBeInTheDocument()
    expect(within(dialog).getByText('接続先: claude.ai')).toBeInTheDocument()
    expect(within(dialog).getByText(/接続先が自己申告した名称です/)).toBeInTheDocument()
    expect(within(dialog).getByText('この操作で、全社員がこのアプリの更新操作を許可できるようになります。')).toBeInTheDocument()
    expect(certifySpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '利用を認める' }))

    await vi.waitFor(() => {
      expect(certifySpy).toHaveBeenCalledWith({ request: 'signed.jwt.value' })
    })
    expect(notify.success).toHaveBeenCalledWith('このアプリの利用を組織で認めました', expect.anything())
  })

  it('refetches the request after certifying so the write scopes become selectable', async () => {
    const user = userEvent.setup()
    const showSpy = vi
      .spyOn(integrationsApi, 'getMcpLinkRequest')
      .mockResolvedValueOnce({ data: { ...baseRequest, verified: false, can_certify: true } })
      .mockResolvedValue({ data: { ...baseRequest, verified: true, certified_by_org: true, can_certify: false } })
    vi.spyOn(integrationsApi, 'certifyMcpLink').mockResolvedValue({ data: { client_id: 'c-1', certified: true } })
    renderPage()

    await user.click(await screen.findByRole('button', { name: '組織でこのアプリの利用を認める' }))
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: '利用を認める' }))

    expect(await screen.findByText('認定済み')).toBeInTheDocument()
    expect(showSpy.mock.calls.length).toBeGreaterThanOrEqual(2)
    expect(screen.getByLabelText(/自分の打刻/)).toBeEnabled()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('keeps the dialog open and shows the error when certifying fails', async () => {
    const user = userEvent.setup()
    mockRequest({ verified: false, can_certify: true })
    vi.spyOn(integrationsApi, 'certifyMcpLink').mockRejectedValue(new ApiError(403, '権限がありません。'))
    renderPage()

    await user.click(await screen.findByRole('button', { name: '組織でこのアプリの利用を認める' }))
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: '利用を認める' }))

    expect(await screen.findByText('権限がありません。')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
  })

  describe('依頼(一般社員が管理者に利用の依頼をする)', () => {
    const approver: UserSearchResult = {
      id: 'approver-1',
      name: '承認者花子',
      email: 'hanako@example.com',
      department: null,
      job_title: null,
    }
    const approvers: Paginated<UserSearchResult> = {
      data: [approver],
      meta: { current_page: 1, last_page: 1, total: 1 },
      links: { next: null, prev: null },
    }
    const REQUEST_BUTTON = 'このアプリの利用を管理者に依頼する'

    function mockApproverSearch() {
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approvers)
    }

    async function openRequestDialog(user: ReturnType<typeof userEvent.setup>) {
      await user.click(await screen.findByRole('button', { name: REQUEST_BUTTON }))
      return within(screen.getByRole('dialog'))
    }

    async function pickApprover(user: ReturnType<typeof userEvent.setup>, dialog: ReturnType<typeof within>) {
      await user.click(dialog.getByRole('combobox'))
      await user.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    }

    it('shows the request button for an unverified client the user cannot certify and with no pending request', async () => {
      mockRequest({ verified: false, can_certify: false, certified_by_org: false, pending_trust_request: null })
      renderPage()

      expect(await screen.findByRole('button', { name: REQUEST_BUTTON })).toBeInTheDocument()
      expect(screen.queryByText('依頼中')).not.toBeInTheDocument()
    })

    it('shows 依頼中 and a link to the request detail instead of the request button when a request is pending', async () => {
      mockRequest({ verified: false, pending_trust_request: { workflow_request_id: 'wr-0001' } })
      renderPage()

      expect(await screen.findByText('依頼中')).toBeInTheDocument()
      expect(screen.getByRole('link', { name: '依頼の申請詳細を見る' })).toHaveAttribute('href', '/requests/wr-0001')
      expect(screen.queryByRole('button', { name: REQUEST_BUTTON })).not.toBeInTheDocument()
    })

    it('hides the request button for a user who can certify, and shows the certify button instead', async () => {
      mockRequest({ verified: false, can_certify: true, pending_trust_request: null })
      renderPage()

      expect(await screen.findByRole('button', { name: '組織でこのアプリの利用を認める' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: REQUEST_BUTTON })).not.toBeInTheDocument()
    })

    it('hides the request button for a client the organization has already certified', async () => {
      mockRequest({ verified: true, certified_by_org: true, pending_trust_request: null })
      renderPage()

      expect(await screen.findByText('認定済み')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: REQUEST_BUTTON })).not.toBeInTheDocument()
    })

    it('shows the required-field messages and does not call the API when submitted empty', async () => {
      const user = userEvent.setup()
      mockRequest({ verified: false })
      mockApproverSearch()
      const requestSpy = vi.spyOn(integrationsApi, 'requestMcpLinkCertification')
      renderPage()

      const dialog = await openRequestDialog(user)
      expect(dialog.getByText('アプリの利用を管理者に依頼')).toBeInTheDocument()
      await user.click(dialog.getByRole('button', { name: '依頼する' }))

      expect(dialog.getByText('承認者を選択してください。')).toBeInTheDocument()
      expect(dialog.getByText('利用目的を入力してください。')).toBeInTheDocument()
      expect(requestSpy).not.toHaveBeenCalled()
    })

    it('submits the approver and the trimmed purpose, then refetches the request and shows 依頼中', async () => {
      const user = userEvent.setup()
      const showSpy = vi
        .spyOn(integrationsApi, 'getMcpLinkRequest')
        .mockResolvedValueOnce({ data: { ...baseRequest, verified: false, pending_trust_request: null } })
        .mockResolvedValue({ data: { ...baseRequest, verified: false, pending_trust_request: { workflow_request_id: 'wr-0002' } } })
      mockApproverSearch()
      const requestSpy = vi
        .spyOn(integrationsApi, 'requestMcpLinkCertification')
        .mockResolvedValue({ data: { workflow_request_id: 'wr-0002' } })
      renderPage()

      const dialog = await openRequestDialog(user)
      await pickApprover(user, dialog)
      await user.type(dialog.getByRole('textbox', { name: /利用目的/ }), '  Museで勤怠を下書きしたい  ')
      await user.click(dialog.getByRole('button', { name: '依頼する' }))

      await vi.waitFor(() => {
        expect(requestSpy).toHaveBeenCalledWith({
          request: 'signed.jwt.value',
          approver_user_id: 'approver-1',
          purpose: 'Museで勤怠を下書きしたい',
        })
      })
      expect(notify.success).toHaveBeenCalledWith('管理者に依頼しました', expect.anything())
      expect(await screen.findByText('依頼中')).toBeInTheDocument()
      expect(showSpy.mock.calls.length).toBeGreaterThanOrEqual(2)
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })

    it('limits the approver candidates to users who hold mcp_client.trust', async () => {
      const user = userEvent.setup()
      mockRequest({ verified: false })
      mockApproverSearch()
      renderPage()

      const dialog = await openRequestDialog(user)
      await user.click(dialog.getByRole('combobox'))

      await vi.waitFor(() => {
        expect(usersApi.searchUsers).toHaveBeenCalledWith('', 100, 'mcp_client.trust', undefined, true)
      })
      expect(usersApi.searchUsers).not.toHaveBeenCalledWith('', 100, 'approval.execute', undefined, true)
    })

    it('shows the 422 approver error under the approver field and keeps the dialog open', async () => {
      const user = userEvent.setup()
      mockRequest({ verified: false })
      mockApproverSearch()
      vi.spyOn(integrationsApi, 'requestMcpLinkCertification').mockRejectedValue(
        new ApiError(422, 'The approver user id is invalid.', {
          approver_user_id: ['承認者にはアプリを認定できる社員を指定してください。'],
        }),
      )
      renderPage()

      const dialog = await openRequestDialog(user)
      await pickApprover(user, dialog)
      await user.type(dialog.getByRole('textbox', { name: /利用目的/ }), '勤怠の下書き')
      await user.click(dialog.getByRole('button', { name: '依頼する' }))

      expect(await dialog.findByText('承認者にはアプリを認定できる社員を指定してください。')).toBeInTheDocument()
      expect(screen.getByRole('dialog')).toBeInTheDocument()
      expect(notify.success).not.toHaveBeenCalled()
    })

    it('shows the 422 purpose error under the purpose field', async () => {
      const user = userEvent.setup()
      mockRequest({ verified: false })
      mockApproverSearch()
      vi.spyOn(integrationsApi, 'requestMcpLinkCertification').mockRejectedValue(
        new ApiError(422, 'The purpose is too long.', { purpose: ['利用目的は1000文字以内で入力してください。'] }),
      )
      renderPage()

      const dialog = await openRequestDialog(user)
      await pickApprover(user, dialog)
      await user.type(dialog.getByRole('textbox', { name: /利用目的/ }), '勤怠の下書き')
      await user.click(dialog.getByRole('button', { name: '依頼する' }))

      expect(await dialog.findByText('利用目的は1000文字以内で入力してください。')).toBeInTheDocument()
    })

    it('shows the duplicate-request 422 message in the dialog', async () => {
      const user = userEvent.setup()
      mockRequest({ verified: false })
      mockApproverSearch()
      vi.spyOn(integrationsApi, 'requestMcpLinkCertification').mockRejectedValue(
        new ApiError(422, 'このアプリの利用は、すでに依頼中です。'),
      )
      renderPage()

      const dialog = await openRequestDialog(user)
      await pickApprover(user, dialog)
      await user.type(dialog.getByRole('textbox', { name: /利用目的/ }), '勤怠の下書き')
      await user.click(dialog.getByRole('button', { name: '依頼する' }))

      expect(await dialog.findByText('このアプリの利用は、すでに依頼中です。')).toBeInTheDocument()
      expect(notify.success).not.toHaveBeenCalled()
    })
  })

  it('shows an invalid-request message when the request query is missing', () => {
    const spy = vi.spyOn(integrationsApi, 'getMcpLinkRequest')
    renderPage('/mcp-link')

    expect(screen.getByText(/この許可リクエストは無効か、有効期限が切れています/)).toBeInTheDocument()
    expect(spy).not.toHaveBeenCalled()
  })

  it('shows an invalid-request message when the API answers 422', async () => {
    vi.spyOn(integrationsApi, 'getMcpLinkRequest').mockRejectedValue(new ApiError(422, 'The request is invalid.'))
    renderPage()

    expect(await screen.findByText(/この許可リクエストは無効か、有効期限が切れています/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '許可する' })).not.toBeInTheDocument()
  })

  it('shows the irreversible-approval warning under the decide scope only', async () => {
    mockRequest({
      scopes: [
        { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
        { key: 'approvals:self:read', label: '自分が承認者の申請を閲覧する', required: false, write: false },
        { key: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する', required: false, write: true },
      ],
    })
    renderPage()

    expect(await screen.findByText('承認は取り消せません。この連携から承認すると、申請の処理(休暇の付与消化など)がそのまま進みます。')).toBeInTheDocument()
    expect(screen.getAllByText(/承認は取り消せません/)).toHaveLength(1)
  })

  it('disables the decide scope for an unverified client and keeps the read scope selectable', async () => {
    mockRequest({
      verified: false,
      scopes: [
        { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
        { key: 'approvals:self:read', label: '自分が承認者の申請を閲覧する', required: false, write: false },
        { key: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する', required: false, write: true },
      ],
    })
    renderPage()

    expect(await screen.findByText('未検証')).toBeInTheDocument()
    expect(screen.getByLabelText(/自分が承認者の申請を承認・差戻し・却下する/)).toBeDisabled()
    expect(screen.getByLabelText('自分が承認者の申請を閲覧する')).toBeEnabled()
  })
})
