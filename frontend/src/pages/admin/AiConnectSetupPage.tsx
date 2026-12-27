import { useState } from 'react'
import { Link } from 'react-router-dom'
import type { CertifiedMcpClient } from '../../api/types'
import { useAuth } from '../../auth/useAuth'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { CopyableValue } from '../../components/CopyableValue/CopyableValue'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { PermissionDenied } from '../../components/PermissionDenied/PermissionDenied'
import { StepWizard, type WizardStep } from '../../components/StepWizard/StepWizard'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../components/ui/dialog'
import { Label } from '../../components/ui/label'
import { RadioGroup, RadioGroupItem } from '../../components/ui/radio-group'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import { useCertifiedMcpClients, useUncertifyMcpClient } from '../../hooks/useMcpClients'
import { notify } from '../../lib/notify'
import { getMcpEndpointUrl } from '../../lib/mcpEndpoint'
import { CertifiedMcpDestinationsSection } from './CertifiedMcpDestinationsSection'
import { GUIDE_NOTICE, getAdminGuide, type GuideStep, type ServiceKey } from '../integrations/aiConnectGuides'

const DESCRIPTION = 'Claude・ChatGPTは管理者が組織にコネクターを登録します。登録に使う接続用URLと手順を確認できます。Museは社員が各自で登録するため、組織への登録は不要です。'

const SERVICES: { key: ServiceKey; label: string }[] = [
  { key: 'claude', label: 'Claude' },
  { key: 'chatgpt', label: 'ChatGPT' },
  { key: 'muse', label: 'Muse' },
]

/** 空白を含む値(依頼文など)は折り返して表示する。URLのように空白の無い値は折り返さない。 */
function toWizardSteps(guide: GuideStep[]): WizardStep[] {
  return guide.map((step) => ({
    title: step.title,
    content: (
      <div className="flex flex-col gap-3">
        {step.body.map((paragraph, index) => (
          <p key={index}>{paragraph}</p>
        ))}
        {step.copyValues?.map((item) => (
          <CopyableValue key={item.label} label={item.label} value={item.value} multiline={/\s/.test(item.value)} />
        ))}
      </div>
    ),
  }))
}

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString('ja-JP', { dateStyle: 'medium', timeStyle: 'short' })
}

/**
 * 管理者が組織として認定したMCPクライアント(認定アプリ)の一覧と、認定の解除。
 * 解除しても既存の連携は残る(「API・MCP連携」画面で停止する。決定3・決定12)。
 */
