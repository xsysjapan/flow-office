import { apiFetch } from './client'
import type { ApplicationIntegration, IntegrationClientType, IntegrationScopeType, McpLinkRequest } from './types'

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
