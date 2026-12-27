import { apiFetch } from './client'
import type { McpDestination, McpDestinationRefreshTokenPolicy } from './types'

export interface TrustMcpDestinationInput {
  redirect_uri: string
  label: string
  refresh_token_policy?: McpDestinationRefreshTokenPolicy
}

export function fetchMcpDestinations(): Promise<{ data: McpDestination[] }> {
  return apiFetch('/admin/mcp-destinations')
}

/** 接続先を認定する。認定済みの接続先は200で既存の設定のまま返す(上書きしない)。 */
export function trustMcpDestination(input: TrustMcpDestinationInput): Promise<{ data: McpDestination }> {
  return apiFetch('/admin/mcp-destinations', { method: 'POST', body: input })
}

/** 更新の扱いを変える。次の更新から反映される。 */
export function changeMcpDestinationRefreshPolicy(
  destinationId: string,
  refreshTokenPolicy: McpDestinationRefreshTokenPolicy,
): Promise<{ data: McpDestination }> {
  return apiFetch(`/admin/mcp-destinations/${encodeURIComponent(destinationId)}`, {
    method: 'PATCH',
    body: { refresh_token_policy: refreshTokenPolicy },
  })
}

/** 接続先の認定を解除する。未認定でも204(冪等)。既存の連携は残る。 */
export function untrustMcpDestination(destinationId: string): Promise<void> {
  return apiFetch(`/admin/mcp-destinations/${encodeURIComponent(destinationId)}`, { method: 'DELETE' })
}
