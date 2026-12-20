import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { ApiError } from '../../api/client'
import type { McpLinkRequestScope } from '../../api/types'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { Checkbox } from '../../components/ui/checkbox'
import { notify } from '../../lib/notify'
import { useAuthorizeMcpLink, useCertifyMcpLink, useMcpLinkRequest } from '../../hooks/useIntegrations'

/** 未検証クライアントでは更新系を選べない。必須は常にON・外せない。 */
function isScopeSelectable(scope: McpLinkRequestScope, verified: boolean): boolean {
  return !scope.required && (verified || !scope.write)
}

/** 選べるスコープ(必須・無効を除く)の key 一覧。「すべて選択」の対象。 */
function selectableScopeKeys(scopes: McpLinkRequestScope[], verified: boolean): string[] {
  return scopes.filter((scope) => isScopeSelectable(scope, verified)).map((scope) => scope.key)
}

/** 実際に許可するスコープ(必須 + 選んだもの。無効なものは除く)。 */
function effectiveScopeKeys(scopes: McpLinkRequestScope[], verified: boolean, chosen: string[]): string[] {
  return scopes
    .filter((scope) => scope.required || (isScopeSelectable(scope, verified) && chosen.includes(scope.key)))
    .map((scope) => scope.key)
}

/** バッジの表示。認定済みは組織の認定、それ以外で検証済みならmcpの検証(「検証済み」)、どちらも無ければ「未検証」。 */
function verificationBadge(verified: boolean, certifiedByOrg: boolean): { label: string; tone: 'success' | 'warning' } {
  if (certifiedByOrg) return { label: '認定済み', tone: 'success' }
  if (verified) return { label: '検証済み', tone: 'success' }
  return { label: '未検証', tone: 'warning' }
}

/**
 * UC-I004: AIクライアントからのSSO承認によるMCP連携の許可画面。
 * 署名付きrequest(クエリ)をbackendで検証した結果を表示し、本人が許可する操作を選ぶ。
 * 「許可する」でbackendが連携を成立させ、返された遷移先(mcp/のcallback)へブラウザを移動する。
 * 「キャンセル」はbackendが返したcancel_urlへ移動する(`access_denied`)。
 *
 * Pattern exception: ボタン文言に「許可する」を使う。
 * Reason: OAuthの同意画面の業務用語(一般的な同意画面の実装。変更セット20261220-ai-connector-mcp)。
 */
