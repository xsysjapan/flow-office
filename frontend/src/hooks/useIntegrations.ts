import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  authorizeMcpLink,
  deleteAdminIntegration,
  fetchAdminIntegrations,
  type FetchAdminIntegrationsOptions,
  certifyMcpLink,
  getMcpLinkRequest,
  requestMcpLinkCertification,
  type AuthorizeMcpLinkInput,
  type CertifyMcpLinkInput,
  changeIntegrationScopes,
  type ChangeIntegrationScopesInput,
  disableIntegration,
  enableIntegration,
  fetchGrantableScopes,
  fetchMyIntegrations,
  registerIntegration,
  reissueIntegrationToken,
  revokeIntegration,
  type RegisterIntegrationInput,
  type RequestMcpLinkCertificationInput,
} from '../api/integrations'

export function useMyIntegrations() {
  return useQuery({
    queryKey: ['integrations', 'me'],
    queryFn: fetchMyIntegrations,
  })
}

/** 管理者: 全社員の連携一覧(検索・絞り込み・ページング)。 */
export function useAdminIntegrations(options: FetchAdminIntegrationsOptions = {}) {
  return useQuery({
    queryKey: ['integrations', 'admin', options],
    queryFn: () => fetchAdminIntegrations(options),
    placeholderData: keepPreviousData,
  })
}

/** 管理者: 連携を削除する。削除後は連携の一覧(管理者・本人)を取り直す。 */
export function useDeleteAdminIntegration() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (id: string) => deleteAdminIntegration(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations'] })
    },
  })
}

/** 付与できるスコープ(権限・Featureを満たすもの)。個人トークンの許可する操作の候補を絞るために使う。 */
export function useGrantableScopes() {
  return useQuery({
    queryKey: ['integrations', 'grantable-scopes'],
    queryFn: fetchGrantableScopes,
    select: (response) => response.data,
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

/** 認定後は許可画面の表示(show)を取り直し、更新系スコープを選べる状態にする。 */
export function useCertifyMcpLink() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CertifyMcpLinkInput) => certifyMcpLink(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'mcp-link-request'] })
    },
  })
}

/** 認定の依頼を提出する。依頼中の表示(pending_trust_request)を出すため、許可画面の表示(show)を取り直す。 */
export function useRequestMcpLinkCertification() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: RequestMcpLinkCertificationInput) => requestMcpLinkCertification(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'mcp-link-request'] })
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

/** 連携を無効化する。一覧(status)を取り直す。 */
export function useDisableIntegration() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (id: string) => disableIntegration(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}

/** 無効化した連携を有効化する。一覧(status)を取り直す。 */
export function useEnableIntegration() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (id: string) => enableIntegration(id),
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

/** 許可する操作を変更する。一覧(scopes・allows_write_scopes)を取り直す。 */
export function useChangeIntegrationScopes() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, ...input }: { id: string } & ChangeIntegrationScopesInput) => changeIntegrationScopes(id, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['integrations', 'me'] })
    },
  })
}
