import { useEffect, useState } from 'react'
import type { OAuthAutoTrustRule } from '../../api/types'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { Checkbox } from '../../components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../../components/ui/dropdown-menu'
import { Input } from '../../components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import {
  useCreateOAuthAutoTrustRule,
  useDeleteOAuthAutoTrustRule,
  useOAuthAutoTrustRules,
  useUpdateOAuthAutoTrustRule,
} from '../../hooks/useOAuthClients'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  RULE_NOTICE,
  RULE_REUSE_POLICY_WARNING,
  formatShortDate,
  refreshPolicyLabel,
  trustLabel,
} from '../../utils/oauthClientState'
import { hasRemainingError, registeredViaLabel, validateRuleLabel, validateRuleRedirectUrl } from './oauthClientForm'

const RULE_FIELD_KEYS = ['redirect_url', 'label', 'initial_trusted', 'initial_refresh_token_policy'] as const
const COPIED_MESSAGE_MS = 2000

const SOURCE_LABELS: Record<OAuthAutoTrustRule['source'], string> = {
  admin: '管理者',
  auto: '自動',
  migrated: '移行',
}

/** リダイレクトURLを省略せず等幅で折り返して表示し、コピーできるようにする。 */
function RedirectUrlCell({ url }: { url: string }) {
  const [status, setStatus] = useState<'idle' | 'copied' | 'failed'>('idle')

  useEffect(() => {
    if (status === 'idle') return
    const timer = setTimeout(() => setStatus('idle'), COPIED_MESSAGE_MS)
    return () => clearTimeout(timer)
  }, [status])

  async function handleCopy() {
    try {
      await navigator.clipboard.writeText(url)
      setStatus('copied')
    } catch {
      setStatus('failed')
    }
  }

  return (
    <div className="flex flex-col items-start gap-1">
      <code className="break-all font-mono text-xs text-foreground">{url}</code>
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

function RuleRowMenu({ rule, onEdit, onDelete }: { rule: OAuthAutoTrustRule; onEdit: () => void; onDelete: () => void }) {
  const [open, setOpen] = useState(false)
  const runAfterClose = (action: () => void) => (event: Event) => {
    event.preventDefault()
    setOpen(false)
    action()
  }

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary" aria-label={`${rule.label}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem onSelect={runAfterClose(onEdit)}>初期設定を変える</DropdownMenuItem>
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onDelete)}>
          削除する
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** 「最初から信頼済みにする」「リフレッシュトークンを固定にする」の2つのチェック(追加と初期設定の変更で共通)。 */
function InitialStateFields({
  trusted,
  onTrustedChange,
  reuse,
  onReuseChange,
  idPrefix,
  trustedError,
  policyError,
}: {
  trusted: boolean
  onTrustedChange: (value: boolean) => void
  reuse: boolean
  onReuseChange: (value: boolean) => void
  idPrefix: string
  trustedError?: string
  policyError?: string
}) {
  return (
    <>
      <div className="mb-4">
        <label className="flex items-start gap-2 text-sm text-foreground">
          <Checkbox
            id={`${idPrefix}-trusted`}
            className="mt-0.5"
            checked={trusted}
            onCheckedChange={(checked) => onTrustedChange(checked === true)}
          />
          最初から信頼済みにする
        </label>
        <p className="mt-1 text-xs text-muted-foreground">
          このリダイレクトURLで新しく登録されるOAuth2クライアントを、最初から信頼済みにします。オフのときは未信頼で作られます。
        </p>
        {trustedError && <p className="mt-1 text-xs text-destructive">{trustedError}</p>}
      </div>
      <div className="mb-4">
        <label className="flex items-start gap-2 text-sm text-foreground">
          <Checkbox
            id={`${idPrefix}-reuse`}
            className="mt-0.5"
            checked={reuse}
            onCheckedChange={(checked) => onReuseChange(checked === true)}
          />
          リフレッシュトークンを固定にする
        </label>
        <p className="mt-1 text-xs text-muted-foreground">オフのとき、更新のたびにリフレッシュトークンを毎回更新します。</p>
        {reuse && (
          <p className="mt-2 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            {RULE_REUSE_POLICY_WARNING}
          </p>
        )}
        {policyError && <p className="mt-1 text-xs text-destructive">{policyError}</p>}
      </div>
    </>
  )
}

/** 「ルールを追加」ダイアログ。リダイレクトURL・名前・最初から信頼済みにする(既定オン)・リフレッシュトークンを固定にする(既定オフ)。 */
function AddRuleDialog({ onClose }: { onClose: () => void }) {
  const [url, setUrl] = useState('')
  const [label, setLabel] = useState('')
  const [trusted, setTrusted] = useState(true)
  const [reuse, setReuse] = useState(false)
  const [submitted, setSubmitted] = useState(false)
  const [urlBlurred, setUrlBlurred] = useState(false)
  const create = useCreateOAuthAutoTrustRule()
  const { of: fieldOf, rest } = fieldErrors(create.error, RULE_FIELD_KEYS)

  const urlError = submitted || urlBlurred ? validateRuleRedirectUrl(url) : null
  const labelError = submitted ? validateRuleLabel(label) : null

  function submit() {
    setSubmitted(true)
    if (validateRuleRedirectUrl(url) !== null || validateRuleLabel(label) !== null) return
    create.mutate(
      {
        redirect_url: url.trim(),
        label: label.trim(),
        initial_trusted: trusted,
        initial_refresh_token_policy: reuse ? 'reuse' : 'rotate',
      },
      {
        onSuccess: () => {
          notify.success('自動信頼ルールを追加しました', {
            description: 'すでに登録されたOAuth2クライアントの信頼は変わりません。',
          })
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
          <DialogTitle>自動信頼ルールを追加</DialogTitle>
          <DialogDescription>
            リダイレクトURL(完全一致)ごとに、新しく登録されるOAuth2クライアントの初期の信頼とリフレッシュトークンの更新方式を決めます。
          </DialogDescription>
        </DialogHeader>

        <div>
          <FormField
            label="リダイレクトURL"
            htmlFor="oauth-rule-url"
            required
            error={urlError ?? fieldOf('redirect_url')}
            description="https:// のURLを完全に入力します。ローカル開発用に http://localhost・http://127.0.0.1 も使えます。クエリ・フラグメント・ワイルドカードは使えません。"
          >
            <Input
              id="oauth-rule-url"
              value={url}
              onChange={(event) => setUrl(event.target.value)}
              onBlur={() => setUrlBlurred(true)}
            />
          </FormField>

          <FormField
            label="名前"
            htmlFor="oauth-rule-label"
            required
            error={labelError ?? fieldOf('label')}
            description="このリダイレクトURLの名前を、管理用のメモとして入力します(例: Muse)。"
          >
            <Input id="oauth-rule-label" value={label} onChange={(event) => setLabel(event.target.value)} />
          </FormField>

          <InitialStateFields
            idPrefix="oauth-rule-add"
            trusted={trusted}
            onTrustedChange={setTrusted}
            reuse={reuse}
            onReuseChange={setReuse}
            trustedError={fieldOf('initial_trusted')}
            policyError={fieldOf('initial_refresh_token_policy')}
          />

          {hasRemainingError(rest) && <ErrorMessage error={rest} />}
        </div>

        <DialogFooter>
          <Button variant="secondary" onClick={onClose}>
            キャンセル
          </Button>
          <Button isLoading={create.isPending} onClick={submit}>
            追加
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** 「初期設定を変える」ダイアログ。変更は、以後新しく登録されるOAuth2クライアントにだけ効く。 */
function EditRuleDialog({ target, onClose }: { target: OAuthAutoTrustRule; onClose: () => void }) {
  const [trusted, setTrusted] = useState(target.initial_trusted)
  const [reuse, setReuse] = useState(target.initial_refresh_token_policy === 'reuse')
  const update = useUpdateOAuthAutoTrustRule()
  const { of: fieldOf, rest } = fieldErrors(update.error, RULE_FIELD_KEYS)

  function submit() {
    update.mutate(
      {
        ruleId: target.rule_id,
        input: { initial_trusted: trusted, initial_refresh_token_policy: reuse ? 'reuse' : 'rotate' },
      },
      {
        onSuccess: () => {
          notify.success('初期設定を変えました', { description: 'すでに登録されたOAuth2クライアントの信頼は変わりません。' })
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
          <DialogTitle>初期設定を変える</DialogTitle>
          <DialogDescription>
            変更は、以後このリダイレクトURLで新しく登録されるOAuth2クライアントから使われます。すでに登録されたOAuth2クライアントの信頼は変わりません。
          </DialogDescription>
        </DialogHeader>

        <div>
          <p className="mb-4 break-all font-mono text-xs text-foreground">{target.redirect_url}</p>
          <InitialStateFields
            idPrefix="oauth-rule-edit"
            trusted={trusted}
            onTrustedChange={setTrusted}
            reuse={reuse}
            onReuseChange={setReuse}
            trustedError={fieldOf('initial_trusted')}
            policyError={fieldOf('initial_refresh_token_policy')}
          />
          {hasRemainingError(rest) && <ErrorMessage error={rest} />}
        </div>

        <DialogFooter>
          <Button variant="secondary" onClick={onClose}>
            キャンセル
          </Button>
          <Button isLoading={update.isPending} onClick={submit}>
            保存
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function DeleteRuleDialog({ target, onClose }: { target: OAuthAutoTrustRule | null; onClose: () => void }) {
  const remove = useDeleteOAuthAutoTrustRule()

  const close = () => {
    remove.reset()
    onClose()
  }

  return (
    <ConfirmActionDialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open) close()
      }}
      title="自動信頼ルールを削除しますか?"
      description={
        target ? (
          <>
            <span className="block break-all font-mono text-xs">{target.redirect_url}</span>
            <span className="mt-2 block">
              削除しても、すでに登録されたOAuth2クライアントの信頼は変わりません。次にこのリダイレクトURLでOAuth2クライアントが登録されると、未信頼のルールが自動で作られます。
            </span>
          </>
        ) : (
          ''
        )
      }
      confirmLabel="削除する"
      isPending={remove.isPending}
      error={remove.error}
      onConfirm={() => {
        if (!target) return
        const name = target.label
        remove.mutate(target.rule_id, {
          onSuccess: () => {
            notify.success(`${name}のルールを削除しました`)
            close()
          },
        })
      }}
    />
  )
}

/**
 * 「自動信頼ルール」タブ。リダイレクトURL(完全一致)ごとの初期の信頼・初期の更新方式と、登録(管理者/自動)・クライアント数。
 * `canManage`(`oauth_client.trust`)が無い人には、追加・初期設定の変更・削除を出さず、一覧だけを見せる。
 */
export function OAuthAutoTrustRulesSection({ canManage }: { canManage: boolean }) {
  const { data, isLoading, error } = useOAuthAutoTrustRules()
  const [isAddOpen, setIsAddOpen] = useState(false)
  const [editTarget, setEditTarget] = useState<OAuthAutoTrustRule | null>(null)
  const [deleteTarget, setDeleteTarget] = useState<OAuthAutoTrustRule | null>(null)

  const list = data?.data ?? []
  const addButton = canManage ? <Button onClick={() => setIsAddOpen(true)}>ルールを追加</Button> : undefined

  return (
    <Card title="自動信頼ルール" actions={list.length > 0 ? addButton : undefined}>
      <div className="flex flex-col gap-4">
        <p className="text-sm text-muted-foreground">{RULE_NOTICE}</p>
        {!canManage && (
          <p className="text-xs text-muted-foreground">
            自動信頼ルールの追加・変更・削除には、自動信頼ルールとブロックの管理の権限が必要です。必要な場合は管理者に付与を依頼してください。
          </p>
        )}
        {error && !data ? (
          <ErrorMessage error={error} fallback="自動信頼ルールの一覧を取得できませんでした。" />
        ) : isLoading ? (
          <LoadingState />
        ) : list.length === 0 ? (
          <EmptyState
            title="自動信頼ルールはまだありません。"
            description="新しいリダイレクトURLは、OAuth2クライアントが初めて登録されたときに、未信頼のルールが自動で作られます。"
            action={addButton}
          />
        ) : (
          <>
            {/*
            表は table-fixed で、列の幅(セルの左右の padding px-2 = 16px を含む)を th の w-[..px] で決める。
            リダイレクトURL 196 + 初期の信頼 84 + 初期の更新方式 112 + 登録 144 + クライアント数 100 + 操作 56 = 692px。
            本文幅(約702px)に収まり、狭い画面では表内を横スクロールにする(表のカード表示は作らない)。
          */}
            <Table className="table-fixed min-w-[692px]">
              <TableHeader>
                <TableRow>
                  <TableHead className="w-[196px] whitespace-normal px-2">リダイレクトURL(完全一致)</TableHead>
                  <TableHead className="w-[84px] whitespace-nowrap px-2">初期の信頼</TableHead>
                  <TableHead className="w-[112px] whitespace-nowrap px-2">初期の更新方式</TableHead>
                  <TableHead className="w-[144px] whitespace-nowrap px-2">登録</TableHead>
                  <TableHead className="w-[100px] whitespace-nowrap px-2 text-right">クライアント数</TableHead>
                  <TableHead className="w-[56px] whitespace-nowrap px-2">操作</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.map((rule) => (
                  <TableRow key={rule.rule_id}>
                    <TableCell className="whitespace-normal px-2">
                      <RedirectUrlCell url={rule.redirect_url} />
                      <div className="mt-1 break-words text-xs text-muted-foreground">名前: {rule.label}</div>
                    </TableCell>
                    <TableCell className="whitespace-nowrap px-2">
                      <Badge tone={rule.initial_trusted ? 'success' : 'neutral'}>{trustLabel(rule.initial_trusted)}</Badge>
                    </TableCell>
                    <TableCell className="whitespace-nowrap px-2">
                      <Badge
                        tone={rule.initial_refresh_token_policy === 'reuse' ? 'warning' : 'neutral'}
                        className="whitespace-nowrap"
                      >
                        {refreshPolicyLabel(rule.initial_refresh_token_policy)}
                      </Badge>
                    </TableCell>
                    <TableCell
                      className="whitespace-normal px-2"
                      title={rule.created_by_user_name ? `登録者: ${rule.created_by_user_name}` : undefined}
                    >
                      <div>{SOURCE_LABELS[rule.source] ?? rule.source}</div>
                      <div className="text-xs text-muted-foreground">{formatShortDate(rule.created_at)}</div>
                      {rule.source === 'auto' && (
                        <>
                          <div className="mt-1 break-words text-xs text-muted-foreground">
                            きっかけ: {rule.first_client ? rule.first_client.name : '不明のクライアント'}
                          </div>
                          {rule.first_client && (
                            <div className="break-words text-xs text-muted-foreground">
                              登録経路: {registeredViaLabel(rule.first_client.registered_via)}
                            </div>
                          )}
                        </>
                      )}
                    </TableCell>
                    <TableCell className="px-2 text-right tabular-nums">{rule.client_count}</TableCell>
                    <TableCell className="whitespace-nowrap px-2">
                      {canManage && (
                        <RuleRowMenu rule={rule} onEdit={() => setEditTarget(rule)} onDelete={() => setDeleteTarget(rule)} />
                      )}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </>
        )}

        {isAddOpen && <AddRuleDialog onClose={() => setIsAddOpen(false)} />}
        {editTarget && <EditRuleDialog key={editTarget.rule_id} target={editTarget} onClose={() => setEditTarget(null)} />}
        <DeleteRuleDialog target={deleteTarget} onClose={() => setDeleteTarget(null)} />
      </div>
    </Card>
  )
}
