import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as integrationsApi from '../../api/integrations'
import type { AdminIntegration, Paginated } from '../../api/types'
import { notify } from '../../lib/notify'
import { IntegrationAdminPage } from './IntegrationAdminPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const integrations: AdminIntegration[] = [
  {
    id: 'integration-1',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'mcp_client',
    client_name: 'Claude Desktop',
    purpose: null,
    status: 'active',
    revoked_reason: null,
    last_used_at: '2026-07-18T00:00:00+09:00',
    scopes: ['attendance:self:read'],
    allows_write_scopes: false,
    created_at: '2026-07-01T00:00:00+09:00',
    owner: { id: 'user-1', name: '田中 花子', employee_number: 'E001' },
  },
  {
    id: 'integration-2',
    owner_type: 'organization',
    owner_user_id: null,
    client_type: 'api_client',
    client_name: '経費連携API',
    purpose: null,
    status: 'disabled',
    revoked_reason: null,
    last_used_at: null,
    scopes: [],
    allows_write_scopes: true,
    created_at: '2026-07-10T00:00:00+09:00',
    owner: null,
  },
]

function page(data: AdminIntegration[]): Paginated<AdminIntegration> {
  return {
    data,
    meta: { current_page: 1, last_page: 1, total: data.length },
    links: { next: null, prev: null },
  }
}

function LocationProbe() {
  const location = useLocation()
  return <div data-testid="location-search">{location.search}</div>
}

function renderPage(initialEntry = '/admin/integrations') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <IntegrationAdminPage />
        <LocationProbe />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

function rowOf(clientName: string): HTMLElement {
  const row = screen.getByText(clientName).closest('tr')
  if (!row) throw new Error(`row not found: ${clientName}`)
  return row
}

