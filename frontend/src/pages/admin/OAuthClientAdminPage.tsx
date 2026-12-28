import { useEffect, useState } from 'react'
import { Copy } from 'lucide-react'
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
import {
  RefreshPolicyDialog,
  TrustOAuthClientDialog,
  UntrustOAuthClientDialog,
} from '../../components/OAuthClientTrustDialogs/OAuthClientTrustDialogs'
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
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../components/ui/tabs'
import { Textarea } from '../../components/ui/textarea'
import { useAuth } from '../../auth/useAuth'
import {
  useBlockOAuthClient,
  useCreateOAuthClient,
  useDeleteOAuthClient,
  useOAuthClients,
  useUnblockOAuthClient,
  useUpdateOAuthClient,
} from '../../hooks/useOAuthClients'
import type { OAuthClient } from '../../api/types'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  BLOCK_CONFIRM_DESCRIPTION,
  BLOCK_LIMIT_NOTE,
  isReusePolicy,
  refreshPolicyLabel,
  trustBasisLine,
  trustLabel,
  unconnectedRuleMatchLabel,
} from '../../utils/oauthClientState'
import { OAuthAutoTrustRulesSection } from './OAuthAutoTrustRulesSection'
import {
  NAME_MAX_LENGTH,
  canEditOAuthClient,
  clientTypeLabel,
  deleteConfirmDescription,
  hasRemainingError,
  hasSameNameClient,
  parseRedirectUris,
  registrationLabel,
  validateOAuthClientName,
  validateRedirectUris,
} from './oauthClientForm'

const CREATE_FIELD_KEYS = ['name', 'redirect_uris', 'redirect_uris.*', 'is_confidential', 'is_trusted'] as const
const EDIT_FIELD_KEYS = ['name', 'redirect_uris', 'redirect_uris.*'] as const

const COPIED_MESSAGE_MS = 2000

/** 管理者がブロック・ルールを操作できる権限。キーは変えず、表示名は「自動信頼ルールとブロックの管理」。 */
const TRUST_PERMISSION = 'oauth_client.trust'

type ClientAction = 'trust' | 'untrust' | 'block' | 'unblock' | 'policy'

/**
 * 管理者向けのOAuth2クライアントの管理画面。2つのタブ: [OAuth2クライアント] [自動信頼ルール]。
 * OAuth2クライアントのタブでは、信頼・ブロック・リフレッシュトークンの更新方式の変更と、登録・編集・削除を行う。
 * ブロックと自動信頼ルールの操作は`oauth_client.trust`を持つ人にだけ出す(`oauth_client.manage`だけの人は閲覧のみ)。
 * 画面そのものの権限(`oauth_client.manage`)の判定はメニューと管理画面のルートガードで行う。
 */
export function OAuthClientAdminPage() {
  const { user } = useAuth()
  const canTrust = user?.effective_permissions?.includes(TRUST_PERMISSION) ?? false

  return (
    <div className="space-y-6">
      <Tabs defaultValue="clients" className="space-y-0">
        <PageHeader description="AIアプリなどが接続するOAuth2クライアントの信頼・ブロックを管理します。ブロックは client_id ごとに効くため、新しい client_id を作るアプリは自動信頼ルールで止めます。" />
        <TabsList className="mt-6">
          <TabsTrigger value="clients">OAuth2クライアント</TabsTrigger>
          <TabsTrigger value="rules">自動信頼ルール</TabsTrigger>
        </TabsList>
        <TabsContent value="clients">
          <OAuthClientsSection canTrust={canTrust} />
        </TabsContent>
        <TabsContent value="rules">
          <OAuthAutoTrustRulesSection canManage={canTrust} />
        </TabsContent>
      </Tabs>
    </div>
  )
}

