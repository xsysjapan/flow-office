import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  createOAuthClient,
  deleteOAuthClient,
  fetchOAuthClients,
  updateOAuthClient,
  type CreateOAuthClientInput,
  type UpdateOAuthClientInput,
} from '../api/oauthClients'

const OAUTH_CLIENTS_KEY = ['oauth-clients'] as const

export function useOAuthClients() {
  return useQuery({
    queryKey: OAUTH_CLIENTS_KEY,
    queryFn: fetchOAuthClients,
  })
}

/**
 * 登録する。レスポンスの`client_secret`はキャッシュに残さない(mutationの戻り値として呼び出し側のダイアログの状態にだけ持つ)。
 * `gcTime: 0`で、観測が外れた時点でmutationのキャッシュからも外す。
 */
export function useCreateOAuthClient() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CreateOAuthClientInput) => createOAuthClient(input),
    gcTime: 0,
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: OAUTH_CLIENTS_KEY })
    },
  })
}

export function useUpdateOAuthClient() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ clientId, input }: { clientId: string; input: UpdateOAuthClientInput }) =>
      updateOAuthClient(clientId, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: OAUTH_CLIENTS_KEY })
    },
  })
}

export function useDeleteOAuthClient() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (clientId: string) => deleteOAuthClient(clientId),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: OAUTH_CLIENTS_KEY })
    },
  })
}
