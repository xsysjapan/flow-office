import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import type { ApplicationIntegration, IntegrationScopeType } from '../../api/types'
import { notify } from '../../lib/notify'
import { IntegrationScopeDialog } from './IntegrationScopeDialog'
import { SELECTABLE_SCOPES } from './integrationScopes'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

/** 個人トークン(更新系を新たに許可できる) */
const personalIntegration: ApplicationIntegration = {
  id: 'integration-3',
  owner_type: 'personal',
  owner_user_id: 'user-1',
  client_type: 'api_client',
  client_name: '自作アプリ',
  purpose: null,
  status: 'active',
  last_used_at: null,
  scopes: ['profile:self:read', 'attendance:self:read'],
  allows_write_scopes: true,
  revoked_reason: null,
  created_at: '2026-07-02T09:00:00+09:00',
}

/** 未検証のMCP連携(更新系は新たに許可できない。打刻は許可済み) */
const unverifiedIntegration: ApplicationIntegration = {
  id: 'integration-1',
  owner_type: 'personal',
  owner_user_id: 'user-1',
  client_type: 'mcp_client',
  client_name: 'Claude Desktop',
  purpose: '月次勤怠の下書き作成',
  status: 'active',
  last_used_at: null,
  scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:clock'],
  allows_write_scopes: false,
  revoked_reason: null,
  created_at: '2026-07-01T09:00:00+09:00',
}

/** 承認権限のある社員が付与できるスコープ(選択肢の全件) */
const ALL_GRANTABLE_SCOPES: IntegrationScopeType[] = SELECTABLE_SCOPES.map((scope) => scope.value)
/** 一般社員が付与できるスコープ(承認系を含まない) */
const GENERAL_GRANTABLE_SCOPES = ALL_GRANTABLE_SCOPES.filter((scope) => !scope.startsWith('approvals:'))

function mountDialog(
  integration: ApplicationIntegration,
  grantable: () => Promise<{ data: IntegrationScopeType[] }> = () => Promise.resolve({ data: ALL_GRANTABLE_SCOPES }),
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  vi.spyOn(integrationsApi, 'fetchGrantableScopes').mockImplementation(grantable)
  const onClose = vi.fn()
  render(
    <QueryClientProvider client={queryClient}>
      <IntegrationScopeDialog integration={integration} onClose={onClose} />
    </QueryClientProvider>,
  )
  return { onClose, dialog: screen.getByRole('dialog') }
}

/** 付与できる操作の取得が終わり、選択肢が出るまで待ってから返す。 */
async function renderDialog(
  integration: ApplicationIntegration,
  grantable?: () => Promise<{ data: IntegrationScopeType[] }>,
) {
  const mounted = mountDialog(integration, grantable)
  await screen.findByText('(必須・外せません)')
  return mounted
}