/** 「OAuth2クライアント」タブ。 */
function OAuthClientsSection({ canTrust }: { canTrust: boolean }) {
  const { data, isLoading, error } = useOAuthClients()
  const [isCreateOpen, setIsCreateOpen] = useState(false)
  const [editTarget, setEditTarget] = useState<OAuthClient | null>(null)
  const [deleteTarget, setDeleteTarget] = useState<OAuthClient | null>(null)
  const [stateAction, setStateAction] = useState<{ action: ClientAction; client: OAuthClient } | null>(null)

  const list = data?.data ?? []
  const createButton = <Button onClick={() => setIsCreateOpen(true)}>登録</Button>
  const closeStateAction = () => setStateAction(null)

  return (
    <>
      <Card
        title="OAuth2クライアント"
        actions={list.length > 0 ? createButton : undefined}
      >
        {error && !data ? (
          <ErrorMessage error={error} fallback="OAuth2クライアントの一覧を取得できませんでした。" />
        ) : isLoading ? (
          <LoadingState />
        ) : list.length === 0 ? (
          <EmptyState
            title="OAuth2クライアントはまだありません。"
            description="「登録」から登録できます。AIアプリが自動で登録(DCR)されると、ここに表示されます。"
            action={createButton}
          />
        ) : (
          /*
            本文幅(約702px)の予算。列の最小幅の合計: 名前・登録・種別 176 + リダイレクトURL 160 + 信頼 160 + リフレッシュトークン 112 + 操作 56 = 664px。
            表全体にも最小幅(min-w-[664px])を付け、可変列が幅0につぶれないようにする。足りない幅では表内を横スクロールにする(表のカード表示は作らない)。
            状態(ブロック中)は独立した列にせず、信頼の列に信頼のバッジと並べる。リフレッシュトークンのバッジは折り返さない(whitespace-nowrap)。
          */
          <Table className="min-w-[664px]">
            <TableHeader>
              <TableRow>
                <TableHead className="min-w-[176px] whitespace-normal">名前・登録・種別</TableHead>
                <TableHead className="min-w-[160px] whitespace-normal">リダイレクトURL</TableHead>
                <TableHead className="min-w-[160px] whitespace-normal">信頼</TableHead>
                <TableHead className="min-w-[112px] whitespace-nowrap">更新方式</TableHead>
                <TableHead className="min-w-[56px] whitespace-nowrap">操作</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {list.map((client) => (
                <ClientRow
                  key={client.client_id}
                  client={client}
                  canTrust={canTrust}
                  onEdit={() => setEditTarget(client)}
                  onDelete={() => setDeleteTarget(client)}
                  onStateAction={(action) => setStateAction({ action, client })}
                />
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
      {stateAction?.action === 'trust' && <TrustOAuthClientDialog state={stateAction.client.client_state} onClose={closeStateAction} />}
      {stateAction?.action === 'untrust' && (
        <UntrustOAuthClientDialog state={stateAction.client.client_state} onClose={closeStateAction} />
      )}
      {stateAction?.action === 'policy' && (
        <RefreshPolicyDialog key={stateAction.client.client_id} state={stateAction.client.client_state} onClose={closeStateAction} />
      )}
      {(stateAction?.action === 'block' || stateAction?.action === 'unblock') && (
        <BlockOAuthClientDialog
          key={`${stateAction.action}-${stateAction.client.client_id}`}
          mode={stateAction.action}
          client={stateAction.client}
          onClose={closeStateAction}
        />
      )}
    </>
  )
}

/** 一覧の1行。信頼・状態・リフレッシュトークンは`client_state`(未接続のときは記録がまだ無いことを表示する)を見る。 */
function ClientRow({
  client,
  canTrust,
  onEdit,
  onDelete,
  onStateAction,
}: {
  client: OAuthClient
  canTrust: boolean
  onEdit: () => void
  onDelete: () => void
  onStateAction: (action: ClientAction) => void
}) {
  const state = client.client_state
  const basisLine = state.recorded ? trustBasisLine(state) : null

  return (
    <TableRow>
      <TableCell className="min-w-[176px] whitespace-normal">
        <div className="font-medium text-foreground">{client.name}</div>
        <div className="text-xs text-muted-foreground">
          {registrationLabel(client)}・{clientTypeLabel(client.token_endpoint_auth_method)}・連携 {client.integration_count}件
        </div>
        {client.is_orphan && (
          <div className="mt-1">
            <Badge tone="warning">MCPに存在しません</Badge>
          </div>
        )}
        <ClientIdCell clientId={client.client_id} />
      </TableCell>
      <TableCell className="min-w-[160px] whitespace-normal">
        {client.redirect_uris.length === 0 ? (
          <span className="text-muted-foreground">{state.recorded ? '-' : '(未接続)'}</span>
        ) : (
          client.redirect_uris.map((uri) => (
            <div key={uri} className="break-all font-mono text-xs text-muted-foreground">
              {uri}
            </div>
          ))
        )}
      </TableCell>
      <TableCell className="min-w-[160px] whitespace-normal">
        {state.recorded ? (
          <div className="flex flex-wrap gap-1">
            <Badge tone={state.trusted ? 'success' : 'neutral'}>{trustLabel(state.trusted)}</Badge>
            {state.blocked && <Badge tone="danger">ブロック中</Badge>}
          </div>
        ) : (
          <>
            <div className="whitespace-nowrap text-sm text-muted-foreground">未接続</div>
            {unconnectedRuleMatchLabel(state) && (
              <div className="whitespace-nowrap text-xs text-muted-foreground">{unconnectedRuleMatchLabel(state)}</div>
            )}
            {state.blocked && (
              <div className="mt-1">
                <Badge tone="danger">ブロック中</Badge>
              </div>
            )}
          </>
        )}
        {basisLine && <div className="mt-1 text-xs text-muted-foreground">信頼の根拠: {basisLine}</div>}
      </TableCell>
      <TableCell className="min-w-[112px] whitespace-nowrap">
        {state.recorded ? (
          <>
            <Badge
              tone={isReusePolicy(state.refresh_token_policy, state.is_confidential) ? 'warning' : 'neutral'}
              className="whitespace-nowrap"
            >
              {state.is_confidential === true ? '固定' : refreshPolicyLabel(state.refresh_token_policy)}
            </Badge>
            {state.is_confidential === true && <div className="mt-0.5 text-xs text-muted-foreground">(機密)</div>}
          </>
        ) : (
          <span className="text-muted-foreground">—</span>
        )}
      </TableCell>
      <TableCell className="min-w-[56px] whitespace-nowrap">
        <ClientRowMenu
          client={client}
          canTrust={canTrust}
          onEdit={onEdit}
          onDelete={onDelete}
          onStateAction={onStateAction}
        />
      </TableCell>
    </TableRow>
  )
}

/**
 * 行末の「⋯」メニュー。信頼する/信頼を解除・リフレッシュトークンの更新方式を変えるは誰でも、ブロック/ブロックを解除は`oauth_client.trust`を持つ人にだけ出す。
 * 編集はDCR由来と孤児には出さない。機密のOAuth2クライアントは常に固定ので、リフレッシュトークンの更新方式の変更は出さない。
 */
function ClientRowMenu({
  client,
  canTrust,
  onEdit,
  onDelete,
  onStateAction,
}: {
  client: OAuthClient
  canTrust: boolean
  onEdit: () => void
  onDelete: () => void
  onStateAction: (action: ClientAction) => void
}) {
  const [open, setOpen] = useState(false)
  const runAfterClose = (action: () => void) => (event: Event) => {
    event.preventDefault()
    setOpen(false)
    action()
  }
  const state = client.client_state

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary" aria-label={`${client.name}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {state.trusted ? (
          <DropdownMenuItem onSelect={runAfterClose(() => onStateAction('untrust'))}>信頼を解除</DropdownMenuItem>
        ) : (
          <DropdownMenuItem onSelect={runAfterClose(() => onStateAction('trust'))}>信頼する</DropdownMenuItem>
        )}
        {canTrust &&
          (state.blocked ? (
            <DropdownMenuItem onSelect={runAfterClose(() => onStateAction('unblock'))}>ブロックを解除</DropdownMenuItem>
          ) : (
            <DropdownMenuItem onSelect={runAfterClose(() => onStateAction('block'))}>ブロックする</DropdownMenuItem>
          ))}
        {state.is_confidential !== true && (
          <DropdownMenuItem onSelect={runAfterClose(() => onStateAction('policy'))}>リフレッシュトークンの更新方式を変える</DropdownMenuItem>
        )}
        {canEditOAuthClient(client) && <DropdownMenuItem onSelect={runAfterClose(onEdit)}>編集</DropdownMenuItem>}
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onDelete)}>
          削除する
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** ブロック・ブロック解除の確認。影響(新しい許可と既存の連携の呼び出しが止まる・トークンは失効しない・解除で戻る)と、無効化・削除とは別の操作であることを書く。 */
function BlockOAuthClientDialog({
  mode,
  client,
  onClose,
}: {
  mode: 'block' | 'unblock'
  client: OAuthClient
  onClose: () => void
}) {
  const block = useBlockOAuthClient()
  const unblock = useUnblockOAuthClient()
  const mutation = mode === 'block' ? block : unblock

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
      title={mode === 'block' ? 'このOAuth2クライアントをブロックしますか?' : 'ブロックを解除しますか?'}
      description={
        <>
          <span className="block">{client.name}</span>
          {client.redirect_uris.map((url) => (
            <span key={url} className="block break-all font-mono text-xs">
              {url}
            </span>
          ))}
          <span className="mt-2 block">
            {mode === 'block'
              ? BLOCK_CONFIRM_DESCRIPTION
              : 'このOAuth2クライアントの新しい許可と、すでにある連携の呼び出しが、再び使えるようになります。無効化した連携は有効化されません。'}
          </span>
          {mode === 'block' && <span className="mt-2 block">{BLOCK_LIMIT_NOTE}</span>}
        </>
      }
      confirmLabel={mode === 'block' ? 'ブロックする' : 'ブロックを解除する'}
      confirmVariant={mode === 'block' ? 'danger' : 'primary'}
      isPending={mutation.isPending}
      error={mutation.error}
      onConfirm={() =>
        mutation.mutateAsync(client.client_id).then(() => {
          notify.success(mode === 'block' ? `${client.name}をブロックしました` : `${client.name}のブロックを解除しました`)
        })
      }
    />
  )
}

/** クライアントIDを省略せず等幅で折り返して表示し、コピーできるようにする(名前の列の中で使う小さな部品)。 */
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
    <div className="mt-1">
      <div className="flex items-start gap-1">
        <code className="break-all font-mono text-xs text-muted-foreground">{clientId}</code>
        <Button size="sm" variant="secondary" aria-label="client_id をコピー" className="h-6 w-6 shrink-0 p-0" onClick={handleCopy}>
          <Copy aria-hidden="true" className="h-3 w-3" />
        </Button>
      </div>
      <span aria-live="polite" className="text-xs text-muted-foreground">
        {status === 'copied' && 'コピーしました'}
        {status === 'failed' && 'コピーできませんでした'}
      </span>
    </div>
  )
}

