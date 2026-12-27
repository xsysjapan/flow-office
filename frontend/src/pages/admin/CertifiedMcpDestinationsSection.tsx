import { useEffect, useState } from 'react'
import type { McpDestination, McpDestinationRefreshTokenPolicy } from '../../api/types'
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
import { Label } from '../../components/ui/label'
import { RadioGroup, RadioGroupItem } from '../../components/ui/radio-group'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import {
  useChangeMcpDestinationRefreshPolicy,
  useMcpDestinations,
  useTrustMcpDestination,
  useUntrustMcpDestination,
} from '../../hooks/useMcpDestinations'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import { REUSE_POLICY_WARNING, refreshTokenPolicyLabel, validateDestinationLabel, validateDestinationUrl } from './mcpDestinationForm'
import { hasRemainingError } from './oauthClientForm'

const DESTINATION_FIELD_KEYS = ['redirect_uri', 'label', 'refresh_token_policy'] as const
const COPIED_MESSAGE_MS = 2000

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString('ja-JP', { dateStyle: 'medium', timeStyle: 'short' })
}

/** 「入れ替えなし」の警告文(ダイアログ内に出す)。 */
function ReusePolicyWarning() {
  return <p className="mt-2 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">{REUSE_POLICY_WARNING}</p>
}

/** 接続先のURLを省略せず等幅で折り返して表示し、コピーできるようにする。 */
function DestinationUrl({ url }: { url: string }) {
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
      <code className="break-all font-mono text-sm text-foreground">{url}</code>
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

/** 更新の扱いのバッジ。入れ替えなしは警告色で目立たせる(他の行は中立色)。 */
function RefreshPolicyBadge({ policy }: { policy: McpDestinationRefreshTokenPolicy }) {
  return <Badge tone={policy === 'reuse' ? 'warning' : 'neutral'}>{refreshTokenPolicyLabel(policy)}</Badge>
}

/** 行末の「⋯」メニュー。更新の扱いの変更と認定の解除は、それぞれ確認(または入力)のダイアログを開く。 */
function DestinationRowMenu({
  destination,
  onChangePolicy,
  onUntrust,
}: {
  destination: McpDestination
  onChangePolicy: () => void
  onUntrust: () => void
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
        <Button size="sm" variant="secondary" aria-label={`${destination.label}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem onSelect={runAfterClose(onChangePolicy)}>更新の扱いを変える</DropdownMenuItem>
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onUntrust)}>
          認定を解除
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** 接続先を認定するダイアログ。URL・名前(メモ)・「更新用の鍵を入れ替えない」(既定はオフ)。 */
function TrustDestinationDialog({ onClose }: { onClose: () => void }) {
  const [url, setUrl] = useState('')
  const [label, setLabel] = useState('')
  const [reuse, setReuse] = useState(false)
  const [submitted, setSubmitted] = useState(false)
  const [urlBlurred, setUrlBlurred] = useState(false)
  const trust = useTrustMcpDestination()
  const { of: fieldOf, rest } = fieldErrors(trust.error, DESTINATION_FIELD_KEYS)

  // 入力を離れたとき、または送信したあとに、URLの簡易検証を出す。
  const urlError = submitted || urlBlurred ? validateDestinationUrl(url) : null
  const labelError = submitted ? validateDestinationLabel(label) : null

  function submit() {
    setSubmitted(true)
    if (validateDestinationUrl(url) !== null || validateDestinationLabel(label) !== null) return
    trust.mutate(
      { redirect_uri: url.trim(), label: label.trim(), refresh_token_policy: reuse ? 'reuse' : 'rotate' },
      {
        onSuccess: () => {
          notify.success('接続先を認定しました', {
            description: 'この接続先から接続するアプリは、認定の依頼なしで更新操作を選べます。',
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
          <DialogTitle>接続先を認定</DialogTitle>
          <DialogDescription>
            この接続先から接続するアプリは、認定の依頼なしで更新操作を選べるようになります。「認定を解除」でいつでも取り消せます。
          </DialogDescription>
        </DialogHeader>

        <div>
          <FormField
            label="接続先のURL"
            htmlFor="mcp-destination-url"
            required
            error={urlError ?? fieldOf('redirect_uri')}
            description="https:// のURLを入力します。ローカル開発用に http://localhost・http://127.0.0.1 も使えます。クエリ・フラグメント・ワイルドカードは使えません。"
          >
            <Input
              id="mcp-destination-url"
              value={url}
              onChange={(event) => setUrl(event.target.value)}
              onBlur={() => setUrlBlurred(true)}
            />
          </FormField>

          <FormField
            label="名前(メモ)"
            htmlFor="mcp-destination-label"
            required
            error={labelError ?? fieldOf('label')}
            description="この接続先の名前を、管理用のメモとして入力します(例: Muse)。"
          >
            <Input id="mcp-destination-label" value={label} onChange={(event) => setLabel(event.target.value)} />
          </FormField>

          <div className="mb-4">
            <label className="flex items-start gap-2 text-sm text-foreground">
              <Checkbox
                id="mcp-destination-reuse"
                className="mt-0.5"
                checked={reuse}
                onCheckedChange={(checked) => setReuse(checked === true)}
              />
              更新用の鍵を入れ替えない
            </label>
            <p className="mt-1 text-xs text-muted-foreground">オフのとき、この接続先のアプリは更新のたびに鍵を入れ替えます。</p>
            {reuse && <ReusePolicyWarning />}
            {fieldOf('refresh_token_policy') && (
              <p className="mt-1 text-xs text-destructive">{fieldOf('refresh_token_policy')}</p>
            )}
          </div>

          {hasRemainingError(rest) && <ErrorMessage error={rest} />}
        </div>

        <DialogFooter>
          <Button variant="secondary" onClick={onClose}>
            キャンセル
          </Button>
          <Button isLoading={trust.isPending} onClick={submit}>
            認定する
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** 更新の扱いを変えるダイアログ。「入れ替えなし」を選ぶと警告を出す。変更は次の更新から反映される。 */
function RefreshPolicyDialog({ target, onClose }: { target: McpDestination; onClose: () => void }) {
  const [selected, setSelected] = useState<McpDestinationRefreshTokenPolicy>(target.refresh_token_policy)
  const change = useChangeMcpDestinationRefreshPolicy()

  const handleConfirm = () => {
    // 同じ値なら何もせず閉じる。
    if (selected === target.refresh_token_policy) return Promise.resolve()
    return change
      .mutateAsync({ destinationId: target.destination_id, refreshTokenPolicy: selected })
      .then(() => {
        notify.success('更新の扱いを変えました', { description: '次の更新から反映されます。' })
      })
  }

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
      title="更新の扱いを変えますか?"
      description={
        <>
          <span className="block">接続先: {target.redirect_uri}</span>
          <span className="block">名前: {target.label}</span>
          <span className="mt-2 block">変更は次の更新から反映されます。</span>
        </>
      }
      confirmLabel="変更する"
      confirmVariant="primary"
      onConfirm={handleConfirm}
      isPending={change.isPending}
      error={change.error}
    >
      <RadioGroup
        aria-label="更新の扱い"
        value={selected}
        onValueChange={(value) => setSelected(value as McpDestinationRefreshTokenPolicy)}
        className="flex flex-col gap-3"
      >
        <div className="flex items-start gap-2">
          <RadioGroupItem id="mcp-destination-policy-rotate" value="rotate" className="mt-1" />
          <div>
            <Label htmlFor="mcp-destination-policy-rotate">入れ替える</Label>
            <p className="text-xs text-muted-foreground">更新のたびに、新しい更新用の鍵に入れ替えます。既定の扱いです。</p>
          </div>
        </div>
        <div className="flex items-start gap-2">
          <RadioGroupItem id="mcp-destination-policy-reuse" value="reuse" className="mt-1" />
          <div>
            <Label htmlFor="mcp-destination-policy-reuse">入れ替えなし</Label>
            <p className="text-xs text-muted-foreground">更新用の鍵を入れ替えません。</p>
          </div>
        </div>
      </RadioGroup>
      {selected === 'reuse' && <ReusePolicyWarning />}
    </ConfirmActionDialog>
  )
}

/**
 * 管理者が接続先(リダイレクトURI)単位で認定した一覧と、認定の追加・更新の扱いの変更・解除。
 * 権限(`mcp_client.trust`)の判定は呼び出し側(AiConnectSetupPage)で行う。
 */
export function CertifiedMcpDestinationsSection() {
  const { data, isLoading, error } = useMcpDestinations()
  const untrust = useUntrustMcpDestination()
  const [isTrustOpen, setIsTrustOpen] = useState(false)
  const [policyTarget, setPolicyTarget] = useState<McpDestination | null>(null)
  const [untrustTarget, setUntrustTarget] = useState<McpDestination | null>(null)

  const list = data?.data ?? []
  const trustButton = <Button onClick={() => setIsTrustOpen(true)}>接続先を認定する</Button>

  const handleUntrust = async () => {
    if (untrustTarget === null) return
    await untrust.mutateAsync(untrustTarget.destination_id)
    notify.success('接続先の認定を解除しました', { description: 'すでにできている連携は残ります。' })
  }

  return (
    <Card title="認定した接続先">
      <div className="flex flex-col gap-4">
        <p className="text-sm text-muted-foreground">
          接続先(リダイレクトURL)を認定すると、その接続先から接続するアプリは、認定の依頼なしで更新操作も選べます。
        </p>
        {isLoading && <LoadingState />}
        {error && <ErrorMessage error={error} fallback="認定した接続先の一覧を取得できませんでした。" />}
        {data && list.length === 0 && (
          <EmptyState
            title="認定した接続先はまだありません。"
            description="「接続先を認定する」から、接続先を認定できます。"
            action={trustButton}
          />
        )}
        {data && list.length > 0 && (
          <>
            <div className="flex justify-end">{trustButton}</div>
            {/*
              表全体の最小幅。固定幅の列(176+112+64=352px)に、接続先(URL)の列を最低280px足した632pxを
              640pxに丸めた。狭い画面では表が横スクロールになり、URLが1文字ずつに折れて他の列に重なるのを防ぐ。
              任意値(min-w-[640px])にしたのは、既定のスケールに該当する値が無いため。
            */}
            <Table className="table-fixed min-w-[640px]">
              <TableHeader>
                <TableRow>
                  <TableHead className="whitespace-normal break-all">接続先</TableHead>
                  <TableHead className="w-44 whitespace-normal">名前・認定</TableHead>
                  <TableHead className="w-28 whitespace-nowrap">更新の扱い</TableHead>
                  <TableHead className="w-16 whitespace-nowrap">操作</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.map((destination) => (
                  <TableRow key={destination.destination_id}>
                    <TableCell className="whitespace-normal break-all">
                      <DestinationUrl url={destination.redirect_uri} />
                    </TableCell>
                    <TableCell className="whitespace-normal">
                      <div className="break-words font-medium text-foreground">{destination.label}</div>
                      <div className="text-xs text-muted-foreground">
                        {destination.trusted_by_user_name}・
                        <span className="whitespace-nowrap">{formatDateTime(destination.trusted_at)}</span>
                      </div>
                    </TableCell>
                    <TableCell className="whitespace-nowrap">
                      <RefreshPolicyBadge policy={destination.refresh_token_policy} />
                    </TableCell>
                    <TableCell className="whitespace-nowrap">
                      <DestinationRowMenu
                        destination={destination}
                        onChangePolicy={() => setPolicyTarget(destination)}
                        onUntrust={() => setUntrustTarget(destination)}
                      />
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </>
        )}
      </div>

      {isTrustOpen && <TrustDestinationDialog onClose={() => setIsTrustOpen(false)} />}
      {policyTarget && (
        <RefreshPolicyDialog key={policyTarget.destination_id} target={policyTarget} onClose={() => setPolicyTarget(null)} />
      )}

      <ConfirmActionDialog
        open={untrustTarget !== null}
        onOpenChange={(open) => {
          if (!open) {
            setUntrustTarget(null)
            untrust.reset()
          }
        }}
        title="この接続先の認定を解除しますか?"
        description={
          <>
            <span className="block">接続先: {untrustTarget?.redirect_uri}</span>
            <span className="mt-2 block">
              この接続先の認定を解除します。すでにできている連携は残ります。次に同じ接続先から接続するときは、あらためて認定が必要になります。更新の扱いは次の更新から「入れ替える」に戻ります。
            </span>
          </>
        }
        confirmLabel="認定を解除する"
        onConfirm={handleUntrust}
        isPending={untrust.isPending}
        error={untrust.error}
      />
    </Card>
  )
}