describe('IntegrationScopeDialog', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
  })

  it('shows the current scopes, fixes the required profile scope and disables 保存 until something changes', async () => {
    await renderDialog(personalIntegration)

    expect(screen.getByText('許可する操作を変更')).toBeInTheDocument()
    expect(screen.getByLabelText('自分の勤怠を閲覧する')).toBeChecked()
    const required = screen.getByLabelText(/自分のプロフィールを閲覧する/)
    expect(required).toBeChecked()
    expect(required).toBeDisabled()
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled()
    expect(screen.getByText('許可する操作を変えると保存できます。')).toBeInTheDocument()
  })

  it('shows the note that the change applies at once and may need a reconnect on the AI app side', async () => {
    await renderDialog(personalIntegration)

    expect(
      screen.getByText('変更はすぐ反映されます。AIアプリ側の表示には再接続が必要な場合があります。'),
    ).toBeInTheDocument()
  })

  it('saves the added scope with the required scope, notifies, refreshes via the hook and closes', async () => {
    const user = userEvent.setup()
    const changeSpy = vi.spyOn(integrationsApi, 'changeIntegrationScopes').mockResolvedValue({
      data: { ...personalIntegration, scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:clock'] },
    })
    const { onClose, dialog } = await renderDialog(personalIntegration)

    await user.click(within(dialog).getByLabelText('自分の打刻を行う'))
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() => expect(onClose).toHaveBeenCalledTimes(1))
    expect(changeSpy).toHaveBeenCalledWith('integration-3', {
      scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:clock'],
    })
    expect(notify.success).toHaveBeenCalledWith('自作アプリの許可する操作を変更しました')
  })

  it('lets a personal token add write scopes', async () => {
    const user = userEvent.setup()
    await renderDialog(personalIntegration)

    const clock = screen.getByLabelText('自分の打刻を行う')
    expect(clock).toBeEnabled()
    await user.click(clock)
    expect(clock).toBeChecked()
    expect(screen.getByRole('button', { name: '保存' })).toBeEnabled()
  })

  it('disables the write scopes that the MCP client cannot newly grant, with the reason', async () => {
    await renderDialog(unverifiedIntegration)

    const draft = screen.getByLabelText(/自分の月次勤怠下書きを作成・編集する/)
    const update = screen.getByLabelText(/自分の日次勤怠を編集する/)
    expect(draft).toBeDisabled()
    expect(draft).not.toBeChecked()
    expect(update).toBeDisabled()
    expect(screen.getAllByText('(未検証のため選べません)')).not.toHaveLength(0)
    // 参照系は選べる
    expect(screen.getByLabelText('自分の休暇(有給・特別休暇・代休)を閲覧する')).toBeEnabled()
  })

  it('lets the owner remove an already granted write scope even when write scopes cannot be granted', async () => {
    const user = userEvent.setup()
    const changeSpy = vi.spyOn(integrationsApi, 'changeIntegrationScopes').mockResolvedValue({
      data: { ...unverifiedIntegration, scopes: ['profile:self:read', 'attendance:self:read'] },
    })
    const { dialog } = await renderDialog(unverifiedIntegration)

    const clock = within(dialog).getByLabelText('自分の打刻を行う')
    expect(clock).toBeEnabled()
    expect(clock).toBeChecked()
    await user.click(clock)
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() => expect(changeSpy).toHaveBeenCalledTimes(1))
    expect(changeSpy).toHaveBeenCalledWith('integration-1', { scopes: ['profile:self:read', 'attendance:self:read'] })
  })

  it('disables 保存 again when the selection returns to the current scopes', async () => {
    const user = userEvent.setup()
    await renderDialog(personalIntegration)

    const read = screen.getByLabelText('自分の勤怠を閲覧する')
    await user.click(read)
    expect(screen.getByRole('button', { name: '保存' })).toBeEnabled()
    await user.click(read)
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled()
  })

  it('shows a 422 error for scopes under the scope list and keeps the dialog open for retry', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'changeIntegrationScopes').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', {
        scopes: ['許可する操作に指定できないものが含まれています。'],
      }),
    )
    const { onClose, dialog } = await renderDialog(personalIntegration)

    await user.click(within(dialog).getByLabelText('自分の打刻を行う'))
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    expect(await within(dialog).findByText('許可する操作に指定できないものが含まれています。')).toBeInTheDocument()
    // 項目エラーだけなので送信全体のエラー(見出し)は出さない
    expect(within(dialog).queryByText('入力内容を確認してください。')).not.toBeInTheDocument()
    expect(onClose).not.toHaveBeenCalled()
    expect(notify.success).not.toHaveBeenCalled()
    // 入力内容は保持される
    expect(within(dialog).getByLabelText('自分の打刻を行う')).toBeChecked()
    expect(within(dialog).getByRole('button', { name: '保存' })).toBeEnabled()
  })

  it('shows a non-field error such as 403 in the dialog', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'changeIntegrationScopes').mockRejectedValue(
      new ApiError(403, '権限がありません。'),
    )
    const { onClose, dialog } = await renderDialog(personalIntegration)

    await user.click(within(dialog).getByLabelText('自分の打刻を行う'))
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    expect(await within(dialog).findByText('権限がありません。')).toBeInTheDocument()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('shows the irreversible-approval warning under the decide scope only', async () => {
    await renderDialog({
      ...personalIntegration,
      scopes: ['profile:self:read', 'attendance:self:read'],
    })

    expect(screen.getAllByText('承認は取り消せません。この連携から承認すると、申請の処理(休暇の付与消化など)がそのまま進みます。')).toHaveLength(1)
    expect(screen.getByLabelText('自分が承認者の申請を承認・差戻し・却下する')).toBeEnabled()
    expect(screen.getByLabelText('自分が承認者の申請を閲覧する')).toBeEnabled()
  })

  it('disables the decide scope for an unverified client, while the read scope stays selectable', async () => {
    await renderDialog(unverifiedIntegration)

    expect(screen.getByLabelText(/自分が承認者の申請を承認・差戻し・却下する/)).toBeDisabled()
    expect(screen.getByLabelText('自分が承認者の申請を閲覧する')).toBeEnabled()
  })

  it('shows only the scopes a general employee can grant, hiding the approval scopes', async () => {
    await renderDialog(personalIntegration, () => Promise.resolve({ data: GENERAL_GRANTABLE_SCOPES }))

    expect(screen.getByLabelText('自分の勤怠を閲覧する')).toBeEnabled()
    expect(screen.queryByLabelText(/自分が承認者の申請を/)).not.toBeInTheDocument()
  })

  it('keeps an already granted scope that is no longer grantable, and lets the owner remove it', async () => {
    const user = userEvent.setup()
    const changeSpy = vi.spyOn(integrationsApi, 'changeIntegrationScopes').mockResolvedValue({
      data: { ...personalIntegration, scopes: ['profile:self:read', 'attendance:self:read'] },
    })
    const { dialog } = await renderDialog(
      { ...personalIntegration, scopes: ['profile:self:read', 'attendance:self:read', 'approvals:self:read'] },
      () => Promise.resolve({ data: GENERAL_GRANTABLE_SCOPES }),
    )

    const approvalsRead = within(dialog).getByLabelText('自分が承認者の申請を閲覧する')
    expect(approvalsRead).toBeChecked()
    expect(approvalsRead).toBeEnabled()
    await user.click(approvalsRead)
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() => expect(changeSpy).toHaveBeenCalledTimes(1))
    expect(changeSpy).toHaveBeenCalledWith('integration-3', { scopes: ['profile:self:read', 'attendance:self:read'] })
  })

  it('shows a loading state, no scope choices and no way to save until the grantable scopes arrive', () => {
    mountDialog(personalIntegration, () => new Promise(() => {}))

    expect(screen.getByText('付与できる操作を読み込み中...')).toBeInTheDocument()
    expect(screen.queryByLabelText('自分の勤怠を閲覧する')).not.toBeInTheDocument()
    expect(screen.queryByText('(必須・外せません)')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled()
  })

  it('shows the error and no scope choices when the grantable scopes fail to load', async () => {
    mountDialog(personalIntegration, () => Promise.reject(new ApiError(500, '付与できる操作の取得に失敗しました。')))

    expect(await screen.findByText('付与できる操作の取得に失敗しました。')).toBeInTheDocument()
    expect(screen.queryByLabelText('自分の勤怠を閲覧する')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled()
  })
})
