import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  authorizeMcpLink,
  getMcpLinkRequest,
  type AuthorizeMcpLinkInput,
  fetchMyIntegrations,
  registerIntegration,
  reissueIntegrationToken,
  revokeIntegration,
  type RegisterIntegrationInput,
} from '../api/integrations'

export function useMyIntegrations() {
  return useQuery({
    queryKey: ['integrations', 'me'],
    queryFn: fetchMyIntegrations,
  })
}

export function useMcpLinkRequest(request: string | null) {
  return useQuery({
    queryKey: ['integrations', 'mcp-link-request', request],
    queryFn: () => getMcpLinkRequest(request ?? ''),
    enabled: request !== null && request !== '',
    retry: false,
    staleTime: Infinity,
  })
}

export function useAuthorizeMcpLink() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: AuthorizeMcpLinkInput) => authorizeMcpLink(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}

export function useRegisterIntegration() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: RegisterIntegrationInput) => registerIntegration(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}

export function useReissueIntegrationToken() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (id: string) => reissueIntegrationToken(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}

export function useRevokeIntegration() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (id: string) => revokeIntegration(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}
