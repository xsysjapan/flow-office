import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as authenticationKeysApi from '../../api/authenticationKeys'
import type { AuthenticationKey } from '../../api/types'
import { AuthenticationKeysPanel } from './AuthenticationKeysPanel'
import { notify } from '../../lib/notify'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

// 一覧API(GET /users/{user}/authentication-keys)は削除済みを返さない。無効化済み(disabled)は返すので、画面は「無効」として出す。
const keys: AuthenticationKey[] = [
  {
    id: 'auth-key-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    key_type: 'nfc_uid',
    display_name: '本社ICカード',
    status: 'active',
    valid_from: null,
    valid_until: null,
    registered_by_user_id: '11111111-1111-1111-1111-111111111111',
    registered_at: '2026-07-01T09:00:00+09:00',
    disabled_at: null,
  },
]

const disabledKey: AuthenticationKey = {
  ...keys[0],
  status: 'disabled',
  disabled_at: '2026-12-20T10:00:00+09:00',
}

function renderPanel() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(authenticationKeysApi, 'fetchAuthenticationKeysForUser').mockResolvedValue(keys)

  return render(
    <QueryClientProvider client={queryClient}>
      <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
    </QueryClientProvider>,
  )
}

describe('AuthenticationKeysPanel', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('lists authentication keys with type and status', async () => {
    renderPanel()

    expect(await screen.findByText('本社ICカード')).toBeInTheDocument()
    expect(screen.getByText('有効')).toBeInTheDocument()
    expect(screen.queryByText('無効')).not.toBeInTheDocument()
    expect(screen.queryByText('無効化済み')).not.toBeInTheDocument()
    expect(screen.queryByText('一時停止')).not.toBeInTheDocument()
  })

  it('shows disable and delete buttons for an active key, and no enable button', async () => {
    renderPanel()

    await screen.findByText('本社ICカード')

    expect(screen.getAllByRole('button', { name: '無効化する' })).toHaveLength(1)
    expect(screen.getAllByRole('button', { name: '削除する' })).toHaveLength(1)
    expect(screen.queryByRole('button', { name: '有効化する' })).not.toBeInTheDocument()
  })

  it('shows enable and delete buttons, a 無効 badge, and no disable button for a disabled key', async () => {
    vi.spyOn(authenticationKeysApi, 'fetchAuthenticationKeysForUser').mockResolvedValue([disabledKey])
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={queryClient}>
        <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
      </QueryClientProvider>,
    )

    expect(await screen.findByText('本社ICカード')).toBeInTheDocument()
    expect(screen.getByText('無効')).toBeInTheDocument()
    expect(screen.queryByText('有効')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: '有効化する' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '削除する' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '無効化する' })).not.toBeInTheDocument()
  })

  it('opens the issue form and submits a new key', async () => {
    const user = userEvent.setup()
    const issueSpy = vi.spyOn(authenticationKeysApi, 'issueAuthenticationKey').mockResolvedValue(keys[0])
    renderPanel()

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '新規発行' }))
    await user.type(screen.getByLabelText('表示名'), '来客用QR')
    await user.type(screen.getByLabelText('読み取った値(カードUID・外部認証端末IDなど)'), 'abc123')
    await user.click(screen.getByRole('button', { name: '発行する' }))

    expect(issueSpy).toHaveBeenCalledWith(
      expect.objectContaining({ user_id: '11111111-1111-1111-1111-111111111111', display_name: '来客用QR', raw_key_value: 'abc123' }),
    )
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('認証キー「来客用QR」を発行しました'))
  })

  it('disables an active key after confirmation', async () => {
    const user = userEvent.setup()
    const disableSpy = vi.spyOn(authenticationKeysApi, 'disableAuthenticationKey').mockResolvedValue({
      ...keys[0],
      status: 'disabled',
    })
    renderPanel()

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '無効化する' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '無効化する' }))

    expect(disableSpy).toHaveBeenCalledWith('auth-key-1')
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('認証キー「本社ICカード」を無効化しました'))
  })

  it('keeps a disabled key in the list with the 無効 badge after disabling it, by refetching the list', async () => {
    const user = userEvent.setup()
    const listSpy = vi
      .spyOn(authenticationKeysApi, 'fetchAuthenticationKeysForUser')
      .mockResolvedValueOnce(keys)
      .mockResolvedValue([disabledKey])
    vi.spyOn(authenticationKeysApi, 'disableAuthenticationKey').mockResolvedValue(disabledKey)
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={queryClient}>
        <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
      </QueryClientProvider>,
    )

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '無効化する' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '無効化する' }))

    await vi.waitFor(() => {
      expect(listSpy).toHaveBeenCalledTimes(2)
      expect(screen.getByText('無効')).toBeInTheDocument()
    })
    expect(screen.getByText('本社ICカード')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '有効化する' })).toBeInTheDocument()
  })

  it('enables a disabled key without confirmation and shows the 有効 badge again', async () => {
    const user = userEvent.setup()
    vi.spyOn(authenticationKeysApi, 'fetchAuthenticationKeysForUser')
      .mockResolvedValueOnce([disabledKey])
      .mockResolvedValue(keys)
    const enableSpy = vi.spyOn(authenticationKeysApi, 'enableAuthenticationKey').mockResolvedValue(keys[0])
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={queryClient}>
        <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
      </QueryClientProvider>,
    )

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '有効化する' }))

    expect(enableSpy).toHaveBeenCalledWith('auth-key-1')
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('認証キー「本社ICカード」を有効化しました'))
    await waitFor(() => expect(screen.getByText('有効')).toBeInTheDocument())
    expect(screen.queryByText('無効')).not.toBeInTheDocument()
  })

  it('opens a confirmation dialog before disabling a key', async () => {
    const user = userEvent.setup()
    renderPanel()

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '無効化する' }))

    expect(await screen.findByText('認証キーを無効化しますか?')).toBeInTheDocument()
  })

  it('opens a confirmation dialog before deleting a key and does not delete before confirming', async () => {
    const user = userEvent.setup()
    const deleteSpy = vi.spyOn(authenticationKeysApi, 'deleteAuthenticationKey').mockResolvedValue(undefined)
    renderPanel()

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '削除する' }))

    expect(await screen.findByText('認証キーを削除しますか?')).toBeInTheDocument()
    expect(deleteSpy).not.toHaveBeenCalled()
  })

  it('removes the key from the list after deleting it, by refetching the list', async () => {
    const user = userEvent.setup()
    const second: AuthenticationKey = { ...keys[0], id: 'auth-key-3', display_name: '来客用QR', key_type: 'qr_code' }
    const listSpy = vi
      .spyOn(authenticationKeysApi, 'fetchAuthenticationKeysForUser')
      .mockResolvedValueOnce([keys[0], second])
      .mockResolvedValue([second])
    const deleteSpy = vi.spyOn(authenticationKeysApi, 'deleteAuthenticationKey').mockResolvedValue(undefined)
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={queryClient}>
        <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
      </QueryClientProvider>,
    )

    await screen.findByText('本社ICカード')
    await user.click(screen.getAllByRole('button', { name: '削除する' })[0])
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    expect(deleteSpy).toHaveBeenCalledWith('auth-key-1')
    await vi.waitFor(() => {
      expect(listSpy).toHaveBeenCalledTimes(2)
      expect(screen.queryByText('本社ICカード')).not.toBeInTheDocument()
    })
    expect(screen.getByText('来客用QR')).toBeInTheDocument()
    expect(notify.success).toHaveBeenCalledWith('認証キー「本社ICカード」を削除しました')
  })

  it('shows 422 field errors of the issue form under each field exactly once', async () => {
    const user = userEvent.setup()
    vi.spyOn(authenticationKeysApi, 'issueAuthenticationKey').mockRejectedValueOnce(
      new ApiError(422, '種別エラー。', {
        key_type: ['種別エラー。'],
        display_name: ['表示名エラー。'],
        raw_key_value: ['読み取った値エラー。'],
        user_id: ['未知のエラー。'],
      }),
    )
    renderPanel()

    await screen.findByText('本社ICカード')
    await user.click(screen.getByRole('button', { name: '新規発行' }))
    await user.type(screen.getByLabelText('表示名'), '来客用QR')
    await user.type(screen.getByLabelText('読み取った値(カードUID・外部認証端末IDなど)'), 'abc123')
    await user.click(screen.getByRole('button', { name: '発行する' }))

    for (const message of ['種別エラー。', '表示名エラー。', '読み取った値エラー。', '未知のエラー。']) {
      expect(await screen.findByText(message)).toBeInTheDocument()
    }
    expect(screen.getByText('入力内容を確認してください。')).toBeInTheDocument()
  })
})
