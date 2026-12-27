import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as oauthClientsApi from '../../api/oauthClients'
import { ApiError } from '../../api/client'
import type { OAuthClient, OAuthClientCreated, User } from '../../api/types'
import { adminNavGroups, canAccessAdminItem } from '../../components/AdminLayout/adminNavGroups'
import { notify } from '../../lib/notify'
import { OAuthClientAdminPage } from './OAuthClientAdminPage'
import {
  canEditOAuthClient,
  deleteConfirmDescription,
  hasRemainingError,
  hasSameNameClient,
  parseRedirectUris,
  validateOAuthClientName,
  validateRedirectUris,
} from './oauthClientForm'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const clients: OAuthClient[] = [
  {
    client_id: 'client-public-1',
    name: 'Claude Desktop',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'pre_registered',
    is_certified: true,
    integration_count: 2,
    created_at: '2026-07-01T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: 'client-dcr-2',
    name: '自動登録アプリ',
    redirect_uris: ['http://localhost:3000/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    is_certified: false,
    integration_count: 0,
    created_at: '2026-07-10T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: 'client-orphan-3',
    name: '消えたアプリ',
    redirect_uris: [],
    is_confidential: false,
    token_endpoint_auth_method: null,
    registration_type: 'unknown',
    is_certified: true,
    integration_count: 1,
    created_at: null,
    is_orphan: true,
  },
]

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/admin/oauth-clients']}>
        <OAuthClientAdminPage />
      </MemoryRouter>
    </QueryClientProvider>,
  )
  return queryClient
}

function rowOf(name: string): HTMLElement {
  const row = screen.getByText(name).closest('tr')
  if (!row) throw new Error(`row not found: ${name}`)
  return row
}

async function openRowAction(user: ReturnType<typeof userEvent.setup>, name: string, action: string) {
  await user.click(within(rowOf(name)).getByRole('button', { name: `${name}の操作` }))
  await user.click(await screen.findByRole('menuitem', { name: action }))
}

function spyList(data: OAuthClient[] = clients) {
  return vi.spyOn(oauthClientsApi, 'fetchOAuthClients').mockResolvedValue({ data })
}

