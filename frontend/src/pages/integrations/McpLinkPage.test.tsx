import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import type { McpLinkRequest } from '../../api/types'
import { notify } from '../../lib/notify'
import { McpLinkPage } from './McpLinkPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const baseRequest: McpLinkRequest = {
  client_name: 'Claude',
  verified: true,
  certified_by_org: false,
  can_certify: false,
  redirect_host: 'claude.ai',
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィール情報の閲覧', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠情報の閲覧', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻(出勤・休憩・退勤)', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠の編集', required: false, write: true },
  ],
  cancel_url: 'https://claude.ai/callback?error=access_denied&nonce=abc',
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

    expect(await screen.findByText('「Claude」があなたのflow-officeに接続しようとしています。')).toBeInTheDocument()
    expect(screen.getByText('接続元: claude.ai')).toBeInTheDocument()
    expect(screen.getByText('検証済み')).toBeInTheDocument()
    expect(screen.getByText(/名称は接続先が自己申告したものです/)).toBeInTheDocument()
    expect(screen.getByText('他の社員の勤怠・承認・設定には一切アクセスできません。')).toBeInTheDocument()
    expect(screen.queryByText('attendance:self:read')).not.toBeInTheDocument()
  })

  it('keeps the required scope on and disabled, and lets a verified client select everything', async () => {
    const user = userEvent.setup()
    mockRequest()
    renderPage()

    const required = await screen.findByLabelText(/自分のプロフィール情報の閲覧/)
    expect(required).toBeChecked()
    expect(required).toBeDisabled()

    await user.click(screen.getByLabelText('すべて選択'))

    expect(screen.getByLabelText(/自分の勤怠情報の閲覧/)).toBeChecked()
    expect(screen.getByLabelText(/自分の打刻/)).toBeChecked()
    expect(screen.getByLabelText(/自分の日次勤怠の編集/)).toBeChecked()
    expect(required).toBeChecked()

    await user.click(screen.getByLabelText('すべて選択'))
    expect(screen.getByLabelText(/自分の勤怠情報の閲覧/)).not.toBeChecked()
    expect(required).toBeChecked()
  })

  it('disables write scopes for an unverified client and 「すべて選択」 only turns on read scopes', async () => {
    const user = userEvent.setup()
    mockRequest({ verified: false })
    renderPage()

    expect(await screen.findByText('未検証')).toBeInTheDocument()
    expect(screen.getByLabelText(/自分の打刻/)).toBeDisabled()
    expect(screen.getByLabelText(/自分の日次勤怠の編集/)).toBeDisabled()

    await user.click(screen.getByLabelText('すべて選択'))

    expect(screen.getByLabelText(/自分の勤怠情報の閲覧/)).toBeChecked()
    expect(screen.getByLabelText(/自分の打刻/)).not.toBeChecked()
    expect(screen.getByLabelText(/自分の日次勤怠の編集/)).not.toBeChecked()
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
})
