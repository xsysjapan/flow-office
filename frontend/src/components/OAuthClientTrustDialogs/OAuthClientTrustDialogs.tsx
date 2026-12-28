import { useState } from 'react'
import type { OAuthClientState, OAuthRefreshTokenPolicy } from '../../api/types'
import {
  useChangeOAuthClientRefreshPolicy,
  useTrustOAuthClient,
  useUntrustOAuthClient,
} from '../../hooks/useOAuthClients'
import { notify } from '../../lib/notify'
import { REUSE_POLICY_WARNING } from '../../utils/oauthClientState'
import { ConfirmActionDialog } from '../ConfirmActionDialog/ConfirmActionDialog'
import { Label } from '../ui/label'
import { RadioGroup, RadioGroupItem } from '../ui/radio-group'

export interface OAuthClientTrustDialogProps {
  /** 対象のOAuth2クライアントの状態。名前とリダイレクトURLを確認文に出す。 */
  state: OAuthClientState
  /** 許可画面から呼ぶときだけ、署名付きの許可リクエスト。連携画面・管理画面では付けない。 */
  request?: string
  onClose: () => void
}

function ClientSummary({ state }: { state: OAuthClientState }) {
  return (
    <>
      {state.redirect_uris.map((url) => (
        <span key={url} className="block break-all font-mono text-xs">
          {url}
        </span>
      ))}
      <span className="block">名前: {state.client_name}(OAuth2クライアントが名乗っている名前です)</span>
    </>
  )
}

/** OAuth2クライアントを信頼する確認。この設定が、このOAuth2クライアントを使う全員に適用されることを書く。 */
export function TrustOAuthClientDialog({ state, request, onClose }: OAuthClientTrustDialogProps) {
  const trust = useTrustOAuthClient()

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
      title="このOAuth2クライアントを信頼しますか?"
      description={
        <>
          <ClientSummary state={state} />
          <span className="mt-2 block">この設定は、このOAuth2クライアントを使う全員に適用されます。</span>
          <span className="block">信頼すると、打刻・下書き作成などの更新操作も許可できるようになります。「信頼を解除」でいつでも戻せます。</span>
        </>
      }
      confirmLabel="信頼する"
      confirmVariant="primary"
      isPending={trust.isPending}
      error={trust.error}
      onConfirm={() =>
        trust.mutateAsync({ clientId: state.client_id, request }).then(() => {
          notify.success('OAuth2クライアントを信頼しました', { description: '更新操作も選べるようになりました。' })
        })
      }
    />
  )
}

/** OAuth2クライアントの信頼を解除する確認。すでにある連携は残ることを書く。 */
export function UntrustOAuthClientDialog({ state, request, onClose }: OAuthClientTrustDialogProps) {
  const untrust = useUntrustOAuthClient()

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
      title="このOAuth2クライアントの信頼を解除しますか?"
      description={
        <>
          <ClientSummary state={state} />
          <span className="mt-2 block">この設定は、このOAuth2クライアントを使う全員に適用されます。</span>
          <span className="block">すでにある連携は残ります。新しく許可するときは、参照のみ選べます。「信頼する」でいつでも戻せます。</span>
        </>
      }
      confirmLabel="信頼を解除する"
      isPending={untrust.isPending}
      error={untrust.error}
      onConfirm={() =>
        untrust.mutateAsync({ clientId: state.client_id, request }).then(() => {
          notify.success('信頼を解除しました')
        })
      }
    />
  )
}

/** リフレッシュトークンの更新方式を変えるダイアログ。「固定」を選ぶと警告を出す。変更は次の更新から反映される。 */
export function RefreshPolicyDialog({ state, request, onClose }: OAuthClientTrustDialogProps) {
  const [selected, setSelected] = useState<OAuthRefreshTokenPolicy>(state.refresh_token_policy)
  const change = useChangeOAuthClientRefreshPolicy()

  const handleConfirm = () => {
    // 同じ値なら何もせず閉じる。
    if (selected === state.refresh_token_policy) return Promise.resolve()
    return change.mutateAsync({ clientId: state.client_id, refresh_token_policy: selected, request }).then(() => {
      notify.success('リフレッシュトークンの更新方式を変えました', { description: '次の更新から反映されます。' })
    })
  }

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose()
      }}
      title="リフレッシュトークンの更新方式を変えますか?"
      description={
        <>
          <ClientSummary state={state} />
          <span className="mt-2 block">変更は次の更新から反映されます。この設定は、このOAuth2クライアントを使う全員に適用されます。</span>
        </>
      }
      confirmLabel="変更する"
      confirmVariant="primary"
      onConfirm={handleConfirm}
      isPending={change.isPending}
      error={change.error}
    >
      <RadioGroup
        aria-label="リフレッシュトークンの更新方式"
        value={selected}
        onValueChange={(value) => setSelected(value as OAuthRefreshTokenPolicy)}
        className="flex flex-col gap-3"
      >
        <div className="flex items-start gap-2">
          <RadioGroupItem id="oauth-client-policy-rotate" value="rotate" className="mt-1" />
          <div>
            <Label htmlFor="oauth-client-policy-rotate">毎回更新</Label>
            <p className="text-xs text-muted-foreground">更新のたびに、新しいリフレッシュトークンを発行します。既定の方式です。</p>
          </div>
        </div>
        <div className="flex items-start gap-2">
          <RadioGroupItem id="oauth-client-policy-reuse" value="reuse" className="mt-1" />
          <div>
            <Label htmlFor="oauth-client-policy-reuse">固定</Label>
            <p className="text-xs text-muted-foreground">リフレッシュトークンを変えずに使い続けます。</p>
          </div>
        </div>
      </RadioGroup>
      {selected === 'reuse' && (
        <p className="mt-2 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">{REUSE_POLICY_WARNING}</p>
      )}
      {state.is_confidential === true && (
        <p className="mt-2 text-xs text-muted-foreground">機密のOAuth2クライアントは、設定にかかわらず常に固定です。</p>
      )}
    </ConfirmActionDialog>
  )
}
