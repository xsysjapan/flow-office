import { apiFetch } from './client'
import type {
  AdminIntegration,
  ApplicationIntegration,
  IntegrationClientType,
  IntegrationScopeType,
  McpLinkRequest,
  Paginated,
} from './types'

export interface FetchAdminIntegrationsOptions {
  /** 所有者の氏名・社員番号・連携名の部分一致。 */
  q?: string
  clientType?: IntegrationClientType
  status?: 'active' | 'disabled'
  page?: number
}

/** 管理者: 全社員の有効・無効の連携を所有者つきで一覧する(`integration.manage`)。 */
export function fetchAdminIntegrations({
  q,
  clientType,
  status,
  page,
}: FetchAdminIntegrationsOptions = {}): Promise<Paginated<AdminIntegration>> {
  return apiFetch('/integrations', {
    query: { q: q || undefined, client_type: clientType, status, page },
  })
}

/** 管理者: 連携を削除する(内部の失効。元に戻せず、一覧から消える)。 */
export function deleteAdminIntegration(id: string): Promise<void> {
  return apiFetch(`/integrations/${id}`, { method: 'DELETE' })
}

export function getMcpLinkRequest(request: string): Promise<{ data: McpLinkRequest }> {
  return apiFetch('/users/me/integrations/mcp-link-requests', { query: { request } })
}

export interface AuthorizeMcpLinkInput {
  request: string
  scopes: string[]
}

export function authorizeMcpLink(input: AuthorizeMcpLinkInput): Promise<{ data: { redirect_url: string } }> {
  return apiFetch('/users/me/integrations/mcp-link-codes', { method: 'POST', body: input })
}

export interface CertifyMcpLinkInput {
  request: string
}

/** 本人が組織の認定を行う(`mcp_client.trust`が必要)。対象クライアントは署名付きrequestのクレームで決まる。 */
export function certifyMcpLink(input: CertifyMcpLinkInput): Promise<{ data: { client_id: string; certified: true } }> {
  return apiFetch('/users/me/integrations/mcp-link-requests/certify', { method: 'POST', body: input })
}

export interface RequestMcpLinkCertificationInput {
  request: string
  approver_user_id: string
  purpose: string
}

/** 一般社員が、未認定のアプリの利用を管理者(承認者)に依頼する(アプリ利用の依頼の申請を作成・提出する)。 */
export function requestMcpLinkCertification(
  input: RequestMcpLinkCertificationInput,
): Promise<{ data: { workflow_request_id: string } }> {
  return apiFetch('/users/me/integrations/mcp-link-requests/certification-requests', { method: 'POST', body: input })
}

export function fetchMyIntegrations(): Promise<ApplicationIntegration[]> {
  return apiFetch('/users/me/integrations')
}

/** ログイン中の利用者が、個人トークン・連携の許可する操作として付与できるスコープのキー一覧(権限・Featureを満たすもの)。 */
export function fetchGrantableScopes(): Promise<{ data: IntegrationScopeType[] }> {
  return apiFetch('/users/me/integrations/grantable-scopes')
}

export interface RegisterIntegrationInput {
  client_type: IntegrationClientType
  client_name: string
  purpose?: string
  scopes: IntegrationScopeType[]
}

export interface IntegrationTokenResult {
  integration: ApplicationIntegration
  token: string
}

export function registerIntegration(input: RegisterIntegrationInput): Promise<IntegrationTokenResult> {
  return apiFetch('/users/me/integrations', { method: 'POST', body: input })
}

export function reissueIntegrationToken(id: string): Promise<IntegrationTokenResult> {
  return apiFetch(`/users/me/integrations/${id}/reissue`, { method: 'POST' })
}

/** 連携を無効化する(トークンは残し、元に戻せる)。 */
export function disableIntegration(id: string): Promise<ApplicationIntegration> {
  return apiFetch(`/users/me/integrations/${id}/disable`, { method: 'POST' })
}

/** 無効化した連携を有効化する(同じトークンでそのまま使える)。 */
export function enableIntegration(id: string): Promise<ApplicationIntegration> {
  return apiFetch(`/users/me/integrations/${id}/enable`, { method: 'POST' })
}

/** 連携を削除する(内部の失効。元に戻せず、一覧から消える)。 */
export function revokeIntegration(id: string): Promise<ApplicationIntegration> {
  return apiFetch(`/users/me/integrations/${id}/revoke`, { method: 'POST' })
}

export interface ChangeIntegrationScopesInput {
  scopes: IntegrationScopeType[]
}

/** 連携の許可する操作を変更する(即時反映。トークン文字列は変わらない)。 */
export function changeIntegrationScopes(
  id: string,
  input: ChangeIntegrationScopesInput,
): Promise<{ data: ApplicationIntegration }> {
  return apiFetch(`/users/me/integrations/${id}/scopes`, { method: 'PATCH', body: input })
}
