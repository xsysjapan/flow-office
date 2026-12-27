import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { CopyableValue } from '../../components/CopyableValue/CopyableValue'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { Checkbox } from '../../components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '../../components/ui/dropdown-menu'
import { Input } from '../../components/ui/input'
import { RadioGroup, RadioGroupItem } from '../../components/ui/radio-group'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import { Textarea } from '../../components/ui/textarea'
import {
  useCreateOAuthClient,
  useDeleteOAuthClient,
  useOAuthClients,
  useUpdateOAuthClient,
} from '../../hooks/useOAuthClients'
import type { OAuthClient } from '../../api/types'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  NAME_MAX_LENGTH,
  canEditOAuthClient,
  clientTypeLabel,
  deleteConfirmDescription,
  hasRemainingError,
  hasSameNameClient,
  parseRedirectUris,
  registrationTypeLabel,
  validateOAuthClientName,
  validateRedirectUris,
} from './oauthClientForm'

const CREATE_FIELD_KEYS = ['name', 'redirect_uris', 'redirect_uris.*', 'is_confidential', 'is_certified'] as const
const EDIT_FIELD_KEYS = ['name', 'redirect_uris', 'redirect_uris.*'] as const

const COPIED_MESSAGE_MS = 2000

/**
 * 管理者向けのOAuthアプリ(OAuth2クライアント)の保守画面。作成・名前とredirect URIの変更・削除を行う。
 * 認定の判断・解除は「認定アプリ」画面で行う(この画面は認定状態の表示と、そこへのリンクだけ)。
 * 権限(`mcp_client.manage`)の判定はメニューと管理画面のルートガードで行う。
 */