function createdResult(overrides: Partial<OAuthClientCreated> = {}): OAuthClientCreated {
  return {
    client_id: 'new-client-id',
    name: 'テストアプリ',
    redirect_uris: ['https://example.com/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'pre_registered',
    is_certified: false,
    integration_count: 0,
    created_at: '2026-12-24T00:00:00+09:00',
    is_orphan: false,
    client_secret: null,
    ...overrides,
  }
}

describe('OAuthClientAdminPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('lists clients with type, registration method, certification link, usage count and redirect URIs', async () => {
    spyList()
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    const row = rowOf('Claude Desktop')
    expect(within(row).getByText('公開(認証なし)')).toBeInTheDocument()
    expect(within(row).getByText('事前登録')).toBeInTheDocument()
    expect(within(row).getByText('認定済み')).toBeInTheDocument()
    expect(within(row).getByText('2')).toBeInTheDocument()
    expect(within(row).getByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(within(row).getByText('client-public-1')).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: '認定アプリの画面へ' })).toHaveAttribute('href', '/admin/ai-connect')
  })

  it('offers edit only for non-DCR, non-orphan clients, and always offers delete in the row menu', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('自動登録アプリ')).getByRole('button', { name: '自動登録アプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: '削除する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '編集' })).not.toBeInTheDocument()
    await user.keyboard('{Escape}')

    expect(within(rowOf('消えたアプリ')).getByText('MCPに存在しません')).toBeInTheDocument()
    // 種別(認証方式が不明)と登録方法(不明)の2か所に「不明」が出る。
    expect(within(rowOf('消えたアプリ')).getAllByText('不明')).toHaveLength(2)
    await user.click(within(rowOf('消えたアプリ')).getByRole('button', { name: '消えたアプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: '削除する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '編集' })).not.toBeInTheDocument()
    await user.keyboard('{Escape}')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '編集' })).toBeInTheDocument()
  })

  it('copies the full client id from the table', async () => {
    spyList()
    const user = userEvent.setup()
    // userEvent.setup() が clipboard を差し替えるため、その後にモックを入れる。
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'コピー' }))

    expect(writeText).toHaveBeenCalledWith('client-public-1')
    expect(await screen.findByText('コピーしました')).toBeInTheDocument()
  })

  it('shows the empty state when no OAuth app is registered', async () => {
    spyList([])
    renderPage()

    expect(await screen.findByText('OAuthアプリはまだありません。')).toBeInTheDocument()
  })

  it('shows the backend message when the MCP server is not available', async () => {
    vi.spyOn(oauthClientsApi, 'fetchOAuthClients').mockRejectedValue(
      new ApiError(422, 'OAuthアプリの管理サーバー(MCP)に接続できませんでした。'),
    )
    renderPage()

    expect(await screen.findByText('OAuthアプリの管理サーバー(MCP)に接続できませんでした。')).toBeInTheDocument()
  })

  it('registers a public client without showing a secret and refreshes the list', async () => {
    const fetchSpy = spyList()
    const createSpy = vi
      .spyOn(oauthClientsApi, 'createOAuthClient')
      .mockResolvedValue(createdResult({ client_id: 'new-client-id' }))
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')
    const listCallsBefore = fetchSpy.mock.calls.length

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'テストアプリ')
    await user.type(
      within(dialog).getByLabelText('redirect URI'),
      'https://example.com/callback{enter}{enter}https://example.com/other',
    )
    await user.click(within(dialog).getByRole('button', { name: '作成' }))

    await waitFor(() => {
      expect(createSpy).toHaveBeenCalledWith({
        name: 'テストアプリ',
        redirect_uris: ['https://example.com/callback', 'https://example.com/other'],
        is_confidential: false,
        is_certified: false,
      })
    })
    expect(await within(dialog).findByText('OAuthアプリを作成しました')).toBeInTheDocument()
    expect(within(dialog).getByText('new-client-id')).toBeInTheDocument()
    expect(within(dialog).queryByText('クライアントシークレット')).not.toBeInTheDocument()
    expect(notify.success).toHaveBeenCalledWith('テストアプリを作成しました')
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(listCallsBefore))
  })

  it('shows the client secret once for a confidential client and discards it on close without caching it', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'createOAuthClient').mockResolvedValue(
      createdResult({
        client_id: 'conf-id',
        is_confidential: true,
        token_endpoint_auth_method: 'client_secret_basic',
        client_secret: 'secret-value-once',
      }),
    )
    const user = userEvent.setup()
    const queryClient = renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), '機密アプリ')
    await user.type(within(dialog).getByLabelText('redirect URI'), 'https://example.com/callback')
    await user.click(within(dialog).getByRole('radio', { name: /機密/ }))
    await user.click(within(dialog).getByRole('button', { name: '作成' }))

    expect(await within(dialog).findByText('secret-value-once')).toBeInTheDocument()
    expect(within(dialog).getByText(/この1回しか表示されません/)).toBeInTheDocument()
    expect(within(dialog).getByText('conf-id')).toBeInTheDocument()

    const cached = JSON.stringify(queryClient.getQueryCache().getAll().map((query) => query.state.data))
    expect(cached).not.toContain('secret-value-once')

    // 右上の×(sr-onlyの「閉じる」)より前にある本文フッターの「閉じる」を押す。
    await user.click(within(dialog).getAllByRole('button', { name: '閉じる' })[0])

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByText('secret-value-once')).not.toBeInTheDocument()
    await waitFor(() => {
      expect(queryClient.getMutationCache().getAll()).toHaveLength(0)
    })
    expect(JSON.stringify(queryClient.getQueryCache().getAll().map((query) => query.state.data))).not.toContain(
      'secret-value-once',
    )
  })

  it('validates name and redirect URI on the client before calling the API', async () => {
    spyList()
    const createSpy = vi.spyOn(oauthClientsApi, 'createOAuthClient')
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '作成' }))

    expect(within(dialog).getByText('名前を入力してください。')).toBeInTheDocument()
    expect(within(dialog).getByText('redirect URIを1件以上入力してください。')).toBeInTheDocument()
    expect(createSpy).not.toHaveBeenCalled()
  })

  it('shows the same-name warning without blocking the registration', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'Claude Desktop')

    expect(within(dialog).getByText('同じ名前のOAuthアプリが既にあります。別のアプリとして作成されます。')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '作成' })).toBeEnabled()
  })

  it('shows a redirect URI error from the backend under the field', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'createOAuthClient').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', {
        'redirect_uris.0': ['redirect URIはhttps、またはlocalhostのURLで指定してください。'],
      }),
    )
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'テスト')
    await user.type(within(dialog).getByLabelText('redirect URI'), 'http://example.com/cb')
    await user.click(within(dialog).getByRole('button', { name: '作成' }))

    expect(
      await within(dialog).findByText('redirect URIはhttps、またはlocalhostのURLで指定してください。'),
    ).toBeInTheDocument()
    expect(within(dialog).queryByText('入力内容を確認してください。')).not.toBeInTheDocument()
  })

  it('shows the backend message when the certification is not permitted', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'createOAuthClient').mockRejectedValue(
      new ApiError(422, 'このアプリを認定するには、認定の権限(mcp_client.trust)が必要です。'),
    )
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '新規作成' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'テスト')
    await user.type(within(dialog).getByLabelText('redirect URI'), 'https://example.com/cb')
    await user.click(within(dialog).getByRole('checkbox', { name: '認定アプリにする' }))
    await user.click(within(dialog).getByRole('button', { name: '作成' }))

    expect(
      await within(dialog).findByText('このアプリを認定するには、認定の権限(mcp_client.trust)が必要です。'),
    ).toBeInTheDocument()
  })

  it('edits the name and redirect URIs only', async () => {
    spyList()
    const updateSpy = vi.spyOn(oauthClientsApi, 'updateOAuthClient').mockResolvedValue(clients[0])
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, 'Claude Desktop', '編集')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('redirect URIを変えても、発行済みのトークンは有効です。新しい認可から新しいURIになります。')).toBeInTheDocument()
    expect(within(dialog).getByLabelText('名前')).toHaveValue('Claude Desktop')
    await user.clear(within(dialog).getByLabelText('名前'))
    await user.type(within(dialog).getByLabelText('名前'), 'Claude Desktop 新')
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() => {
      expect(updateSpy).toHaveBeenCalledWith('client-public-1', {
        name: 'Claude Desktop 新',
        redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
      })
    })
    expect(notify.success).toHaveBeenCalledWith('Claude Desktop 新を保存しました')
  })

  it('asks for confirmation with the connection count before deleting and refreshes the list', async () => {
    const fetchSpy = spyList()
    const deleteSpy = vi.spyOn(oauthClientsApi, 'deleteOAuthClient').mockResolvedValue(undefined)
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')
    const listCallsBefore = fetchSpy.mock.calls.length

    await openRowAction(user, 'Claude Desktop', '削除する')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('OAuthアプリを削除しますか?')).toBeInTheDocument()
    expect(within(dialog).getByText(/このアプリで連携中の2件の連携も全て削除され、元に戻せません。/)).toBeInTheDocument()
    expect(deleteSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteSpy).toHaveBeenCalledWith('client-public-1'))
    expect(notify.success).toHaveBeenCalledWith('Claude Desktopを削除しました')
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(listCallsBefore))
  })

  it('explains that an orphan client is cleaned up when deleted', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, '消えたアプリ', '削除する')
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText(/残っている連携・認定を片付けます。/)).toBeInTheDocument()
  })
})

