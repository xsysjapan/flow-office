import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { fetchCertifiedMcpClients, uncertifyMcpClient } from '../api/mcpClients'

const CERTIFIED_MCP_CLIENTS_KEY = ['mcp-clients', 'certified'] as const

export function useCertifiedMcpClients(enabled = true) {
  return useQuery({
    queryKey: CERTIFIED_MCP_CLIENTS_KEY,
    queryFn: fetchCertifiedMcpClients,
    enabled,
  })
}

export function useUncertifyMcpClient() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (clientId: string) => uncertifyMcpClient(clientId),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: CERTIFIED_MCP_CLIENTS_KEY })
    },
  })
}
