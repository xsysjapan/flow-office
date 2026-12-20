import { apiFetch } from './client'
import type { CertifiedMcpClient } from './types'

export function fetchCertifiedMcpClients(): Promise<{ data: CertifiedMcpClient[] }> {
  return apiFetch('/admin/mcp-clients/certified')
}

/** 認定を解除する。未認定でも204(冪等)。既存の連携は残る(「API・MCP連携」で停止する)。 */
export function uncertifyMcpClient(clientId: string): Promise<void> {
  return apiFetch(`/admin/mcp-clients/${encodeURIComponent(clientId)}/uncertify`, { method: 'POST' })
}