function CertifiedMcpClientsSection() {
  const { data, isLoading, error } = useCertifiedMcpClients()
  const uncertify = useUncertifyMcpClient()
  const [target, setTarget] = useState<CertifiedMcpClient | null>(null)

  const handleUncertify = async () => {
    if (target === null) return
    await uncertify.mutateAsync(target.client_id)
    notify.success('認定を解除しました', { description: '既存の連携は「API・MCP連携」画面で停止してください。' })
  }

  return (
    <Card title="個別に認定したアプリ(従来)">
      <div className="flex flex-col gap-4">
        <p className="text-sm text-muted-foreground">
          組織として利用を認めたアプリです。認定されたアプリは、社員が許可画面で更新操作も選べます。
        </p>
        <p className="text-sm text-muted-foreground">
          新しい認定は、接続先ごとに行います。ここには、以前にアプリごとに認定したものが表示されます。
        </p>
        {isLoading && <LoadingState />}
        {error && <ErrorMessage error={error} fallback="認定アプリの一覧を取得できませんでした。" />}
        {data && data.data.length === 0 && (
          <EmptyState
            title="認定済みのアプリはありません"
            description="未検証のアプリは、社員が許可画面で接続したときに「組織でこのアプリの利用を認める」から認定できます。"
          />
        )}
        {data && data.data.length > 0 && (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>名前</TableHead>
                <TableHead>接続先</TableHead>
                <TableHead>認定した人</TableHead>
                <TableHead>認定日時</TableHead>
                <TableHead>操作</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {data.data.map((client) => (
                <TableRow key={client.client_id}>
                  <TableCell className="whitespace-normal font-medium text-foreground">{client.client_name}</TableCell>
                  <TableCell className="text-muted-foreground">{client.redirect_host}</TableCell>
                  <TableCell className="text-muted-foreground">{client.trusted_by_user_name}</TableCell>
                  <TableCell className="text-muted-foreground">{formatDateTime(client.trusted_at)}</TableCell>
                  <TableCell>
                    <Button size="sm" variant="secondary" onClick={() => setTarget(client)}>
                      認定を解除
                    </Button>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
        <p className="text-xs text-muted-foreground">
          既存の連携は残ります。『API・MCP連携』で停止してください。
        </p>
      </div>

      <ConfirmActionDialog
        open={target !== null}
        onOpenChange={(open) => {
          if (!open) {
            setTarget(null)
            uncertify.reset()
          }
        }}
        title="このアプリの認定を解除しますか?"
        description={
          <>
            <span className="block">{target?.client_name}(接続先: {target?.redirect_host})</span>
            <span className="mt-2 block">既存の連携は残ります。『API・MCP連携』で停止してください。解除後に新しく許可するアプリは、未検証として参照のみ使えます。</span>
          </>
        }
        confirmLabel="認定を解除する"
        onConfirm={handleUncertify}
        isPending={uncertify.isPending}
        error={uncertify.error}
      />
    </Card>
  )
}

/** UC: 管理者がClaude・ChatGPTのコネクター登録に使う接続用URLと、組織への登録手順を確認する。認定アプリの一覧と解除も行う。 */
export function AiConnectSetupPage() {
  const { user } = useAuth()
  const [selected, setSelected] = useState<ServiceKey | null>(null)
  const [openService, setOpenService] = useState<ServiceKey | null>(null)

  const canView = user?.effective_permissions?.includes('system_settings.read') ?? false
  const canTrust = user?.effective_permissions?.includes('mcp_client.trust') ?? false
  if (!canView) {
    return (
      <div className="flex flex-col gap-8">
        <PageHeader description={DESCRIPTION} />
        <PermissionDenied message="AI連携の設定を確認する権限がありません。必要な場合は管理者に付与を依頼してください。" />
      </div>
    )
  }

  const mcpUrl = getMcpEndpointUrl()
  const openLabel = SERVICES.find((service) => service.key === openService)?.label ?? ''

  return (
    <div className="flex flex-col gap-8">
      <PageHeader description={DESCRIPTION} />

      <Card title="接続用URL">
        <div className="flex flex-col gap-3">
          <p className="text-sm text-muted-foreground">Claude・ChatGPTのコネクター登録と、Museの登録で使います。</p>
          <CopyableValue label="接続用URL" value={mcpUrl} />
        </div>
      </Card>

      <Card title="組織への登録手順">
        <div className="flex flex-col gap-4">
          <RadioGroup aria-label="AIアプリ" value={selected ?? ''} onValueChange={(value) => setSelected(value as ServiceKey)}>
            {SERVICES.map((service) => (
              <div key={service.key} className="flex items-center gap-2">
                <RadioGroupItem id={`ai-connect-${service.key}`} value={service.key} />
                <Label htmlFor={`ai-connect-${service.key}`}>{service.label}</Label>
              </div>
            ))}
          </RadioGroup>
          <div>
            <Button disabled={selected === null} onClick={() => setOpenService(selected)}>
              次へ
            </Button>
          </div>
        </div>
      </Card>

      <Dialog open={openService !== null} onOpenChange={(open) => !open && setOpenService(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{openLabel}の設定手順</DialogTitle>
            <DialogDescription>手順に沿って進めてください。</DialogDescription>
          </DialogHeader>
          {openService !== null && (
            <div className="flex flex-col gap-4">
              <p className="text-xs text-muted-foreground">{GUIDE_NOTICE}</p>
              <StepWizard
                key={openService}
                steps={toWizardSteps(getAdminGuide(openService, { mcpUrl }))}
                onFinish={() => setOpenService(null)}
              />
            </div>
          )}
        </DialogContent>
      </Dialog>

      {canTrust && <CertifiedMcpDestinationsSection />}
      {canTrust && <CertifiedMcpClientsSection />}

      <p className="text-xs text-muted-foreground">
        社員は<Link to="/integrations" className="underline">API・MCP連携</Link>画面から、自分のAIアプリを接続します。
      </p>
    </div>
  )
}
