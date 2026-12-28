import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as oauthClientsApi from '../../api/oauthClients'
import { ApiError } from '../../api/client'
import type { OAuthAutoTrustRule } from '../../api/types'
import { notify } from '../../lib/notify'
import { RULE_NOTICE } from '../../utils/oauthClientState'
import { OAuthAutoTrustRulesSection } from './OAuthAutoTrustRulesSection'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const museRule: OAuthAutoTrustRule = {
  rule_id: 'rule-muse',
  redirect_url: 'https://agent.meta.ai/api/hatch/oauth/callback',
  label: 'Muse',
  initial_trusted: true,
  initial_refresh_token_policy: 'reuse',
  source: 'admin',
  created_by_user_name: '管理者 花子',
  created_at: '2026-12-27T08:10:00+09:00',
  client_count: 12,
  first_client: null,
}

const fooRule: OAuthAutoTrustRule = {
  rule_id: 'rule-foo',
  redirect_url: 'https://foo.example/cb',
  label: 'Foo',
  initial_trusted: false,
  initial_refresh_token_policy: 'rotate',
  source: 'auto',
  created_by_user_name: null,
  created_at: '2026-12-27T09:00:00+09:00',
  client_count: 1,
  first_client: { client_id: 'c-foo', name: 'Fooアプリ', registered_via: 'dcr' },
}

function renderSection(canManage = true) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={queryClient}>
      <OAuthAutoTrustRulesSection canManage={canManage} />
    </QueryClientProvider>,
  )
}

function spyRules(data: OAuthAutoTrustRule[] = [museRule, fooRule]) {
  return vi.spyOn(oauthClientsApi, 'fetchOAuthAutoTrustRules').mockResolvedValue({ data })
}

function rowOf(url: string): HTMLElement {
  const row = screen.getByText(url).closest('tr')
  if (!row) throw new Error(`row not found: ${url}`)
  return row
}

