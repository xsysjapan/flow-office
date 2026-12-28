import { Fragment, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { ApiError } from '../../api/client'
import type { McpLinkRequestScope } from '../../api/types'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { TrustOAuthClientDialog } from '../../components/OAuthClientTrustDialogs/OAuthClientTrustDialogs'
import { Checkbox } from '../../components/ui/checkbox'
import { useAuthorizeMcpLink, useMcpLinkRequest } from '../../hooks/useIntegrations'
import { trustBasisLine } from '../../utils/oauthClientState'
import { scopeNote } from './integrationScopes'

/** 未信頼のOAuth2クライアントでは更新系を選べない。必須は常にON・外せない。 */
function isScopeSelectable(scope: McpLinkRequestScope, trusted: boolean): boolean {
  return !scope.required && (trusted || !scope.write)
}

/** 選べるスコープ(必須・無効を除く)の key 一覧。「すべて選択」の対象。 */
function selectableScopeKeys(scopes: McpLinkRequestScope[], trusted: boolean): string[] {
  return scopes.filter((scope) => isScopeSelectable(scope, trusted)).map((scope) => scope.key)
}

/** 実際に許可するスコープ(必須 + 選んだもの。無効なものは除く)。 */
function effectiveScopeKeys(scopes: McpLinkRequestScope[], trusted: boolean, chosen: string[]): string[] {
  return scopes
    .filter((scope) => scope.required || (isScopeSelectable(scope, trusted) && chosen.includes(scope.key)))
    .map((scope) => scope.key)
}

/** バッジの表示。ブロック中は信頼の状態にかかわらず「ブロック中」、それ以外は「信頼済み」「未信頼」。 */
function stateBadge(trusted: boolean, blocked: boolean): { label: string; tone: 'success' | 'warning' | 'danger' } {
  if (blocked) return { label: 'ブロック中', tone: 'danger' }
  if (trusted) return { label: '信頼済み', tone: 'success' }
  return { label: '未信頼', tone: 'warning' }
}

/**
 * UC-I004: AIアプリからのSSO承認によるMCP連携の許可画面。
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
  const [chosen, setChosen] = useState<string[]>([])
  const [trustOpen, setTrustOpen] = useState(false)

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
    redirect_uris: redirectUris,
    client_state: clientState,
    is_client_trusted: isClientTrusted,
    is_client_blocked: isClientBlocked,
    scopes,
    cancel_url: cancelUrl,
  } = data.data
  const badge = stateBadge(clientState.trusted, isClientBlocked)
  const basisLine = trustBasisLine(clientState)
  const selectableKeys = selectableScopeKeys(scopes, isClientTrusted)
  const allSelected = selectableKeys.length > 0 && selectableKeys.every((key) => chosen.includes(key))
  const effective = effectiveScopeKeys(scopes, isClientTrusted, chosen)

  const toggleScope = (key: string) => {
    setChosen((prev) => (prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key]))
  }

  const toggleAll = () => {
    setChosen(allSelected ? [] : selectableKeys)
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
      <p className="mb-2 text-sm text-foreground">このOAuth2クライアントが、あなたのflow-officeに接続しようとしています。</p>
      <div className="mb-2 flex flex-wrap items-start gap-2">
        <div className="flex min-w-0 flex-1 flex-col gap-1">
          <span className="text-xs text-muted-foreground">リダイレクトURL</span>
          {redirectUris.map((url) => (
            <span key={url} className="break-all font-mono text-sm text-foreground">
              {url}
            </span>
          ))}
        </div>
        <Badge tone={badge.tone}>{badge.label}</Badge>
      </div>
      <p className="mb-2 text-sm text-muted-foreground">
        名乗っている名前: <span className="text-foreground">{clientName}</span>
      </p>
      {basisLine ? (
        <p className="mb-2 text-sm text-foreground">信頼の根拠: {basisLine}</p>
      ) : (
        !clientState.recorded &&
        clientState.trusted && <p className="mb-2 text-sm text-foreground">自動信頼ルールに一致しているため、信頼済みとして扱われます。</p>
      )}
      <p className="mb-2 text-xs text-muted-foreground">
        名乗っている名前はOAuth2クライアントが自己申告したものです。リダイレクトURLに心当たりがなければ「キャンセル」してください。
      </p>

      {isClientBlocked ? (
        <div className="mb-4 flex flex-col gap-2 rounded-md border border-destructive/40 bg-destructive/10 p-3">
          <p className="text-sm text-foreground">このOAuth2クライアントはブロックされています。管理者に連絡してください。</p>
          <p className="text-xs text-muted-foreground">ブロックはOAuth2クライアントごとの設定で、解除できるのは管理者だけです。</p>
        </div>
      ) : (
        <>
          {!isClientTrusted && (
            <div className="mb-4 flex flex-col gap-3 rounded-md border border-warning/40 bg-warning/10 p-3">
              <p className="text-sm text-foreground">
                未信頼のOAuth2クライアントは参照のみ使えます。信頼すると、打刻・下書き作成などの更新操作も使えます。
              </p>
              <div>
                <Button variant="secondary" onClick={() => setTrustOpen(true)}>
                  このOAuth2クライアントを信頼する
                </Button>
              </div>
            </div>
          )}

          <fieldset className="mb-4">
            <div className="mb-2 flex items-center justify-between">
              <legend className="text-sm font-medium text-foreground">許可する操作</legend>
              <label className="flex items-center gap-2 text-sm text-foreground">
                <Checkbox checked={allSelected} disabled={selectableKeys.length === 0} onCheckedChange={toggleAll} />
                すべて選択
              </label>
            </div>
            <div className="grid gap-2">
              {scopes.map((scope) => {
                const selectable = isScopeSelectable(scope, isClientTrusted)
                const checked = scope.required || (selectable && chosen.includes(scope.key))
                const note = scopeNote(scope.key)
                return (
                  <Fragment key={scope.key}>
                    <label className="flex items-center gap-2 text-sm text-foreground">
                      <Checkbox checked={checked} disabled={!selectable} onCheckedChange={() => toggleScope(scope.key)} />
                      <span>
                        {scope.label}
                        {scope.required && <span className="ml-2 text-xs text-muted-foreground">(必須・外せません)</span>}
                        {!scope.required && !selectable && (
                          <span className="ml-2 text-xs text-muted-foreground">(未信頼のため選べません)</span>
                        )}
                      </span>
                    </label>
                    {note && <p className="ml-6 text-xs text-warning">{note}</p>}
                  </Fragment>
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
        </>
      )}

      {trustOpen && <TrustOAuthClientDialog state={clientState} request={request} onClose={() => setTrustOpen(false)} />}

      <div className="flex justify-end gap-2">
        <Button variant="secondary" onClick={() => window.location.assign(cancelUrl)}>
          キャンセル
        </Button>
        {!isClientBlocked && (
          <Button isLoading={authorize.isPending} onClick={handleAuthorize}>
            許可する
          </Button>
        )}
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