export function OAuthClientAdminPage() {
  const { data, isLoading, error } = useOAuthClients()
  const [isCreateOpen, setIsCreateOpen] = useState(false)
  const [editTarget, setEditTarget] = useState<OAuthClient | null>(null)
  const [deleteTarget, setDeleteTarget] = useState<OAuthClient | null>(null)

  const list = data?.data ?? []
  const createButton = <Button onClick={() => setIsCreateOpen(true)}>新規作成</Button>

  return (
    <div className="space-y-6">
      <PageHeader
        description="AIアプリなどがこの組織のデータへ接続するためのOAuthアプリを作成・変更・削除します。認定の判断は「認定アプリ」画面で行います。"
        actions={createButton}
      />
      <Card>
        {error && !data ? (
          <ErrorMessage error={error} fallback="OAuthアプリの一覧を取得できませんでした。" />
        ) : isLoading ? (
          <LoadingState />
        ) : list.length === 0 ? (
          <EmptyState
            title="OAuthアプリはまだありません。"
            description="「新規作成」からOAuthアプリを作成できます。"
            action={createButton}
          />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="w-48 whitespace-normal">アプリ</TableHead>
                <TableHead className="w-24 whitespace-normal">種別</TableHead>
                <TableHead className="w-24 whitespace-normal">認定</TableHead>
                <TableHead className="w-12 whitespace-normal text-right">連携数</TableHead>
                <TableHead className="w-48 whitespace-normal">redirect URI</TableHead>
                <TableHead className="w-12 whitespace-nowrap">操作</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {list.map((client) => (
                <TableRow key={client.client_id}>
                  <TableCell className="w-48 whitespace-normal">
                    <div className="font-medium text-foreground">{client.name}</div>
                    {client.is_orphan && (
                      <div className="mt-1">
                        <Badge tone="warning">MCPに存在しません</Badge>
                      </div>
                    )}
                    <ClientIdCell clientId={client.client_id} />
                  </TableCell>
                  <TableCell className="w-24 whitespace-normal">
                    <div>{clientTypeLabel(client.token_endpoint_auth_method)}</div>
                    <div className="text-xs text-muted-foreground">{registrationTypeLabel(client.registration_type)}</div>
                  </TableCell>
                  <TableCell className="w-24 whitespace-normal">
                    {client.is_certified ? <Badge tone="success">認定済み</Badge> : <span className="text-muted-foreground">未認定</span>}
                    <div className="mt-1">
                      <Link to="/admin/ai-connect" className="text-xs text-primary underline-offset-4 hover:underline">
                        認定アプリの画面へ
                      </Link>
                    </div>
                  </TableCell>
                  <TableCell className="w-12 text-right tabular-nums">{client.integration_count}</TableCell>
                  <TableCell className="w-48 whitespace-normal">
                    {client.redirect_uris.length === 0 ? (
                      <span className="text-muted-foreground">-</span>
                    ) : (
                      client.redirect_uris.map((uri) => (
                        <div key={uri} className="break-all font-mono text-xs text-muted-foreground">
                          {uri}
                        </div>
                      ))
                    )}
                  </TableCell>
                  <TableCell className="w-12 whitespace-nowrap">
                    <ClientRowMenu
                      client={client}
                      onEdit={() => setEditTarget(client)}
                      onDelete={() => setDeleteTarget(client)}
                    />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      {isCreateOpen && <CreateOAuthClientDialog clients={list} onClose={() => setIsCreateOpen(false)} />}
      {editTarget && (
        <EditOAuthClientDialog key={editTarget.client_id} target={editTarget} onClose={() => setEditTarget(null)} />
      )}
      <DeleteOAuthClientDialog target={deleteTarget} onClose={() => setDeleteTarget(null)} />
    </div>
  )
}

/** 行末の「⋯」メニュー。編集はDCR由来と孤児には出さない。削除は確認ダイアログを開く。 */
function ClientRowMenu({
  client,
  onEdit,
  onDelete,
}: {
  client: OAuthClient
  onEdit: () => void
  onDelete: () => void
}) {
  const [open, setOpen] = useState(false)
  const runAfterClose = (action: () => void) => (event: Event) => {
    event.preventDefault()
    setOpen(false)
    action()
  }

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary" aria-label={`${client.name}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {canEditOAuthClient(client) && <DropdownMenuItem onSelect={runAfterClose(onEdit)}>編集</DropdownMenuItem>}
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onDelete)}>
          削除する
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** クライアントIDを省略せず等幅で折り返して表示し、コピーできるようにする(アプリの列の中で使う小さな部品)。 */
function ClientIdCell({ clientId }: { clientId: string }) {
  const [status, setStatus] = useState<'idle' | 'copied' | 'failed'>('idle')

  useEffect(() => {
    if (status === 'idle') return
    const timer = setTimeout(() => setStatus('idle'), COPIED_MESSAGE_MS)
    return () => clearTimeout(timer)
  }, [status])

  async function handleCopy() {
    try {
      await navigator.clipboard.writeText(clientId)
      setStatus('copied')
    } catch {
      setStatus('failed')
    }
  }

  return (
    <div className="mt-1 flex flex-col items-start gap-1">
      <code className="break-all font-mono text-xs text-muted-foreground">{clientId}</code>
      <Button size="sm" variant="secondary" onClick={handleCopy}>
        コピー
      </Button>
      <span aria-live="polite" className="text-xs text-muted-foreground">
        {status === 'copied' && 'コピーしました'}
        {status === 'failed' && 'コピーできませんでした'}
      </span>
    </div>
  )
}

/**
 * 作成ダイアログ。作成の成功後は同じダイアログで client_id(機密のみ client_secret)を表示する。
 * シークレットは mutation の戻り値としてこのダイアログの状態にだけ持ち、閉じると破棄する(キャッシュに残さない)。
 */
function CreateOAuthClientDialog({ clients, onClose }: { clients: OAuthClient[]; onClose: () => void }) {
  const [name, setName] = useState('')
  const [redirectText, setRedirectText] = useState('')
  const [clientType, setClientType] = useState<'public' | 'confidential'>('public')
  const [isCertified, setIsCertified] = useState(false)
  const [submitted, setSubmitted] = useState(false)
  const createOAuthClient = useCreateOAuthClient()
  const created = createOAuthClient.data

  const nameError = submitted ? validateOAuthClientName(name) : null
  const redirectClientError = submitted ? validateRedirectUris(redirectText) : null
  const { of: fieldOf, ofAny, rest } = fieldErrors(createOAuthClient.error, CREATE_FIELD_KEYS)
  const redirectServerError = ofAny('redirect_uris').join(' ') || undefined
  const sameName = hasSameNameClient(name, clients)

  function submit() {
    setSubmitted(true)
    if (validateOAuthClientName(name) !== null || validateRedirectUris(redirectText) !== null) return
    const trimmedName = name.trim()
    createOAuthClient.mutate(
      {
        name: trimmedName,
        redirect_uris: parseRedirectUris(redirectText),
        is_confidential: clientType === 'confidential',
        is_certified: isCertified,
      },
      {
        onSuccess: () => {
          notify.success(`${trimmedName}を作成しました`)
        },
      },
    )
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{created ? 'OAuthアプリを作成しました' : 'OAuthアプリを作成'}</DialogTitle>
          <DialogDescription>
            {created
              ? 'この画面を閉じると、表示しているクライアントIDとシークレットは再び確認できません。'
              : 'AIアプリなどがこの組織のデータへ接続するためのOAuthアプリを作成します。'}
          </DialogDescription>
        </DialogHeader>

        {created ? (
          <div>
            <CopyableValue label="クライアントID" value={created.client_id} />
            {created.client_secret !== null && (
              <div className="mt-4">
                <p className="mb-2 text-sm font-medium text-foreground">
                  シークレットはこの1回しか表示されません。コピーして安全な場所に保管してください。
                </p>
                <CopyableValue label="クライアントシークレット" value={created.client_secret} />
              </div>
            )}
          </div>
        ) : (
          <div>
            <FormField
              label="名前"
              htmlFor="oauth-client-name"
              required
              error={nameError ?? fieldOf('name')}
              description={sameName ? '同じ名前のOAuthアプリが既にあります。別のアプリとして作成されます。' : undefined}
            >
              <Input
                id="oauth-client-name"
                value={name}
                maxLength={NAME_MAX_LENGTH}
                onChange={(event) => setName(event.target.value)}
              />
            </FormField>

            <FormField
              label="redirect URI"
              htmlFor="oauth-client-redirect-uris"
              required
              description="1行に1件ずつ入力します(1〜10件)。https://のURLを入力します。ローカル開発用に http://localhost・http://127.0.0.1 も使えます。"
              error={redirectClientError ?? redirectServerError}
            >
              <Textarea
                id="oauth-client-redirect-uris"
                rows={3}
                value={redirectText}
                onChange={(event) => setRedirectText(event.target.value)}
              />
            </FormField>

            <FormField label="種別" htmlFor="oauth-client-type" description="作成後は変更できません。">
              <RadioGroup
                id="oauth-client-type"
                value={clientType}
                onValueChange={(value) => setClientType(value as 'public' | 'confidential')}
                className="flex flex-col gap-2"
              >
                <label className="flex items-start gap-2 text-sm text-foreground">
                  <RadioGroupItem value="public" className="mt-1" />
                  <span>
                    公開(既定)
                    <span className="block text-xs text-muted-foreground">
                      PKCEを使います。シークレットはありません。
                    </span>
                  </span>
                </label>
                <label className="flex items-start gap-2 text-sm text-foreground">
                  <RadioGroupItem value="confidential" className="mt-1" />
                  <span>
                    機密
                    <span className="block text-xs text-muted-foreground">
                      シークレットを持ちます。シークレットは作成直後の1回だけ表示されます。
                    </span>
                  </span>
                </label>
              </RadioGroup>
            </FormField>

            <div className="mb-4">
              <label className="flex items-start gap-2 text-sm text-foreground">
                <Checkbox
                  id="oauth-client-certified"
                  className="mt-0.5"
                  checked={isCertified}
                  onCheckedChange={(checked) => setIsCertified(checked === true)}
                />
                認定アプリにする
              </label>
              <p className="mt-1 text-xs text-muted-foreground">
                組織として利用を認めます。認定されたアプリは、社員が許可画面で更新操作も選べます。
              </p>
              {fieldOf('is_certified') && (
                <p className="mt-1 text-xs text-destructive">{fieldOf('is_certified')}</p>
              )}
            </div>

            {hasRemainingError(rest) && <ErrorMessage error={rest} />}
          </div>
        )}

        <DialogFooter>
          {created ? (
            <Button onClick={onClose}>閉じる</Button>
          ) : (
            <>
              <Button variant="secondary" onClick={onClose}>
                キャンセル
              </Button>
              <Button isLoading={createOAuthClient.isPending} onClick={submit}>
                作成
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** 編集ダイアログ(名前・redirect URI)。種別とシークレットは変更できない。 */
function EditOAuthClientDialog({ target, onClose }: { target: OAuthClient; onClose: () => void }) {
  const [name, setName] = useState(target.name)
  const [redirectText, setRedirectText] = useState(target.redirect_uris.join('\n'))
  const [submitted, setSubmitted] = useState(false)
  const updateOAuthClient = useUpdateOAuthClient()

  const nameError = submitted ? validateOAuthClientName(name) : null
  const redirectClientError = submitted ? validateRedirectUris(redirectText) : null
  const { of: fieldOf, ofAny, rest } = fieldErrors(updateOAuthClient.error, EDIT_FIELD_KEYS)
  const redirectServerError = ofAny('redirect_uris').join(' ') || undefined

  function submit() {
    setSubmitted(true)
    if (validateOAuthClientName(name) !== null || validateRedirectUris(redirectText) !== null) return
    const trimmedName = name.trim()
    updateOAuthClient.mutate(
      {
        clientId: target.client_id,
        input: { name: trimmedName, redirect_uris: parseRedirectUris(redirectText) },
      },
      {
        onSuccess: () => {
          notify.success(`${trimmedName}を保存しました`)
          onClose()
        },
      },
    )
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>OAuthアプリを編集</DialogTitle>
          <DialogDescription>名前とredirect URIを変更します。種別・シークレットは変更できません。</DialogDescription>
        </DialogHeader>

        <div>
          <FormField label="名前" htmlFor="oauth-client-edit-name" required error={nameError ?? fieldOf('name')}>
            <Input
              id="oauth-client-edit-name"
              value={name}
              maxLength={NAME_MAX_LENGTH}
              onChange={(event) => setName(event.target.value)}
            />
          </FormField>

          <FormField
            label="redirect URI"
            htmlFor="oauth-client-edit-redirect-uris"
            required
            description="redirect URIを変えても、発行済みのトークンは有効です。新しい認可から新しいURIになります。"
            error={redirectClientError ?? redirectServerError}
          >
            <Textarea
              id="oauth-client-edit-redirect-uris"
              rows={3}
              value={redirectText}
              onChange={(event) => setRedirectText(event.target.value)}
            />
          </FormField>

          {hasRemainingError(rest) && <ErrorMessage error={rest} />}
        </div>

        <DialogFooter>
          <Button variant="secondary" onClick={onClose}>
            キャンセル
          </Button>
          <Button isLoading={updateOAuthClient.isPending} onClick={submit}>
            保存
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** 削除の確認。連携・認定も消えることと元に戻せないことを本文に書く。 */
function DeleteOAuthClientDialog({ target, onClose }: { target: OAuthClient | null; onClose: () => void }) {
  const deleteOAuthClient = useDeleteOAuthClient()

  const close = () => {
    deleteOAuthClient.reset()
    onClose()
  }

  return (
    <ConfirmActionDialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open) close()
      }}
      title="OAuthアプリを削除しますか?"
      description={target ? deleteConfirmDescription(target) : ''}
      confirmLabel="削除する"
      isPending={deleteOAuthClient.isPending}
      error={deleteOAuthClient.error}
      onConfirm={() => {
        if (!target) return
        const name = target.name
        deleteOAuthClient.mutate(target.client_id, {
          onSuccess: () => {
            notify.success(`${name}を削除しました`)
            close()
          },
        })
      }}
    />
  )
}
