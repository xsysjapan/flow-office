import { Fragment, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useAuth } from '../../auth/useAuth'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { CopyableValue } from '../../components/CopyableValue/CopyableValue'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { StepWizard, type WizardStep } from '../../components/StepWizard/StepWizard'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import {
  RefreshPolicyDialog,
  TrustOAuthClientDialog,
  UntrustOAuthClientDialog,
} from '../../components/OAuthClientTrustDialogs/OAuthClientTrustDialogs'
import { Checkbox } from '../../components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../../components/ui/dropdown-menu'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { RadioGroup, RadioGroupItem } from '../../components/ui/radio-group'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import type { ApplicationIntegration, IntegrationClientType, IntegrationScopeType, OAuthClientState } from '../../api/types'
import {
  useDisableIntegration,
  useEnableIntegration,
  useGrantableScopes,
  useMyIntegrations,
  useReissueIntegrationToken,
  useRegisterIntegration,
  useRevokeIntegration,
} from '../../hooks/useIntegrations'
import { getMcpEndpointUrl } from '../../lib/mcpEndpoint'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import { isReusePolicy, refreshPolicyLabel, trustLabel } from '../../utils/oauthClientState'
import { GUIDE_NOTICE, getEmployeeGuide, type GuideStep, type ServiceKey } from './aiConnectGuides'
import { IntegrationScopeDialog } from './IntegrationScopeDialog'
import { SCOPE_LABELS, scopeNote, visibleSelectableScopes } from './integrationScopes'

const CLIENT_TYPE_LABELS: Record<IntegrationClientType, string> = {
  api_client: 'APIクライアント',
  mcp_client: 'MCPクライアント(Claude等)',
  ai_application: 'AIアプリケーション',
  external_application: '外部アプリケーション',
}

// 一覧の種別表示。SSO承認で成立したMCP連携(mcp_client)は「MCP連携」と表示し、再発行は出さない。
const LIST_CLIENT_TYPE_LABELS: Record<IntegrationClientType, string> = {
  ...CLIENT_TYPE_LABELS,
  mcp_client: 'MCP連携',
}

/** 「連携を始める」の入口。個人トークン以外はAIサービスの手順(getEmployeeGuide)を開く。 */
type EntryKey = ServiceKey | 'personal'

const ENTRY_OPTIONS: Array<{ value: EntryKey; label: string; dialogTitle: string }> = [
  { value: 'claude', label: 'Claude', dialogTitle: 'Claudeと連携する' },
  { value: 'chatgpt', label: 'ChatGPT', dialogTitle: 'ChatGPTと連携する' },
  { value: 'muse', label: 'Muse(実験的)', dialogTitle: 'Museと連携する' },
  { value: 'personal', label: '自分で作ったアプリ・個人トークン', dialogTitle: '個人トークンを発行する' },
]

/** 複数行で表示するコピー値(依頼文)。aiConnectGuides.tsのcopyValuesのlabelで指定する。 */
const MULTILINE_COPY_LABELS: readonly string[] = ['Museに送る依頼文']

/** 管理者向け「AI連携の設定」を開ける権限。 */
const ADMIN_SETTINGS_PERMISSION = 'system_settings.read'

const INTEGRATION_STATUS_TONE: Record<'active' | 'disabled', 'success' | 'neutral'> = {
  active: 'success',
  disabled: 'neutral',
}

const INTEGRATION_STATUS_LABELS: Record<'active' | 'disabled', string> = {
  active: '有効',
  disabled: '無効',
}

/** 一覧の接続日(created_at)を日付で表示する。値が無いときは「-」。 */
function formatConnectedDate(value: string | null): string {
  return value ? new Date(value).toLocaleDateString('ja-JP') : '-'
}

/**
 * UC-I001〜UC-I003: 本人が自分専用のAPI・MCP連携(Claude等のAIアプリやAPIからの操作用)を
 * 入口から選んで開通させ、連携中の一覧から無効化・有効化・削除する。個人トークンの発行・再発行も含む。
 * 連携の登録・再発行・無効化・削除自体は連携トークンではなく本人の通常ログインセッションで行う
 * (docs/25-usecases-integrations-mcp.md)。
 * 「削除」は内部の失効(revoke)で、元に戻せず一覧から消える。「無効」は有効化で元に戻せる。
 */