export function McpLinkPage() {
  const [searchParams] = useSearchParams()
  const request = searchParams.get('request')
  const { data, isLoading, error } = useMcpLinkRequest(request)
  const authorize = useAuthorizeMcpLink()
  const certify = useCertifyMcpLink()
  const [chosen, setChosen] = useState<string[]>([])
  const [certifyOpen, setCertifyOpen] = useState(false)

  if (!request) {
    return <InvalidRequest />
  }
  if (isLoading) return <LoadingState />
  if (error) {
    if (error instanceof ApiError && error.status === 422) return <InvalidRequest />
    return <ErrorMessage error={error} fallback="許可内容を取得できませんでした。" />
  }
  if (!data) return <LoadingState />

  const {
    client_name: clientName,
    verified,
    certified_by_org: certifiedByOrg,
    can_certify: canCertify,
    redirect_host: redirectHost,
    scopes,
    cancel_url: cancelUrl,
  } = data.data
  const selectableKeys = selectableScopeKeys(scopes, verified)
  const allSelected = selectableKeys.length > 0 && selectableKeys.every((key) => chosen.includes(key))
  const effective = effectiveScopeKeys(scopes, verified, chosen)

  const toggleScope = (key: string) => {
    setChosen((prev) => (prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key]))
  }

  const toggleAll = () => {
    setChosen(allSelected ? [] : selectableKeys)
  }

  const handleCertify = async () => {
    await certify.mutateAsync({ request })
    notify.success('このアプリの利用を組織で認めました', { description: '更新操作も選べるようになりました。' })
  }

  const handleAuthorize = () => {
    authorize.mutate(
      { request, scopes: effective },
      {
        onSuccess: (result) => {
          window.location.assign(result.data.redirect_url)
        },
      },
    )
  }

  return (
    <Card title="AI連携の許可">
      <p className="mb-2 text-sm text-foreground">
        「{clientName}」があなたのflow-officeに接続しようとしています。
      </p>
      <p className="mb-2 flex items-center gap-2 text-sm text-foreground">
        <span>接続元: {redirectHost}</span>
        <Badge tone={verificationBadge(verified, certifiedByOrg).tone}>
          {verificationBadge(verified, certifiedByOrg).label}
        </Badge>
      </p>
      <p className="mb-2 text-xs text-muted-foreground">
        名称は接続先が自己申告したものです。心当たりがなければ「キャンセル」してください。
      </p>
      {!verified && (
        <div className="mb-4 flex flex-col gap-3 rounded-md border border-warning/40 bg-warning/10 p-3">
          <p className="text-sm text-foreground">
            未検証のアプリは参照のみ使えます。管理者が認定すると、打刻・下書き作成などの更新操作も使えます。
          </p>
          {canCertify && (
            <div>
              <Button variant="secondary" onClick={() => setCertifyOpen(true)}>
                組織でこのアプリの利用を認める
              </Button>
            </div>
          )}
        </div>
      )}

      <fieldset className="mb-4">
        <div className="mb-2 flex items-center justify-between">
          <legend className="text-sm font-medium text-foreground">許可する操作</legend>
          <label className="flex items-center gap-2 text-sm text-foreground">
            <Checkbox
              checked={allSelected}
              disabled={selectableKeys.length === 0}
              onCheckedChange={toggleAll}
            />
            すべて選択
          </label>
        </div>
        <div className="grid gap-2">
          {scopes.map((scope) => {
            const selectable = isScopeSelectable(scope, verified)
            const checked = scope.required || (selectable && chosen.includes(scope.key))
            return (
              <label key={scope.key} className="flex items-center gap-2 text-sm text-foreground">
                <Checkbox
                  checked={checked}
                  disabled={!selectable}
                  onCheckedChange={() => toggleScope(scope.key)}
                />
                <span>
                  {scope.label}
                  {scope.required && <span className="ml-2 text-xs text-muted-foreground">(必須・外せません)</span>}
                  {!scope.required && !selectable && (
                    <span className="ml-2 text-xs text-muted-foreground">(未検証のため選べません)</span>
                  )}
                </span>
              </label>
            )
          })}
        </div>
      </fieldset>

      <ul className="mb-4 list-disc pl-5 text-xs text-muted-foreground">
        <li>他の社員の勤怠・承認・設定には一切アクセスできません。</li>
        <li>許可した内容はAIサービスに送られます。</li>
        <li>いつでも「API・MCP連携」画面から停止できます。</li>
      </ul>

      {authorize.error != null && <ErrorMessage error={authorize.error} fallback="許可に失敗しました。" />}

      <ConfirmActionDialog
        open={certifyOpen}
        onOpenChange={(open) => {
          setCertifyOpen(open)
          if (!open) certify.reset()
        }}
        title="組織でこのアプリの利用を認めますか?"
        description={
          <>
            <span className="block">接続先: {redirectHost}</span>
            <span className="block">名前: {clientName}(接続先が自己申告した名称です)</span>
            <span className="mt-2 block">この操作で、全社員がこのアプリの更新操作を許可できるようになります。</span>
          </>
        }
        confirmLabel="利用を認める"
        confirmVariant="primary"
        onConfirm={handleCertify}
        isPending={certify.isPending}
        error={certify.error}
      />

      <div className="flex justify-end gap-2">
        <Button variant="secondary" onClick={() => window.location.assign(cancelUrl)}>
          キャンセル
        </Button>
        <Button isLoading={authorize.isPending} onClick={handleAuthorize}>
          許可する
        </Button>
      </div>
    </Card>
  )
}

function InvalidRequest() {
  return (
    <Card title="AI連携の許可">
      <p className="text-sm text-foreground">
        この許可リクエストは無効か、有効期限が切れています。AIサービス側からもう一度接続を開始してください。
      </p>
    </Card>
  )
}