/**
 * 登録ダイアログ。登録の成功後は同じダイアログで client_id(機密のみ client_secret)を表示する。
 * シークレットは mutation の戻り値としてこのダイアログの状態にだけ持ち、閉じると破棄する(キャッシュに残さない)。
 */
function CreateOAuthClientDialog({ clients, onClose }: { clients: OAuthClient[]; onClose: () => void }) {
  const [name, setName] = useState('')
  const [redirectText, setRedirectText] = useState('')
  const [clientType, setClientType] = useState<'public' | 'confidential'>('public')
  const [isTrusted, setIsTrusted] = useState(true)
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
        is_trusted: isTrusted,
      },
      {
        onSuccess: () => {
          notify.success(`${trimmedName}を登録しました`)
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
          <DialogTitle>{created ? 'OAuth2クライアントを登録しました' : 'OAuth2クライアントを登録'}</DialogTitle>
          <DialogDescription>
            {created
              ? 'この画面を閉じると、表示しているクライアントIDとシークレットは再び確認できません。'
              : 'AIアプリなどがこの組織のデータへ接続するためのOAuth2クライアントを登録します。'}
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
              description={sameName ? '同じ名前のOAuth2クライアントが既にあります。別のOAuth2クライアントとして登録されます。' : undefined}
            >
              <Input
                id="oauth-client-name"
                value={name}
                maxLength={NAME_MAX_LENGTH}
                onChange={(event) => setName(event.target.value)}
              />
            </FormField>

            <FormField
              label="リダイレクトURL"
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

            <FormField label="種別" htmlFor="oauth-client-type" description="登録後は変更できません。">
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
                      シークレットを持ちます。シークレットは登録直後の1回だけ表示されます。
                    </span>
                  </span>
                </label>
              </RadioGroup>
            </FormField>

            <div className="mb-4">
              <label className="flex items-start gap-2 text-sm text-foreground">
                <Checkbox
                  id="oauth-client-trusted"
                  className="mt-0.5"
                  checked={isTrusted}
                  onCheckedChange={(checked) => setIsTrusted(checked === true)}
                />
                信頼する
              </label>
              <p className="mt-1 text-xs text-muted-foreground">
                信頼済みのOAuth2クライアントは、社員が許可画面で更新操作も選べます。オフのときは未信頼で登録され、参照のみ選べます。
              </p>
              {fieldOf('is_trusted') && <p className="mt-1 text-xs text-destructive">{fieldOf('is_trusted')}</p>}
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
                登録
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** 編集ダイアログ(名前・リダイレクトURL)。種別とシークレットは変更できない。 */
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
          <DialogTitle>OAuth2クライアントを編集</DialogTitle>
          <DialogDescription>名前とリダイレクトURLを変更します。種別・シークレットは変更できません。</DialogDescription>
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
            label="リダイレクトURL"
            htmlFor="oauth-client-edit-redirect-uris"
            required
            description="リダイレクトURLを変えても、発行済みのトークンは有効です。新しい許可から新しいURLになります。"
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

/** 削除の確認。連携も消えることと元に戻せないことを本文に書く。 */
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
      title="OAuth2クライアントを削除しますか?"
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