describe('OAuthClient form helpers', () => {
  it('does not treat a 422 whose errors were all shown under fields as a remaining error', () => {
    expect(hasRemainingError(null)).toBe(false)
    expect(hasRemainingError(new ApiError(422, '入力内容を確認してください。', {}))).toBe(false)
    expect(hasRemainingError(new ApiError(422, '入力内容を確認してください。', { foo: ['x'] }))).toBe(true)
    expect(hasRemainingError(new ApiError(422, 'MCPに接続できませんでした。'))).toBe(true)
  })

  it('parses redirect URIs one per line and drops blank lines', () => {
    expect(parseRedirectUris('  https://a.example/cb \n\n\nhttp://localhost:3000/cb\n')).toEqual([
      'https://a.example/cb',
      'http://localhost:3000/cb',
    ])
    expect(parseRedirectUris('   \n  ')).toEqual([])
  })

  it('requires a non-blank name and at least one redirect URI', () => {
    expect(validateOAuthClientName('  ')).toBe('名前を入力してください。')
    expect(validateOAuthClientName('アプリ')).toBeNull()
    expect(validateRedirectUris('\n')).toBe('redirect URIを1件以上入力してください。')
    expect(validateRedirectUris('https://a.example/cb')).toBeNull()
  })

  it('detects a same name ignoring surrounding spaces', () => {
    expect(hasSameNameClient(' Claude Desktop ', clients)).toBe(true)
    expect(hasSameNameClient('claude desktop', clients)).toBe(false)
    expect(hasSameNameClient('   ', clients)).toBe(false)
  })

  it('allows editing only for non-DCR clients that are not orphans', () => {
    expect(canEditOAuthClient(clients[0])).toBe(true)
    expect(canEditOAuthClient(clients[1])).toBe(false)
    expect(canEditOAuthClient(clients[2])).toBe(false)
  })

  it('describes the deletion result for zero connections, orphans and certified clients', () => {
    expect(deleteConfirmDescription({ ...clients[1], is_certified: true })).toBe(
      '「自動登録アプリ」を削除します。このアプリで連携中の連携はありません。削除すると元に戻せません。認定も解除されます。',
    )
    expect(deleteConfirmDescription(clients[2])).toContain('MCPに存在しないアプリです。')
  })
})

describe('OAuthアプリ管理メニュー', () => {
  const item = adminNavGroups.flatMap((group) => group.items).find((candidate) => candidate.to === '/admin/oauth-clients')

  it('is in the system group and gated by mcp_client.manage with the integration feature', () => {
    expect(item).toBeDefined()
    expect(item?.label).toBe('OAuthアプリ')
    expect(item?.permission).toBe('mcp_client.manage')
    expect(item?.feature).toBe('administration.settings')
    expect(adminNavGroups.find((group) => group.label === 'システム')?.items).toContain(item)
  })

  it('is shown only to users with the permission and the feature', () => {
    if (!item) throw new Error('menu item not found')
    const withPermission = {
      effective_features: ['administration.settings'],
      effective_permissions: ['mcp_client.manage'],
    } as unknown as User
    const withoutPermission = {
      effective_features: ['administration.settings'],
      effective_permissions: ['integration.manage'],
    } as unknown as User

    expect(canAccessAdminItem(withPermission, item)).toBe(true)
    expect(canAccessAdminItem(withoutPermission, item)).toBe(false)
    expect(canAccessAdminItem(null, item)).toBe(false)
  })
})
