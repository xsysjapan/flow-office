import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import * as oauthClientsApi from '../../api/oauthClients'
import type { McpLinkRequest, OAuthClientState } from '../../api/types'
import { notify } from '../../lib/notify'
import { McpLinkPage } from './McpLinkPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

function clientState(overrides: Partial<OAuthClientState> = {}): OAuthClientState {
  return {
    client_id: 'client-claude',
    client_name: 'Claude',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    recorded: true,
    trusted: true,
    trust_basis: 'pre_registered',
    rule_snapshots: [],
    blocked: false,
    refresh_token_policy: 'rotate',
    is_confidential: false,
    trusted_changed_by_name: null,
    trusted_changed_at: null,
    blocked_changed_by_name: null,
    blocked_changed_at: null,
    rule_match: null,
    ...overrides,
  }
}

const baseRequest: McpLinkRequest = {
  client_name: 'Claude',
  redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
  client_state: clientState(),
  is_client_trusted: true,
  is_client_blocked: false,
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠を閲覧する', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻を行う', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠を編集する', required: false, write: true },
  ],
  cancel_url: 'https://claude.ai/callback?error=access_denied&nonce=abc',
}

/** 未信頼のOAuth2クライアントの許可リクエスト。 */
const untrustedRequest: Partial<McpLinkRequest> = {
  client_name: 'Unknown AI',
  client_state: clientState({ client_name: 'Unknown AI', trusted: false, trust_basis: 'none' }),
  is_client_trusted: false,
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
  return vi.spyOn(integrationsApi, 'getMcpLinkRequest').mockResolvedValue({ data: { ...baseRequest, ...overrides } })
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

  it('shows the redirect URL as the main value, the self-declared name as a secondary line and the trust state', async () => {
    mockRequest()
    renderPage()

    expect(await screen.findByText('このOAuth2クライアントが、あなたのflow-officeに接続しようとしています。')).toBeInTheDocument()
    expect(screen.getByText('リダイレクトURL')).toBeInTheDocument()
    expect(screen.getByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(screen.getByText('名乗っている名前:')).toBeInTheDocument()
    expect(screen.getByText('Claude')).toBeInTheDocument()
    expect(screen.getByText('信頼済み')).toBeInTheDocument()
    expect(screen.getByText('信頼の根拠: 事前登録')).toBeInTheDocument()
    expect(screen.getByText(/名乗っている名前はOAuth2クライアントが自己申告したものです/)).toBeInTheDocument()
    expect(screen.getByText('他の社員の勤怠・承認・設定には一切アクセスできません。')).toBeInTheDocument()
    expect(screen.queryByText('attendance:self:read')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'このOAuth2クライアントを信頼する' })).not.toBeInTheDocument()
  })

  it('shows every redirect URL when the client registered several', async () => {
    mockRequest({ redirect_uris: ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'] })
    renderPage()

    expect(await screen.findByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(screen.getByText('https://claude.com/api/mcp/auth_callback')).toBeInTheDocument()
  })

  it('shows the rule label as the basis when the client was trusted by an auto-trust rule, with the date', async () => {
    mockRequest({
      client_state: clientState({
        trust_basis: 'rule',
        rule_snapshots: [{ redirect_url: 'https://claude.ai/api/mcp/auth_callback', label: 'Muse' }],
        trusted_changed_at: '2026-12-27T08:10:00+09:00',
      }),
    })
    renderPage()

    expect(await screen.findByText(/信頼の根拠: 自動信頼ルール「Muse」\(\d+\/\d+ \d+:\d{2}\)/)).toBeInTheDocument()
  })

  it('shows who trusted it and when for a manual trust', async () => {
    mockRequest({
      client_state: clientState({
        trust_basis: 'manual',
        trusted_changed_by_name: '山田 太郎',
        trusted_changed_at: '2026-12-27T08:10:00+09:00',
      }),
    })
    renderPage()

    expect(await screen.findByText(/信頼の根拠: 手動の操作\(山田 太郎・/)).toBeInTheDocument()
  })

  it('explains that an unrecorded client matching an auto-trust rule is treated as trusted', async () => {
    mockRequest({ client_state: clientState({ recorded: false, trust_basis: null }) })
    renderPage()

    expect(await screen.findByText('自動信頼ルールに一致しているため、信頼済みとして扱われます。')).toBeInTheDocument()
  })

  it('keeps the required scope on and disabled, and lets a trusted client select everything', async () => {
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

  it('disables write scopes for an untrusted client, shows the trust button, and 「すべて選択」 only turns on read scopes', async () => {
    const user = userEvent.setup()
    mockRequest(untrustedRequest)
    renderPage()

    expect(await screen.findByText('未信頼')).toBeInTheDocument()
    expect(screen.getByText(/未信頼のOAuth2クライアントは参照のみ使えます/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'このOAuth2クライアントを信頼する' })).toBeInTheDocument()
    expect(screen.getByLabelText(/自分の打刻/)).toBeDisabled()
    expect(screen.getByLabelText(/自分の日次勤怠を編集する/)).toBeDisabled()
    expect(screen.getAllByText('(未信頼のため選べません)')).toHaveLength(2)

    await user.click(screen.getByLabelText('すべて選択'))

    expect(screen.getByLabelText(/自分の勤怠を閲覧する/)).toBeChecked()
    expect(screen.getByLabelText(/自分の打刻/)).not.toBeChecked()
    expect(screen.getByLabelText(/自分の日次勤怠を編集する/)).not.toBeChecked()
  })

  it('does not show the retired certification request, organization approval or certify actions', async () => {
    mockRequest(untrustedRequest)
    renderPage()
    await screen.findByText('未信頼')

    expect(screen.queryByRole('button', { name: /管理者に依頼/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /組織でこのアプリの利用を認める/ })).not.toBeInTheDocument()
    expect(document.body.textContent).not.toMatch(/認定|検証済み|接続先/)
  })

  it('authorizes with the selected scopes (plus the required one) and navigates to the redirect url', async () => {
    const user = userEvent.setup()
    mockRequest()
    const authorizeSpy = vi
      .spyOn(integrationsApi, 'authorizeMcpLink')
      .mockResolvedValue({ data: { redirect_url: 'https://claude.ai/callback?code=xyz' } })
    renderPage()

    await screen.findByText('信頼済み')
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

    await screen.findByText('信頼済み')
    await user.click(screen.getByRole('button', { name: 'キャンセル' }))

    expect(assign).toHaveBeenCalledWith('https://claude.ai/callback?error=access_denied&nonce=abc')
    expect(authorizeSpy).not.toHaveBeenCalled()
  })

  it('shows a Japanese error when the authorize call fails and does not navigate', async () => {
    const user = userEvent.setup()
    mockRequest()
    vi.spyOn(integrationsApi, 'authorizeMcpLink').mockRejectedValue(new ApiError(422, '許可できない操作が含まれています。'))
    renderPage()

    await screen.findByText('信頼済み')
    await user.click(screen.getByRole('button', { name: '許可する' }))

    expect(await screen.findByText('許可できない操作が含まれています。')).toBeInTheDocument()
    expect(assign).not.toHaveBeenCalled()
  })

  it('confirms with the redirect URL, the self-declared name and the all-members notice before trusting, sending the signed request', async () => {
    const user = userEvent.setup()
    mockRequest(untrustedRequest)
    const trustSpy = vi
      .spyOn(oauthClientsApi, 'trustOAuthClient')
      .mockResolvedValue({ data: clientState({ trusted: true, trust_basis: 'manual' }) })
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'このOAuth2クライアントを信頼する' }))
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText('このOAuth2クライアントを信頼しますか?')).toBeInTheDocument()
    expect(within(dialog).getByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(within(dialog).getByText(/名前: Unknown AI/)).toBeInTheDocument()
    expect(within(dialog).getByText('この設定は、このOAuth2クライアントを使う全員に適用されます。')).toBeInTheDocument()
    expect(trustSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '信頼する' }))

    await waitFor(() => expect(trustSpy).toHaveBeenCalledWith('client-claude', { request: 'signed.jwt.value' }))
    expect(notify.success).toHaveBeenCalledWith('OAuth2クライアントを信頼しました', {
      description: '更新操作も選べるようになりました。',
    })
  })

  it('refetches the request after trusting so the write scopes become selectable', async () => {
    const user = userEvent.setup()
    const spy = vi
      .spyOn(integrationsApi, 'getMcpLinkRequest')
      .mockResolvedValueOnce({ data: { ...baseRequest, ...untrustedRequest } })
      .mockResolvedValue({ data: baseRequest })
    vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockResolvedValue({ data: clientState() })
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'このOAuth2クライアントを信頼する' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: '信頼する' }))

    await waitFor(() => expect(screen.getByLabelText(/自分の打刻/)).toBeEnabled())
    expect(spy).toHaveBeenCalledTimes(2)
    expect(screen.queryByRole('button', { name: 'このOAuth2クライアントを信頼する' })).not.toBeInTheDocument()
  })

  it('keeps the dialog open and shows the error when trusting fails', async () => {
    const user = userEvent.setup()
    mockRequest(untrustedRequest)
    vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockRejectedValue(new ApiError(404, 'このOAuth2クライアントが見つかりません。'))
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'このOAuth2クライアントを信頼する' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: '信頼する' }))

    expect(await screen.findByText('このOAuth2クライアントが見つかりません。')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('does not trust when the dialog is cancelled', async () => {
    const user = userEvent.setup()
    mockRequest(untrustedRequest)
    const trustSpy = vi.spyOn(oauthClientsApi, 'trustOAuthClient')
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'このOAuth2クライアントを信頼する' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'キャンセル' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(trustSpy).not.toHaveBeenCalled()
  })

  it('blocks the authorization for a blocked client: shows the message and no 許可する button, scopes or trust button', async () => {
    mockRequest({
      client_state: clientState({ blocked: true }),
      is_client_blocked: true,
      is_client_trusted: false,
    })
    renderPage()

    expect(await screen.findByText('このOAuth2クライアントはブロックされています。管理者に連絡してください。')).toBeInTheDocument()
    expect(screen.getByText('ブロック中')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '許可する' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'このOAuth2クライアントを信頼する' })).not.toBeInTheDocument()
    expect(screen.queryByText('許可する操作')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'キャンセル' })).toBeInTheDocument()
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

  it('disables the decide scope for an untrusted client and keeps the read scope selectable', async () => {
    mockRequest({
      ...untrustedRequest,
      scopes: [
        { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
        { key: 'approvals:self:read', label: '自分が承認者の申請を閲覧する', required: false, write: false },
        { key: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する', required: false, write: true },
      ],
    })
    renderPage()

    expect(await screen.findByText('未信頼')).toBeInTheDocument()
    expect(screen.getByLabelText(/自分が承認者の申請を承認・差戻し・却下する/)).toBeDisabled()
    expect(screen.getByLabelText('自分が承認者の申請を閲覧する')).toBeEnabled()
  })
})
