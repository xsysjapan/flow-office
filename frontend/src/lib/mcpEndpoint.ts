/**
 * flow-officeのMCP接続用URL(`<origin><baseUrl>mcp`)を組み立てる。
 * 例: origin `https://example.com` + baseUrl `/flow-office/` → `https://example.com/flow-office/mcp`
 */
export function getMcpEndpointUrl(
  origin: string = window.location.origin,
  baseUrl: string = import.meta.env.BASE_URL,
): string {
  const normalizedOrigin = origin.replace(/\/+$/, '')
  const normalizedBase = baseUrl.replace(/^\/+|\/+$/g, '')
  return normalizedBase ? `${normalizedOrigin}/${normalizedBase}/mcp` : `${normalizedOrigin}/mcp`
}