describe('OAuthAutoTrustRulesSection', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('lists the rules with the URL, initial trust, initial refresh key policy, registration and client count, and shows the notice', async () => {
    spyRules()
    renderSection()

    expect(await screen.findByText(museRule.redirect_url)).toBeInTheDocument()
    expect(screen.getByText(RULE_NOTICE)).toBeInTheDocument()
    expect(RULE_NOTICE).toBe(
      'ルールは、OAuth2クライアントが初めて登録されたときだけ使われます。ルールを変えても、すでに登録されたOAuth2クライアントの信頼は変わりません。新しいリダイレクトURLは、未信頼のルールが自動で作られます。',
    )
    expect(within(screen.getByRole('table')).getAllByRole('columnheader').map((header) => header.textContent)).toEqual([
      'リダイレクトURL(完全一致)',
      '初期の信頼',
      '初期の更新方式',
      '登録',
      'クライアント数',
      '操作',
    ])
    const muse = rowOf(museRule.redirect_url)
    expect(within(muse).getByText('信頼済み')).toBeInTheDocument()
    expect(within(muse).getByText('固定')).toBeInTheDocument()
    expect(within(muse).getByText('管理者')).toBeInTheDocument()
    expect(within(muse).getByText('管理者').closest('td')).toHaveAttribute('title', '登録者: 管理者 花子')
    expect(within(muse).getByText('12')).toBeInTheDocument()
    expect(within(muse).getByText('名前: Muse')).toBeInTheDocument()
    const foo = rowOf(fooRule.redirect_url)
    expect(within(foo).getByText('未信頼')).toBeInTheDocument()
    expect(within(foo).getByText('毎回更新')).toBeInTheDocument()
    expect(within(foo).getByText('自動')).toBeInTheDocument()
  })

  it('shows the trigger client with its registration route only for auto rules', async () => {
    const via = (registered_via: 'admin' | 'pre_registered' | 'dcr', n: number): OAuthAutoTrustRule => ({
      ...fooRule,
      rule_id: `r${n}`,
      redirect_url: `https://r${n}.example/cb`,
      first_client: { client_id: `c${n}`, name: `名前${n}`, registered_via },
    })
    spyRules([
      via('admin', 1),
      via('pre_registered', 2),
      via('dcr', 3),
      { ...fooRule, rule_id: 'r4', redirect_url: 'https://r4.example/cb', first_client: null },
      { ...museRule, first_client: { client_id: 'cm', name: '無視される', registered_via: 'admin' } },
    ])
    renderSection()
    await screen.findByText('https://r1.example/cb')

    expect(within(rowOf('https://r1.example/cb')).getByText('きっかけ: 名前1')).toBeInTheDocument()
    expect(within(rowOf('https://r1.example/cb')).getByText('登録経路: 管理者')).toBeInTheDocument()
    expect(within(rowOf('https://r2.example/cb')).getByText('きっかけ: 名前2')).toBeInTheDocument()
    expect(within(rowOf('https://r2.example/cb')).getByText('登録経路: 事前登録')).toBeInTheDocument()
    expect(within(rowOf('https://r3.example/cb')).getByText('きっかけ: 名前3')).toBeInTheDocument()
    expect(within(rowOf('https://r3.example/cb')).getByText('登録経路: 自動(DCR)')).toBeInTheDocument()
    expect(within(rowOf('https://r4.example/cb')).getByText('きっかけ: 不明のクライアント')).toBeInTheDocument()
    expect(within(rowOf('https://r4.example/cb')).queryByText(/登録経路/)).not.toBeInTheDocument()
    expect(within(rowOf(museRule.redirect_url)).queryByText(/きっかけ/)).not.toBeInTheDocument()
  })

  it('copies the redirect URL', async () => {
    spyRules()
    const user = userEvent.setup()
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(within(rowOf(museRule.redirect_url)).getByRole('button', { name: 'コピー' }))

    expect(writeText).toHaveBeenCalledWith(museRule.redirect_url)
  })

  it('shows the empty state with the notice and the add button', async () => {
    spyRules([])
    renderSection()

    expect(await screen.findByText('自動信頼ルールはまだありません。')).toBeInTheDocument()
    expect(screen.getByText(RULE_NOTICE)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'ルールを追加' })).toBeInTheDocument()
  })

  it('shows an error when the list cannot be loaded', async () => {
    vi.spyOn(oauthClientsApi, 'fetchOAuthAutoTrustRules').mockRejectedValue(new ApiError(500, 'サーバーエラーです。'))
    renderSection()

    expect(await screen.findByText('サーバーエラーです。')).toBeInTheDocument()
  })

  it('shows the list read-only without the add button and the row menu when the user cannot manage rules', async () => {
    spyRules()
    renderSection(false)

    expect(await screen.findByText(museRule.redirect_url)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'ルールを追加' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Museの操作' })).not.toBeInTheDocument()
    expect(screen.getByText(/必要な場合は管理者に付与を依頼してください/)).toBeInTheDocument()
  })

  it('adds a rule trusted by default with リフレッシュトークンを固定にする off, and refreshes the list', async () => {
    const fetchSpy = spyRules()
    const createSpy = vi
      .spyOn(oauthClientsApi, 'createOAuthAutoTrustRule')
      .mockResolvedValue({ data: { ...museRule, rule_id: 'rule-new' } })
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)
    const callsBefore = fetchSpy.mock.calls.length

    await user.click(screen.getByRole('button', { name: 'ルールを追加' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('checkbox', { name: '最初から信頼済みにする' })).toBeChecked()
    expect(within(dialog).getByRole('checkbox', { name: 'リフレッシュトークンを固定にする' })).not.toBeChecked()
    expect(within(dialog).queryByText(/リフレッシュトークンが漏れると/)).not.toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'https://new.example/cb')
    await user.type(within(dialog).getByLabelText('名前'), 'New')
    await user.click(within(dialog).getByRole('button', { name: '追加' }))

    await waitFor(() =>
      expect(createSpy).toHaveBeenCalledWith({
        redirect_url: 'https://new.example/cb',
        label: 'New',
        initial_trusted: true,
        initial_refresh_token_policy: 'rotate',
      }),
    )
    expect(notify.success).toHaveBeenCalledWith('自動信頼ルールを追加しました', {
      description: 'すでに登録されたOAuth2クライアントの信頼は変わりません。',
    })
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(callsBefore))
  })

  it('warns when リフレッシュトークンを固定にする is turned on and sends reuse', async () => {
    spyRules()
    const createSpy = vi.spyOn(oauthClientsApi, 'createOAuthAutoTrustRule').mockResolvedValue({ data: museRule })
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(screen.getByRole('button', { name: 'ルールを追加' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('checkbox', { name: 'リフレッシュトークンを固定にする' }))
    expect(within(dialog).getByText(/リフレッシュトークンが漏れると、30日間/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('checkbox', { name: '最初から信頼済みにする' }))
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'https://new.example/cb')
    await user.type(within(dialog).getByLabelText('名前'), 'New')
    await user.click(within(dialog).getByRole('button', { name: '追加' }))

    await waitFor(() =>
      expect(createSpy).toHaveBeenCalledWith(
        expect.objectContaining({ initial_trusted: false, initial_refresh_token_policy: 'reuse' }),
      ),
    )
  })

  it('validates the URL and the name on the client before calling the API', async () => {
    spyRules()
    const createSpy = vi.spyOn(oauthClientsApi, 'createOAuthAutoTrustRule')
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(screen.getByRole('button', { name: 'ルールを追加' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'http://example.com/cb')
    await user.click(within(dialog).getByRole('button', { name: '追加' }))

    expect(within(dialog).getByText(/https:\/\/ で始まるURLを入力してください/)).toBeInTheDocument()
    expect(within(dialog).getByText('名前を入力してください。')).toBeInTheDocument()
    expect(createSpy).not.toHaveBeenCalled()
  })

  it('shows the backend 422 for an existing URL under the field and keeps the dialog open', async () => {
    spyRules()
    vi.spyOn(oauthClientsApi, 'createOAuthAutoTrustRule').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', {
        redirect_url: ['このリダイレクトURLのルールはすでにあります。一覧で初期設定を変えてください。'],
      }),
    )
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(screen.getByRole('button', { name: 'ルールを追加' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), museRule.redirect_url)
    await user.type(within(dialog).getByLabelText('名前'), 'Muse')
    await user.click(within(dialog).getByRole('button', { name: '追加' }))

    expect(
      await within(dialog).findByText('このリダイレクトURLのルールはすでにあります。一覧で初期設定を変えてください。'),
    ).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('changes the initial settings and says it does not affect clients that are already registered', async () => {
    spyRules()
    const updateSpy = vi
      .spyOn(oauthClientsApi, 'updateOAuthAutoTrustRule')
      .mockResolvedValue({ data: { ...fooRule, initial_trusted: true } })
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(fooRule.redirect_url)

    await user.click(within(rowOf(fooRule.redirect_url)).getByRole('button', { name: 'Fooの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '初期設定を変える' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/すでに登録されたOAuth2クライアントの信頼は変わりません。/)).toBeInTheDocument()
    expect(within(dialog).getByRole('checkbox', { name: '最初から信頼済みにする' })).not.toBeChecked()
    await user.click(within(dialog).getByRole('checkbox', { name: '最初から信頼済みにする' }))
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() =>
      expect(updateSpy).toHaveBeenCalledWith('rule-foo', { initial_trusted: true, initial_refresh_token_policy: 'rotate' }),
    )
    expect(notify.success).toHaveBeenCalledWith('初期設定を変えました', {
      description: 'すでに登録されたOAuth2クライアントの信頼は変わりません。',
    })
  })

  it('confirms before deleting a rule and explains that registered clients are not affected', async () => {
    spyRules()
    const deleteSpy = vi.spyOn(oauthClientsApi, 'deleteOAuthAutoTrustRule').mockResolvedValue(undefined)
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(within(rowOf(museRule.redirect_url)).getByRole('button', { name: 'Museの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/すでに登録されたOAuth2クライアントの信頼は変わりません。/)).toBeInTheDocument()
    expect(deleteSpy).not.toHaveBeenCalled()
    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteSpy).toHaveBeenCalledWith('rule-muse'))
    expect(notify.success).toHaveBeenCalledWith('Museのルールを削除しました')
  })

  it('keeps the delete dialog open and shows the error when deleting fails', async () => {
    spyRules()
    vi.spyOn(oauthClientsApi, 'deleteOAuthAutoTrustRule').mockRejectedValue(new ApiError(403, '権限がありません。'))
    const user = userEvent.setup()
    renderSection()
    await screen.findByText(museRule.redirect_url)

    await user.click(within(rowOf(museRule.redirect_url)).getByRole('button', { name: 'Museの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: '削除する' }))

    expect(await screen.findByText('権限がありません。')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
  })
})
