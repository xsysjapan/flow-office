import { useState } from 'react'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { Checkbox } from '../../components/ui/checkbox'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../../components/ui/dropdown-menu'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import type { ApplicationIntegration, IntegrationClientType, IntegrationScopeType } from '../../api/types'
import { useMyIntegrations, useReissueIntegrationToken, useRegisterIntegration, useRevokeIntegration } from '../../hooks/useIntegrations'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'

const CLIENT_TYPE_LABELS: Record<IntegrationClientType, string> = {
  api_client: 'APIクライアント',
  mcp_client: 'MCPクライアント(Claude等)',
  ai_application: 'AIアプリケーション',
  external_application: '外部アプリケーション',
}

const SELECTABLE_SCOPES: Array<{ value: IntegrationScopeType; label: string }> = [
  { value: 'attendance:self:read', label: '自分の勤怠を閲覧する' },
  { value: 'attendance:self:clock', label: '自分の打刻を行う' },
  { value: 'attendance:self:draft', label: '自分の月次勤怠下書きを作成・編集する' },
  { value: 'attendance:self:update', label: '自分の日次勤怠を編集する' },
  { value: 'attendance:self:validate', label: '自分の月次勤怠下書きを検証する' },
  { value: 'attendance:self:submit', label: '自分の月次勤怠を提出する' },
  { value: 'leave:self:read', label: '自分の有給・特別休暇を閲覧する' },
  { value: 'leave:self:create', label: '自分の有給・特別休暇を申請する' },
  { value: 'schedule:self:read', label: '自分の勤務予定を閲覧する' },
  { value: 'approver:search', label: '承認者候補(氏名・所属)を検索する' },
  { value: 'report:self:import', label: '作業報告書を取り込む' },
]

// 一覧の種別表示。SSO承認で成立したMCP連携(mcp_client)は「MCP連携」と表示し、再発行は出さない。
const LIST_CLIENT_TYPE_LABELS: Record<IntegrationClientType, string> = {
  ...CLIENT_TYPE_LABELS,
  mcp_client: 'MCP連携',
}

const SCOPE_LABELS: Record<IntegrationScopeType, string> = {
  'profile:self:read': '自分のプロフィールを閲覧する',
  ...Object.fromEntries(SELECTABLE_SCOPES.map((s) => [s.value, s.label])),
} as Record<IntegrationScopeType, string>

/**
 * UC-I001〜UC-I003: 本人が自分専用のAPI・MCP連携(Claude等のAIアプリからの操作用)を
 * 登録・再発行・停止する。連携の登録・再発行・停止自体は連携トークンではなく本人の通常
 * ログインセッションで行う(docs/25-usecases-integrations-mcp.md)。
 *
 * Pattern exception: ボタン文言に「登録する」「新規登録」を使う。
 * Reason: docs/25-usecases-integrations-mcp.mdでAPI/MCP連携の操作自体が「登録・再発行・停止」
 * と定義されている業務用語のため(ui-interaction-patterns SKILL.md §2.7の例外)。
 */
