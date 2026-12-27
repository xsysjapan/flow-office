import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  changeMcpDestinationRefreshPolicy,
  fetchMcpDestinations,
  trustMcpDestination,
  untrustMcpDestination,
  type TrustMcpDestinationInput,
} from '../api/mcpDestinations'
import type { McpDestinationRefreshTokenPolicy } from '../api/types'

const MCP_DESTINATIONS_KEY = ['mcp-destinations'] as const

export function useMcpDestinations(enabled = true) {
  return useQuery({
    queryKey: MCP_DESTINATIONS_KEY,
    queryFn: fetchMcpDestinations,
    enabled,
  })
}

export function useTrustMcpDestination() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: TrustMcpDestinationInput) => trustMcpDestination(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: MCP_DESTINATIONS_KEY })
    },
  })
}

export function useChangeMcpDestinationRefreshPolicy() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({
      destinationId,
      refreshTokenPolicy,
    }: {
      destinationId: string
      refreshTokenPolicy: McpDestinationRefreshTokenPolicy
    }) => changeMcpDestinationRefreshPolicy(destinationId, refreshTokenPolicy),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: MCP_DESTINATIONS_KEY })
    },
  })
}

export function useUntrustMcpDestination() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (destinationId: string) => untrustMcpDestination(destinationId),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: MCP_DESTINATIONS_KEY })
    },
  })
}
