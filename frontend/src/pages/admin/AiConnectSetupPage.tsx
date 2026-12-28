import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useAuth } from '../../auth/useAuth'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { CopyableValue } from '../../components/CopyableValue/CopyableValue'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { PermissionDenied } from '../../components/PermissionDenied/PermissionDenied'
import { StepWizard, type WizardStep } from '../../components/StepWizard/StepWizard'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../components/ui/dialog'
import { Label } from '../../components/ui/label'
import { RadioGroup, RadioGroupItem } from '../../components/ui/radio-group'
import { getMcpEndpointUrl } from '../../lib/mcpEndpoint'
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

/** UC: 管理者がClaude・ChatGPTのコネクター登録に使う接続用URLと、組織への登録手順を確認する。信頼の管理はOAuth2クライアント画面へ案内する。 */
export function AiConnectSetupPage() {
  const { user } = useAuth()
  const [selected, setSelected] = useState<ServiceKey | null>(null)
  const [openService, setOpenService] = useState<ServiceKey | null>(null)

  const canView = user?.effective_permissions?.includes('system_settings.read') ?? false
  // OAuth2クライアント画面を開ける権限が無い人には、リンクにせず画面名だけを案内する。
  const canOpenOAuthClients = user?.effective_permissions?.includes('mcp_client.manage') ?? false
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

      <p className="text-xs text-muted-foreground">
        信頼の管理は
        {canOpenOAuthClients ? (
          <Link to="/admin/oauth-clients" className="underline">
            OAuth2クライアント
          </Link>
        ) : (
          'OAuth2クライアント'
        )}
        画面で行います。
      </p>
      <p className="text-xs text-muted-foreground">
        社員は<Link to="/integrations" className="underline">API・MCP連携</Link>画面から、自分のAIアプリを接続します。
      </p>
    </div>
  )
}