export function MyIntegrationsPage() {
  const { data: integrations, isLoading, error } = useMyIntegrations()
  const registerIntegration = useRegisterIntegration()
  const reissueToken = useReissueIntegrationToken()

  const [isFormOpen, setIsFormOpen] = useState(false)
  const [clientType, setClientType] = useState<IntegrationClientType>('api_client')
  const [clientName, setClientName] = useState('')
  const [purpose, setPurpose] = useState('')
  const [scopes, setScopes] = useState<IntegrationScopeType[]>([])
  const [issuedToken, setIssuedToken] = useState<{ integrationId: string; token: string } | null>(null)
  const revokeIntegration = useRevokeIntegration()
  // 行内の「⋯」メニューから開く再発行・停止の確認ダイアログの対象
  const [reissueTarget, setReissueTarget] = useState<ApplicationIntegration | null>(null)
  const [revokeTarget, setRevokeTarget] = useState<ApplicationIntegration | null>(null)

  const toggleScope = (scope: IntegrationScopeType) => {
    setScopes((prev) => (prev.includes(scope) ? prev.filter((s) => s !== scope) : [...prev, scope]))
  }

  const resetForm = () => {
    setClientType('api_client')
    setClientName('')
    setPurpose('')
    setScopes([])
  }

  const handleRegister = () => {
    const registeredName = clientName
    registerIntegration.mutate(
      { client_type: clientType, client_name: clientName, purpose: purpose || undefined, scopes },
      {
        onSuccess: (result) => {
          notify.success(`${registeredName}を登録しました`)
          setIssuedToken({ integrationId: result.integration.id, token: result.token })
          resetForm()
          setIsFormOpen(false)
        },
      },
    )
  }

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

  const closeRevokeDialog = () => {
    revokeIntegration.reset()
    setRevokeTarget(null)
  }

  const handleRevoke = () => {
    const target = revokeTarget
    if (!target) return
    revokeIntegration.mutate(target.id, {
      onSuccess: () => {
        notify.success(`${target.client_name}を停止しました`)
        closeRevokeDialog()
      },
    })
  }

  // 登録フォームの項目の下に出す422のキー(許可する操作の一覧は`scopes.*`を一覧の下へ)。
  const registerErrors = fieldErrors(registerIntegration.error, [
    'client_type',
    'client_name',
    'purpose',
    'scopes',
    'scopes.*',
  ])

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="連携一覧の取得に失敗しました。" />

  const list = integrations ?? []

  return (
    <Card
      title="API・MCP連携"
      actions={
        <Button onClick={() => setIsFormOpen((v) => !v)} variant={isFormOpen ? 'secondary' : 'primary'}>
          {isFormOpen ? '閉じる' : '新規登録'}
        </Button>
      }
    >

      {issuedToken && (
        <div className="mb-4 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          アクセストークン(一度のみ表示・必ずこの場でコピーしてください):
          <div className="mt-1 break-all font-mono font-semibold">{issuedToken.token}</div>
        </div>
      )}

      {isFormOpen && (
        <div className="mb-6 rounded-md border border-border p-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <FormField label="種別" htmlFor="integration-form-type" required error={registerErrors.of('client_type')}>
              <NativeSelect
                id="integration-form-type"
                value={clientType}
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
            <FormField label="名称" htmlFor="integration-form-name" required error={registerErrors.of('client_name')}>
              <Input
                id="integration-form-name"
                value={clientName}
                onChange={(e) => setClientName(e.target.value)}
                placeholder="例: Claude Desktop"
              />
            </FormField>
          </div>
          <FormField label="用途(任意)" htmlFor="integration-form-purpose" error={registerErrors.of('purpose')}>
            <Input
              id="integration-form-purpose"
              value={purpose}
              onChange={(e) => setPurpose(e.target.value)}
              placeholder="例: 月次勤怠の下書き作成をClaudeに依頼する"
            />
          </FormField>

          <fieldset className="mb-4">
            <div className="mb-1.5 flex items-center justify-between">
              <legend className="text-sm font-medium text-foreground">許可する操作</legend>
              <label className="flex items-center gap-2 text-sm text-foreground">
                <Checkbox
                  checked={scopes.length === SELECTABLE_SCOPES.length}
                  onCheckedChange={() =>
                    setScopes(scopes.length === SELECTABLE_SCOPES.length ? [] : SELECTABLE_SCOPES.map((s) => s.value))
                  }
                />
                すべて選択
              </label>
            </div>
            <p className="mb-2 text-xs text-muted-foreground">
              自分のプロフィール参照は常に許可されます。他人の勤怠閲覧・承認・組織設定の変更はこの連携では行えません。
            </p>
            <div className="grid gap-2 sm:grid-cols-2">
              {SELECTABLE_SCOPES.map((scope) => (
                <label key={scope.value} className="flex items-center gap-2 text-sm text-foreground">
                  <Checkbox checked={scopes.includes(scope.value)} onCheckedChange={() => toggleScope(scope.value)} />
                  {scope.label}
                </label>
              ))}
            </div>
            {registerErrors.ofAny('scopes').map((message) => (
              <p key={message} className="mt-1 text-xs text-destructive">
                {message}
              </p>
            ))}
          </fieldset>

          <Button
            isLoading={registerIntegration.isPending}
            disabled={!clientName || scopes.length === 0}
            onClick={handleRegister}
          >
            登録する
          </Button>
          {(!clientName || scopes.length === 0) && (
            <p className="mt-1 text-xs text-muted-foreground">
              名称を入力し、許可する操作を1つ以上選択してください。
            </p>
          )}
          {registerErrors.rest != null && <ErrorMessage error={registerErrors.rest} />}
        </div>
      )}

      {list.length === 0 ? (
        <EmptyState
          title="連携はまだありません。"
          description="「新規登録」から連携を登録できます。"
          action={
            !isFormOpen ? (
              <Button onClick={() => setIsFormOpen(true)}>新規登録</Button>
            ) : undefined
          }
        />
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="whitespace-normal min-w-48">名称</TableHead>
              <TableHead>種別</TableHead>
              <TableHead>許可された操作</TableHead>
              <TableHead>状態</TableHead>
              <TableHead>最終利用</TableHead>
              <TableHead>操作</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.map((integration) => (
              <TableRow key={integration.id}>
                <TableCell className="whitespace-normal min-w-48 font-medium text-foreground">{integration.client_name}</TableCell>
                <TableCell className="text-muted-foreground">{LIST_CLIENT_TYPE_LABELS[integration.client_type]}</TableCell>
                <TableCell className="text-muted-foreground">
                  {(integration.scopes ?? []).map((scope) => SCOPE_LABELS[scope] ?? scope).join(' / ') || '-'}
                </TableCell>
                <TableCell>
                  <Badge tone={integration.status === 'active' ? 'success' : 'neutral'}>
                    {integration.status === 'active' ? '有効' : '停止済み'}
                  </Badge>
                </TableCell>
                <TableCell className="text-muted-foreground">
                  {integration.last_used_at ? new Date(integration.last_used_at).toLocaleString('ja-JP') : '未使用'}
                </TableCell>
                <TableCell>
                  {integration.status === 'active' && (
                    <IntegrationRowMenu
                      integration={integration}
                      canReissue={integration.client_type !== 'mcp_client'}
                      onReissue={() => {
                        reissueToken.reset()
                        setReissueTarget(integration)
                      }}
                      onRevoke={() => {
                        revokeIntegration.reset()
                        setRevokeTarget(integration)
                      }}
                    />
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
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
        open={revokeTarget !== null}
        onOpenChange={(open) => {
          if (!open) closeRevokeDialog()
        }}
        title="連携を停止しますか?"
        description={
          revokeTarget
            ? `「${revokeTarget.client_name}」を停止します。発行済みのトークンは使用できなくなり、元に戻せません。`
            : ''
        }
        confirmLabel="停止する"
        isPending={revokeIntegration.isPending}
        error={revokeIntegration.error}
        onConfirm={handleRevoke}
      />
    </Card>
  )
}

/**
 * 行末の「⋯」メニュー。トークン再発行・停止をまとめる。項目を選ぶとメニューを閉じてから
 * 確認ダイアログを開く(ダイアログをメニュー内に残さない)。
 */
function IntegrationRowMenu({
  integration,
  canReissue,
  onReissue,
  onRevoke,
}: {
  integration: ApplicationIntegration
  canReissue: boolean
  onReissue: () => void
  onRevoke: () => void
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
        <Button size="sm" variant="secondary" aria-label={`${integration.client_name}の操作`}>
          ⋯
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {canReissue && <DropdownMenuItem onSelect={runAfterClose(onReissue)}>トークン再発行</DropdownMenuItem>}
        <DropdownMenuItem variant="destructive" onSelect={runAfterClose(onRevoke)}>
          停止する
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