describe('IntegrationAdminPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('lists every employee integration with its owner, state, and permitted operations', async () => {
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    expect(screen.getByText('田中 花子')).toBeInTheDocument()
    expect(screen.getByText('E001')).toBeInTheDocument()
    expect(screen.getByText('経費連携API')).toBeInTheDocument()
    expect(screen.getByText('(組織)')).toBeInTheDocument()
    expect(screen.getByText('自分の勤怠を閲覧する')).toBeInTheDocument()
    expect(within(rowOf('Claude Desktop')).getByText('有効')).toBeInTheDocument()
    expect(within(rowOf('経費連携API')).getByText('無効')).toBeInTheDocument()
    expect(within(rowOf('Claude Desktop')).getByText('MCP連携')).toBeInTheDocument()
    expect(within(rowOf('経費連携API')).getByText('APIクライアント')).toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: '削除する' })).toHaveLength(2)
  })

  it('sends the status filter to the API and puts it in the URL', async () => {
    const user = userEvent.setup()
    const fetchSpy = vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.selectOptions(screen.getByLabelText('状態'), '無効')

    expect(await screen.findByTestId('location-search')).toHaveTextContent('status=disabled')
    expect(fetchSpy).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'disabled' }))
  })

  it('sends the client type filter to the API', async () => {
    const user = userEvent.setup()
    const fetchSpy = vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.selectOptions(screen.getByLabelText('種別'), 'ai_application')

    await waitFor(() => {
      expect(fetchSpy).toHaveBeenLastCalledWith(expect.objectContaining({ clientType: 'ai_application' }))
    })
  })

  it('searches by keyword after typing and resets the page', async () => {
    const user = userEvent.setup()
    const fetchSpy = vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    renderPage('/admin/integrations?page=2')

    await screen.findByText('Claude Desktop')
    await user.type(screen.getByLabelText('キーワード'), '田中')

    await waitFor(() => {
      expect(fetchSpy).toHaveBeenLastCalledWith(expect.objectContaining({ q: '田中', page: 1 }))
    })
    expect(screen.getByTestId('location-search')).toHaveTextContent('q=%E7%94%B0%E4%B8%AD')
    expect(screen.getByTestId('location-search').textContent).not.toContain('page=')
  })

  it('reads the page from the URL and requests it', async () => {
    const fetchSpy = vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue({
      ...page(integrations),
      meta: { current_page: 2, last_page: 3, total: 45 },
    })
    renderPage('/admin/integrations?page=2')

    await screen.findByText('Claude Desktop')
    expect(fetchSpy).toHaveBeenCalledWith(expect.objectContaining({ page: 2 }))
    expect(screen.getByText('45件中 2 / 3 ページ')).toBeInTheDocument()
  })

  it('shows the empty message when there are no integrations', async () => {
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page([]))
    renderPage()

    expect(await screen.findByText('連携はありません。')).toBeInTheDocument()
  })

  it('shows the filtered empty message and clears the conditions', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page([]))
    renderPage('/admin/integrations?status=disabled')

    expect(await screen.findByText('条件に一致する連携はありません。')).toBeInTheDocument()
    // フィルターバーと空表示の両方に同じボタンがあるため、どちらを押しても条件は消える
    await user.click(screen.getAllByRole('button', { name: '検索条件をクリア' })[0])

    expect(screen.getByTestId('location-search')).toHaveTextContent(/^$/)
  })

  it('asks for confirmation, deletes the integration, shows the result, and refetches the list', async () => {
    const user = userEvent.setup()
    const deleteSpy = vi.spyOn(integrationsApi, 'deleteAdminIntegration').mockResolvedValue(undefined)
    const fetchSpy = vi
      .spyOn(integrationsApi, 'fetchAdminIntegrations')
      .mockResolvedValueOnce(page(integrations))
      .mockResolvedValue(page([integrations[1]]))
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: '削除する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('連携を削除しますか?')).toBeInTheDocument()
    expect(
      within(dialog).getByText(
        '田中 花子さんの「Claude Desktop」を削除します。削除すると利用者のAPI・AIアプリの接続が切れ、元に戻せません。利用者は新しく連携し直す必要があります。',
      ),
    ).toBeInTheDocument()
    expect(deleteSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    await waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('田中 花子さんの「Claude Desktop」を削除しました')
    })
    expect(deleteSpy).toHaveBeenCalledWith('integration-1')
    await waitFor(() => {
      expect(screen.queryByText('Claude Desktop')).not.toBeInTheDocument()
    })
    expect(fetchSpy.mock.calls.length).toBeGreaterThanOrEqual(2)
  })

  it('describes the organization integration as (組織) in the delete dialog and message', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    const deleteSpy = vi.spyOn(integrationsApi, 'deleteAdminIntegration').mockResolvedValue(undefined)
    renderPage()

    await screen.findByText('経費連携API')
    await user.click(within(rowOf('経費連携API')).getByRole('button', { name: '削除する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/\(組織\)の「経費連携API」を削除します/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    await waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('(組織)の「経費連携API」を削除しました')
    })
    expect(deleteSpy).toHaveBeenCalledWith('integration-2')
  })

  it('keeps the integration when the deletion is cancelled', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    const deleteSpy = vi.spyOn(integrationsApi, 'deleteAdminIntegration').mockResolvedValue(undefined)
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: '削除する' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: 'キャンセル' }))

    expect(deleteSpy).not.toHaveBeenCalled()
    expect(screen.getByText('Claude Desktop')).toBeInTheDocument()
  })

  it('summarizes several permitted operations as the first one plus the rest count, and keeps all in title and screen reader text', async () => {
    const many: AdminIntegration = {
      ...integrations[0],
      id: 'integration-3',
      client_name: '複数操作連携',
      scopes: ['attendance:self:read', 'attendance:self:clock', 'leave:self:read'],
    }
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page([many]))
    renderPage()

    await screen.findByText('複数操作連携')
    const cell = within(rowOf('複数操作連携')).getByText('自分の勤怠を閲覧する ほか2件').closest('td')
    if (!cell) throw new Error('scope cell not found')
    expect(cell).toHaveAttribute(
      'title',
      '自分の勤怠を閲覧する / 自分の打刻を行う / 自分の休暇(有給・特別休暇・代休)を閲覧する',
    )
    expect(within(cell).getByText('自分の勤怠を閲覧する / 自分の打刻を行う / 自分の休暇(有給・特別休暇・代休)を閲覧する')).toHaveClass(
      'sr-only',
    )
    expect(within(cell).getByText('自分の勤怠を閲覧する ほか2件')).toHaveAttribute('aria-hidden', 'true')
  })

  it('shows a single permitted operation as is, without a count or title', async () => {
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page([integrations[0]]))
    renderPage()

    await screen.findByText('Claude Desktop')
    const cell = within(rowOf('Claude Desktop')).getByText('自分の勤怠を閲覧する').closest('td')
    expect(cell).not.toHaveAttribute('title')
    expect(cell).not.toHaveTextContent('ほか')
  })

  it('shows a dash when no operation is permitted', async () => {
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page([integrations[1]]))
    renderPage()

    await screen.findByText('経費連携API')
    const row = rowOf('経費連携API')
    expect(within(row).getAllByRole('cell')[3]).toHaveTextContent(/^-$/)
  })

  it('puts the connected date and the last used date in one cell as two lines', async () => {
    vi.spyOn(integrationsApi, 'fetchAdminIntegrations').mockResolvedValue(page(integrations))
    renderPage()

    await screen.findByText('Claude Desktop')
    const first = rowOf('Claude Desktop')
    const connected = new Date(integrations[0].created_at as string).toLocaleDateString('ja-JP')
    const lastUsed = new Date(integrations[0].last_used_at as string).toLocaleString('ja-JP')
    expect(within(first).getByText(`接続: ${connected}`)).toBeInTheDocument()
    expect(within(first).getByText(`最終利用: ${lastUsed}`)).toBeInTheDocument()

    const second = rowOf('経費連携API')
    expect(within(second).getByText(/^接続: /)).toBeInTheDocument()
    expect(within(second).getByText('最終利用: 未使用')).toBeInTheDocument()
  })
})