export function MyIntegrationsPage() {
  const { user } = useAuth()
  const { data: integrations, isLoading, error } = useMyIntegrations()
  const reissueToken = useReissueIntegrationToken()
  // 削除(画面上の名称)= 内部の失効(revoke)。hook名は内部名のまま。
  const deleteIntegration = useRevokeIntegration()
  const disableIntegration = useDisableIntegration()
  const enableIntegration = useEnableIntegration()

  const [entry, setEntry] = useState<EntryKey | null>(null)
  // 「次へ」で開いた入口。null のときは開通ウィザードを閉じている。
  const [wizardEntry, setWizardEntry] = useState<EntryKey | null>(null)
  const [issuedToken, setIssuedToken] = useState<{ integrationId: string; token: string } | null>(null)
  // 行内の「⋯」メニューから開く再発行・削除の確認ダイアログの対象
  const [reissueTarget, setReissueTarget] = useState<ApplicationIntegration | null>(null)
  const [deleteTarget, setDeleteTarget] = useState<ApplicationIntegration | null>(null)
  // 行内の「⋯」メニューから開く「許可する操作を変更」ダイアログの対象
  const [scopeTarget, setScopeTarget] = useState<ApplicationIntegration | null>(null)
  // 行内の「⋯」メニューから開く「信頼を変える」「更新用の鍵の扱いを変える」ダイアログの対象(OAuth2クライアントの状態)
  const [clientAction, setClientAction] = useState<{ kind: 'trust' | 'policy'; state: OAuthClientState } | null>(null)

  const closeReissueDialog = () => {
    reissueToken.reset()
    setReissueTarget(null)
  }

  const handleReissue = () => {
    const target = reissueTarget
    if (!target) return
    reissueToken.mutate(target.id, {
      onSuccess: (result) => {
        notify.success('トークンを再発行しました')
        setIssuedToken({ integrationId: result.integration.id, token: result.token })
        closeReissueDialog()
      },
    })
  }

  const closeDeleteDialog = () => {
    deleteIntegration.reset()
    setDeleteTarget(null)
  }

  const handleDelete = () => {
    const target = deleteTarget
    if (!target) return
    deleteIntegration.mutate(target.id, {
      onSuccess: () => {
        notify.success(`${target.client_name}を削除しました`)
        closeDeleteDialog()
      },
    })
  }

  // 無効化・有効化は確認なしで即時実行する(元に戻せるため)。
  const handleDisable = (target: ApplicationIntegration) => {
    disableIntegration.mutate(target.id, {
      onSuccess: () => notify.success(`${target.client_name}を無効化しました`),
    })
  }

  const handleEnable = (target: ApplicationIntegration) => {
    enableIntegration.mutate(target.id, {
      onSuccess: () => notify.success(`${target.client_name}を有効化しました`),
    })
  }

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="連携一覧の取得に失敗しました。" />

  const list = integrations ?? []
  // 無効化・有効化の失敗は一覧の上に出す(確認ダイアログを開いていないため)。
  const toggleError = disableIntegration.error ?? enableIntegration.error
  const wizardOption = ENTRY_OPTIONS.find((option) => option.value === wizardEntry)

  const closeWizard = () => setWizardEntry(null)

  return (
    <Card title="API・MCP連携">
      {issuedToken && (
        <div className="mb-4 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          アクセストークン(一度のみ表示・必ずこの場でコピーしてください):
          <div className="mt-1 break-all font-mono font-semibold">{issuedToken.token}</div>
        </div>
      )}

      <section aria-labelledby="ai-connect-start-heading" className="mb-6 flex flex-col gap-3 border-b pb-6">
        <h3 id="ai-connect-start-heading" className="text-sm font-semibold text-foreground">
          連携を始める
        </h3>
        <p className="text-sm text-muted-foreground">どのアプリ・APIとつなぎますか?</p>
        <RadioGroup
          aria-label="連携するアプリ"
          value={entry ?? ''}
          onValueChange={(value) => setEntry(value as EntryKey)}
          className="grid gap-2 sm:grid-cols-2"
        >
          {ENTRY_OPTIONS.map((option) => (
            <label key={option.value} className="flex items-center gap-2 text-sm text-foreground">
              <RadioGroupItem value={option.value} />
              {option.label}
            </label>
          ))}
        </RadioGroup>
        <div>
          <Button disabled={entry === null} onClick={() => setWizardEntry(entry)}>
            次へ
          </Button>
        </div>
      </section>

      <section aria-labelledby="ai-connect-list-heading" className="flex flex-col gap-3">
        <h3 id="ai-connect-list-heading" className="text-sm font-semibold text-foreground">
          連携中のアプリ
        </h3>
        {toggleError && <ErrorMessage error={toggleError} />}
        {list.length === 0 ? (
          <EmptyState title="まだ連携していません。上の「連携を始める」から始めてください" />
        ) : (
          /*
            表の最小幅。列の最小幅の合計: 名称 192 + 種別 約104 + 許可された操作 224 + 状態 約72 + 接続日 約96 + 最終利用 約160 + 操作 約56 = 約904px を
            920pxに丸めた。狭い画面では表内を横スクロールにし、許可された操作の列が1文字ずつ折れないようにする。
          */
          <Table className="min-w-[920px]">
            <TableHeader>
              <TableRow>
                <TableHead className="whitespace-normal min-w-48">名称</TableHead>
                <TableHead>種別</TableHead>
                <TableHead className="whitespace-normal min-w-56">許可された操作</TableHead>
                <TableHead>状態</TableHead>
                <TableHead>接続日</TableHead>
                <TableHead>最終利用</TableHead>
                <TableHead>操作</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {list.map((integration) => (
                <TableRow key={integration.id}>
                  <TableCell className="whitespace-normal min-w-48 font-medium text-foreground">
                    {integration.client_name}
                    {integration.oauth_client && <OAuthClientStateSummary state={integration.oauth_client} />}
                  </TableCell>
                  <TableCell className="text-muted-foreground">{LIST_CLIENT_TYPE_LABELS[integration.client_type]}</TableCell>
                  <TableCell className="whitespace-normal min-w-56 text-muted-foreground">
                    {(integration.scopes ?? []).map((scope) => SCOPE_LABELS[scope] ?? scope).join(' / ') || '-'}
                  </TableCell>
                  <TableCell>
                    <Badge tone={INTEGRATION_STATUS_TONE[integration.status === 'disabled' ? 'disabled' : 'active']}>
                      {INTEGRATION_STATUS_LABELS[integration.status === 'disabled' ? 'disabled' : 'active']}
                    </Badge>
                  </TableCell>
                  <TableCell className="text-muted-foreground">{formatConnectedDate(integration.created_at)}</TableCell>
                  <TableCell className="text-muted-foreground">
                    {integration.last_used_at ? new Date(integration.last_used_at).toLocaleString('ja-JP') : '未使用'}
                  </TableCell>
                  <TableCell>
                    <IntegrationRowMenu
                      integration={integration}
                      canReissue={integration.client_type !== 'mcp_client'}
                      clientState={integration.oauth_client ?? null}
                      onChangeTrust={(state) => setClientAction({ kind: 'trust', state })}
                      onChangePolicy={(state) => setClientAction({ kind: 'policy', state })}
                      onDisable={() => handleDisable(integration)}
                      onEnable={() => handleEnable(integration)}
                      onChangeScopes={() => setScopeTarget(integration)}
                      onReissue={() => {
                        reissueToken.reset()
                        setReissueTarget(integration)
                      }}
                      onDelete={() => {
                        deleteIntegration.reset()
                        setDeleteTarget(integration)
                      }}
                    />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </section>

      <Dialog
        open={wizardEntry !== null}
        onOpenChange={(open) => {
          if (!open) closeWizard()
        }}
      >
        <DialogContent>
          {wizardOption && wizardEntry && (
            <>
              <DialogHeader>
                <DialogTitle>{wizardOption.dialogTitle}</DialogTitle>
                <DialogDescription>手順に沿って進めてください。</DialogDescription>
              </DialogHeader>
              {wizardEntry === 'personal' ? (
                <PersonalTokenWizard onFinish={closeWizard} />
              ) : (
                <ServiceWizard
                  service={wizardEntry}
                  canOpenAdminSettings={user?.effective_permissions?.includes(ADMIN_SETTINGS_PERMISSION) ?? false}
                  onFinish={closeWizard}
                />
              )}
            </>
          )}
        </DialogContent>
      </Dialog>

      {scopeTarget && (
        <IntegrationScopeDialog
          key={scopeTarget.id}
          integration={scopeTarget}
          onClose={() => setScopeTarget(null)}
        />
      )}

      {clientAction?.kind === 'trust' &&
        (clientAction.state.trusted ? (
          <UntrustOAuthClientDialog state={clientAction.state} onClose={() => setClientAction(null)} />
        ) : (
          <TrustOAuthClientDialog state={clientAction.state} onClose={() => setClientAction(null)} />
        ))}
      {clientAction?.kind === 'policy' && (
        <RefreshPolicyDialog
          key={clientAction.state.client_id}
          state={clientAction.state}
          onClose={() => setClientAction(null)}
        />
      )}

      <ConfirmActionDialog
        open={reissueTarget !== null}
        onOpenChange={(open) => {
          if (!open) closeReissueDialog()
        }}
        title="トークンを再発行しますか?"
        description="再発行すると今のトークンは使えなくなります。"
        confirmLabel="再発行する"
        isPending={reissueToken.isPending}
        error={reissueToken.error}
        onConfirm={handleReissue}
      />

      <ConfirmActionDialog
        open={deleteTarget !== null}
        onOpenChange={(open) => {
          if (!open) closeDeleteDialog()
        }}
        title="連携を削除しますか?"
        description={
          deleteTarget
            ? `「${deleteTarget.client_name}」を削除します。削除すると元に戻せません。必要な場合は新しく連携し直してください。一時的に止めるだけなら「無効化」を使ってください。`
            : ''
        }
        confirmLabel="削除する"
        isPending={deleteIntegration.isPending}
        error={deleteIntegration.error}
        onConfirm={handleDelete}
      />
    </Card>
  )
}

/** 手順1つ分の本文。段落・コピーできる値(接続用URL・redirect URI・依頼文)を並べる。 */
function GuideStepContent({ step, extra }: { step: GuideStep; extra?: ReactNode }) {
  return (
    <div className="flex flex-col gap-3">
      {step.body.map((paragraph, index) => (
        <p key={index}>{paragraph}</p>
      ))}
      {extra}
      {step.copyValues?.map((copy) => (
        <CopyableValue
          key={copy.label}
          label={copy.label}
          value={copy.value}
          multiline={MULTILINE_COPY_LABELS.includes(copy.label)}
        />
      ))}
    </div>
  )
}

/** Claude・ChatGPT・Museの社員向け開通ウィザード。手順の文言はaiConnectGuides.tsから取る。 */
function ServiceWizard({
  service,
  canOpenAdminSettings,
  onFinish,
}: {
  service: ServiceKey
  canOpenAdminSettings: boolean
  onFinish: () => void
}) {
  const guide = getEmployeeGuide(service, { mcpUrl: getMcpEndpointUrl() })
  // 管理者ページへの導線は、管理者が組織にコネクターを登録する前提のサービス(Claude・ChatGPT)の最初の手順だけに出す。
  const steps: WizardStep[] = guide.map((step, index) => ({
    title: step.title,
    content: (
      <GuideStepContent
        step={step}
        extra={
          index === 0 && canOpenAdminSettings && service !== 'muse' ? (
            <Link to="/admin/ai-connect" className="text-sm font-medium text-primary underline-offset-4 hover:underline">
              AI連携の設定を開く
            </Link>
          ) : undefined
        }
      />
    ),
  }))

  return (
    <div className="flex flex-col gap-4">
      <p className="text-xs text-muted-foreground">{GUIDE_NOTICE}</p>
      <StepWizard steps={steps} onFinish={onFinish} />
    </div>
  )
}

/**
 * 個人トークン(自分で作ったアプリ用)の発行ウィザード。
 * 1 種別・名称・用途 / 2 許可する操作 / 3 確認して発行。発行成功でトークンを一度だけ表示し、閉じると二度と表示しない。
 * ダイアログを閉じるとウィザードごと破棄されるため、トークンは画面に残らない。
 */
function PersonalTokenWizard({ onFinish }: { onFinish: () => void }) {
  const registerIntegration = useRegisterIntegration()
  // 付与できるスコープだけを選択肢に出す。取得中・失敗時は選択肢を出さない(全スコープを出さない)。
  const grantableScopes = useGrantableScopes()
  const selectableScopes = visibleSelectableScopes(grantableScopes.data ?? [])

  const [clientType, setClientType] = useState<IntegrationClientType>('api_client')
  const [clientName, setClientName] = useState('')
  const [purpose, setPurpose] = useState('')
  const [scopes, setScopes] = useState<IntegrationScopeType[]>([])
  const [issued, setIssued] = useState<{ name: string; token: string } | null>(null)
  // 発行後は入力内容と発行結果を食い違わせないため、項目を変えられないようにする
  const locked = issued !== null

  const toggleScope = (scope: IntegrationScopeType) => {
    setScopes((prev) => (prev.includes(scope) ? prev.filter((s) => s !== scope) : [...prev, scope]))
  }

  const handleIssue = () => {
    const registeredName = clientName
    registerIntegration.mutate(
      { client_type: clientType, client_name: clientName, purpose: purpose || undefined, scopes },
      {
        onSuccess: (result) => {
          notify.success(`${registeredName}を登録しました`)
          setIssued({ name: registeredName, token: result.token })
        },
      },
    )
  }

  // 422の項目エラーは確認欄(手順3)に項目名つきで出す。キー付きで項目に対応しないものだけをErrorMessageに渡す。
  const registerErrors = fieldErrors(registerIntegration.error, [
    'client_type',
    'client_name',
    'purpose',
    'scopes',
    'scopes.*',
  ])
  const fieldMessages = [
    { label: '種別', message: registerErrors.of('client_type') },
    { label: '名称', message: registerErrors.of('client_name') },
    { label: '用途', message: registerErrors.of('purpose') },
    ...registerErrors.ofAny('scopes').map((message) => ({ label: '許可する操作', message })),
  ].filter((item): item is { label: string; message: string } => item.message !== undefined)

  const steps: WizardStep[] = [
    {
      title: '種別・名称・用途',
      content: (
        <div className="flex flex-col gap-3">
          <FormField label="種別" htmlFor="integration-form-type" required>
            <NativeSelect
              id="integration-form-type"
              value={clientType}
              disabled={locked}
              onChange={(e) => setClientType(e.target.value as IntegrationClientType)}
            >
              {/* MCP連携はAIサービスからのSSO承認で作るため、手動登録の種別には出さない */}
              {Object.entries(CLIENT_TYPE_LABELS)
                .filter(([value]) => value !== 'mcp_client')
                .map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
            </NativeSelect>
          </FormField>
          <FormField label="名称" htmlFor="integration-form-name" required>
            <Input
              id="integration-form-name"
              value={clientName}
              disabled={locked}
              onChange={(e) => setClientName(e.target.value)}
              placeholder="例: Claude Desktop"
            />
          </FormField>
          <FormField label="用途(任意)" htmlFor="integration-form-purpose">
            <Input
              id="integration-form-purpose"
              value={purpose}
              disabled={locked}
              onChange={(e) => setPurpose(e.target.value)}
              placeholder="例: 月次勤怠の下書き作成をClaudeに依頼する"
            />
          </FormField>
        </div>
      ),
    },
    {
      title: '許可する操作',
      content: grantableScopes.isPending ? (
        <LoadingState label="付与できる操作を読み込み中..." />
      ) : grantableScopes.isError ? (
        <ErrorMessage error={grantableScopes.error} fallback="付与できる操作を取得できませんでした。" />
      ) : (
        <fieldset className="flex flex-col gap-3">
          <div className="flex items-center justify-between">
            <legend className="text-sm font-medium text-foreground">許可する操作</legend>
            <label className="flex items-center gap-2 text-sm text-foreground">
              <Checkbox
                disabled={locked || selectableScopes.length === 0}
                checked={selectableScopes.length > 0 && scopes.length === selectableScopes.length}
                onCheckedChange={() =>
                  setScopes(scopes.length === selectableScopes.length ? [] : selectableScopes.map((s) => s.value))
                }
              />
              すべて選択
            </label>
          </div>
          <p className="text-xs text-muted-foreground">
            自分のプロフィール参照は常に許可されます。承認は、承認者本人の連携だけで行えます。他人の勤怠閲覧・組織設定の変更は、この連携では行えません。
          </p>
          <div className="grid gap-2 sm:grid-cols-2">
            {selectableScopes.map((scope) => {
              const note = scopeNote(scope.value)
              return (
                <Fragment key={scope.value}>
                  <label className="flex items-center gap-2 text-sm text-foreground">
                    <Checkbox
                      disabled={locked}
                      checked={scopes.includes(scope.value)}
                      onCheckedChange={() => toggleScope(scope.value)}
                    />
                    {scope.label}
                  </label>
                  {note && <p className="ml-6 text-xs text-warning sm:col-span-2">{note}</p>}
                </Fragment>
              )
            })}
          </div>
        </fieldset>
      ),
    },
    {
      title: '確認して発行',
      content: (
        <div className="flex flex-col gap-4">
          {issued ? (
            <>
              <p className="text-sm text-foreground">連携を発行しました。</p>
              <CopyableValue label="アクセストークン" value={issued.token} />
              <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
                一度のみ表示・必ずこの場でコピーしてください。閉じると二度と表示されません。
              </div>
            </>
          ) : (
            <>
              <dl className="grid gap-2 text-sm sm:grid-cols-[8rem_1fr]">
                <dt className="text-muted-foreground">種別</dt>
                <dd className="text-foreground">{CLIENT_TYPE_LABELS[clientType]}</dd>
                <dt className="text-muted-foreground">名称</dt>
                <dd className="text-foreground">{clientName || '未入力'}</dd>
                <dt className="text-muted-foreground">用途</dt>
                <dd className="text-foreground">{purpose || '未入力'}</dd>
                <dt className="text-muted-foreground">許可する操作</dt>
                <dd className="text-foreground">
                  {scopes.length > 0 ? scopes.map((scope) => SCOPE_LABELS[scope]).join(' / ') : '未選択'}
                </dd>
              </dl>
              {fieldMessages.length > 0 && (
                <div className="rounded-md border border-destructive/40 p-3 text-sm">
                  <p className="mb-2 text-foreground">入力内容に誤りがあります。「戻る」で該当の項目を直してから発行してください。</p>
                  <ul className="flex flex-col gap-1">
                    {fieldMessages.map((item, index) => (
                      <li key={index} className="text-destructive">
                        <span>{item.label}: </span>
                        <span>{item.message}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              {registerErrors.rest != null && <ErrorMessage error={registerErrors.rest} />}
              <div>
                <Button
                  isLoading={registerIntegration.isPending}
                  disabled={registerIntegration.isPending || !clientName || scopes.length === 0}
                  onClick={handleIssue}
                >
                  発行
                </Button>
              </div>
            </>
          )}
        </div>
      ),
    },
  ]

  return (
    <StepWizard
      steps={steps}
      onFinish={onFinish}
      canProceed={(stepIndex) => {
        if (stepIndex === 0) return clientName !== ''
        if (stepIndex === 1) return scopes.length > 0
        return issued !== null
      }}
    />
  )
}

/**
 * MCP連携の行の名称の下に出す、OAuth2クライアントの状態(信頼・ブロック・更新用の鍵の扱い)。
 * 列を増やさず、名称の列の中に縦に並べる(本文幅を使わない)。
 * 「入れ替えない」は注意の色で、鍵が漏れたときのリスクを短く添える。機密は「入れ替えない(機密)」。
 */
function OAuthClientStateSummary({ state }: { state: OAuthClientState }) {
  const reuse = isReusePolicy(state.refresh_token_policy, state.is_confidential)
  return (
    <div className="mt-1 flex flex-col items-start gap-1 text-xs font-normal">
      <div className="flex flex-wrap gap-1">
        <Badge tone={state.trusted ? 'success' : 'neutral'}>{trustLabel(state.trusted)}</Badge>
        {state.blocked && <Badge tone="danger">ブロック中</Badge>}
      </div>
      {state.blocked && (
        <span className="text-destructive">このOAuth2クライアントはブロックされているため、呼び出しできません。管理者に連絡してください。</span>
      )}
      <span className={reuse ? 'text-warning' : 'text-muted-foreground'}>
        更新用の鍵: {refreshPolicyLabel(state.refresh_token_policy, state.is_confidential)}
      </span>
      {reuse && (
        <span className="text-warning">更新用の鍵を入れ替えないため、鍵が漏れると気づかずに使われる恐れがあります。</span>
      )}
    </div>
  )
}

/**
 * 行末の「⋯」メニュー。有効な行は無効化・許可する操作の変更・トークン再発行・削除、
 * 無効な行は有効化・削除だけを出す。MCP連携の行には、どちらも「信頼を変える」「更新用の鍵の扱いを変える」を足す(誰でも変更できる)。項目を選ぶとメニューを閉じてから実行する
 * (削除・再発行の確認ダイアログをメニュー内に残さない)。
 */
function IntegrationRowMenu({
  integration,
  canReissue,
  clientState,
  onChangeTrust,
  onChangePolicy,
  onDisable,
  onEnable,
  onChangeScopes,
  onReissue,
  onDelete,
}: {
  integration: ApplicationIntegration
  canReissue: boolean
  /** MCP連携のOAuth2クライアントの状態。無ければ(個人トークン・client_id不明)信頼・更新用の鍵の項目は出さない。 */
  clientState: OAuthClientState | null
  onChangeTrust: (state: OAuthClientState) => void
  onChangePolicy: (state: OAuthClientState) => void
  onDisable: () => void
  onEnable: () => void
  onChangeScopes: () => void
  onReissue: () => void
  onDelete: () => void
}) {
  const [open, setOpen] = useState(false)
  const runAfterClose = (action: () => void) => (event: Event) => {
    event.preventDefault()
    setOpen(false)
    action()
  }
  const isDisabled = integration.status === 'disabled'

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary" aria-label={`${integration.client_name}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {isDisabled ? (
          <DropdownMenuItem onSelect={runAfterClose(onEnable)}>有効化する</DropdownMenuItem>
        ) : (
          <>
            <DropdownMenuItem onSelect={runAfterClose(onDisable)}>無効化する</DropdownMenuItem>
            <DropdownMenuItem onSelect={runAfterClose(onChangeScopes)}>許可する操作を変更</DropdownMenuItem>
            {canReissue && <DropdownMenuItem onSelect={runAfterClose(onReissue)}>トークン再発行</DropdownMenuItem>}
          </>
        )}
        {clientState && (
          <DropdownMenuItem onSelect={runAfterClose(() => onChangeTrust(clientState))}>信頼を変える</DropdownMenuItem>
        )}
        {clientState && clientState.is_confidential !== true && (
          <DropdownMenuItem onSelect={runAfterClose(() => onChangePolicy(clientState))}>更新用の鍵の扱いを変える</DropdownMenuItem>
        )}
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onDelete)}>
          削除する
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
