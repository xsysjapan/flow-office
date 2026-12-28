import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as oauthClientsApi from '../../api/oauthClients'
import type { OAuthClientState } from '../../api/types'
import { notify } from '../../lib/notify'
import { RefreshPolicyDialog, TrustOAuthClientDialog, UntrustOAuthClientDialog } from './OAuthClientTrustDialogs'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const state: OAuthClientState = {
  client_id: 'client-1',
  client_name: 'Muse',
  redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
  recorded: true,
  trusted: false,
  trust_basis: 'none',
  rule_snapshots: [],
  blocked: false,
  refresh_token_policy: 'rotate',
  is_confidential: false,
  trusted_changed_by_name: null,
  trusted_changed_at: null,
  blocked_changed_by_name: null,
  blocked_changed_at: null,
  rule_match: null,
}

function renderWith(node: React.ReactNode) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  const invalidate = vi.spyOn(queryClient, 'invalidateQueries')
  render(<QueryClientProvider client={queryClient}>{node}</QueryClientProvider>)
  return invalidate
}

describe('OAuthClientTrustDialogs', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('trust: shows the URL, the self-declared name and the all-users notice, then trusts and refetches the client list and the integrations', async () => {
    const user = userEvent.setup()
    const trustSpy = vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockResolvedValue({ data: { ...state, trusted: true } })
    const onClose = vi.fn()
    const invalidate = renderWith(<TrustOAuthClientDialog state={state} request="signed" onClose={onClose} />)

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('https://agent.meta.ai/api/hatch/oauth/callback')).toBeInTheDocument()
    expect(within(dialog).getByText(/名前: Muse/)).toBeInTheDocument()
    expect(within(dialog).getByText('この設定は、このOAuth2クライアントを使う全員に適用されます。')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '信頼する' }))

    await waitFor(() => expect(trustSpy).toHaveBeenCalledWith('client-1', { request: 'signed' }))
    await waitFor(() => expect(onClose).toHaveBeenCalled())
    const keys = invalidate.mock.calls.map((call) => JSON.stringify(call[0]?.queryKey))
    expect(keys).toContain(JSON.stringify(['oauth-clients']))
    expect(keys).toContain(JSON.stringify(['integrations']))
  })

  it('untrust: explains that existing links remain and sends the request without a body request when none is given', async () => {
    const user = userEvent.setup()
    const untrustSpy = vi.spyOn(oauthClientsApi, 'untrustOAuthClient').mockResolvedValue({ data: state })
    renderWith(<UntrustOAuthClientDialog state={{ ...state, trusted: true }} onClose={vi.fn()} />)

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/すでにある連携は残ります/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '信頼を解除する' }))

    await waitFor(() => expect(untrustSpy).toHaveBeenCalledWith('client-1', {}))
  })

  it('shows the API error in the dialog and keeps it open', async () => {
    const user = userEvent.setup()
    vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockRejectedValue(new ApiError(429, '操作が多すぎます。少し待ってからやり直してください。'))
    const onClose = vi.fn()
    renderWith(<TrustOAuthClientDialog state={state} onClose={onClose} />)

    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: '信頼する' }))

    expect(await screen.findByText('操作が多すぎます。少し待ってからやり直してください。')).toBeInTheDocument()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('refresh policy: closes without calling the API when the value is unchanged', async () => {
    const user = userEvent.setup()
    const spy = vi.spyOn(oauthClientsApi, 'changeOAuthClientRefreshPolicy')
    const onClose = vi.fn()
    renderWith(<RefreshPolicyDialog state={state} onClose={onClose} />)

    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: '変更する' }))

    await waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(spy).not.toHaveBeenCalled()
  })

  it('refresh policy: warns for 固定 and sends the policy with the signed request', async () => {
    const user = userEvent.setup()
    const spy = vi
      .spyOn(oauthClientsApi, 'changeOAuthClientRefreshPolicy')
      .mockResolvedValue({ data: { ...state, refresh_token_policy: 'reuse' } })
    renderWith(<RefreshPolicyDialog state={state} request="signed" onClose={vi.fn()} />)

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).queryByText(/リフレッシュトークンが漏れると/)).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('radio', { name: '固定' }))
    expect(within(dialog).getByText(/リフレッシュトークンが漏れると、30日間/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '変更する' }))

    await waitFor(() => expect(spy).toHaveBeenCalledWith('client-1', { refresh_token_policy: 'reuse', request: 'signed' }))
  })

  it('refresh policy: tells that a confidential client always keeps the key', async () => {
    renderWith(<RefreshPolicyDialog state={{ ...state, is_confidential: true }} onClose={vi.fn()} />)

    expect(await screen.findByText('機密のOAuth2クライアントは、設定にかかわらず常に固定です。')).toBeInTheDocument()
  })
})
