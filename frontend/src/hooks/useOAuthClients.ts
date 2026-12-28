import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  blockOAuthClient,
  changeOAuthClientRefreshPolicy,
  createOAuthAutoTrustRule,
  createOAuthClient,
  deleteOAuthAutoTrustRule,
  deleteOAuthClient,
  fetchOAuthAutoTrustRules,
  fetchOAuthClients,
  trustOAuthClient,
  unblockOAuthClient,
  untrustOAuthClient,
  updateOAuthAutoTrustRule,
  updateOAuthClient,
  type ChangeOAuthClientRefreshPolicyInput,
  type CreateOAuthAutoTrustRuleInput,
  type CreateOAuthClientInput,
  type OAuthClientTrustInput,
  type UpdateOAuthAutoTrustRuleInput,
  type UpdateOAuthClientInput,
} from '../api/oauthClients'

const OAUTH_CLIENTS_KEY = ['oauth-clients'] as const
const OAUTH_AUTO_TRUST_RULES_KEY = ['oauth-auto-trust-rules'] as const
// 許可画面(['integrations','mcp-link-request',…])と「API・MCP連携」(['integrations','me'])を、まとめて取り直す。
const INTEGRATIONS_KEY = ['integrations'] as const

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

/** 信頼・ブロック・リフレッシュトークンの更新方式の変更後に、状態を見せている全ての画面(管理画面の一覧・許可画面・API・MCP連携)を取り直す。 */
function useInvalidateOAuthClientState() {
  const queryClient = useQueryClient()
  return () => {
    void queryClient.invalidateQueries({ queryKey: OAUTH_CLIENTS_KEY })
    void queryClient.invalidateQueries({ queryKey: INTEGRATIONS_KEY })
  }
}

/** 一般ユーザー: OAuth2クライアントを信頼する。許可画面からは署名付きの`request`を付ける。 */
export function useTrustOAuthClient() {
  const invalidate = useInvalidateOAuthClientState()
  return useMutation({
    mutationFn: ({ clientId, ...input }: { clientId: string } & OAuthClientTrustInput) => trustOAuthClient(clientId, input),
    onSuccess: invalidate,
  })
}

/** 一般ユーザー: OAuth2クライアントの信頼を解除する。 */
export function useUntrustOAuthClient() {
  const invalidate = useInvalidateOAuthClientState()
  return useMutation({
    mutationFn: ({ clientId, ...input }: { clientId: string } & OAuthClientTrustInput) => untrustOAuthClient(clientId, input),
    onSuccess: invalidate,
  })
}

/** 一般ユーザー: リフレッシュトークンの更新方式を変える。 */
export function useChangeOAuthClientRefreshPolicy() {
  const invalidate = useInvalidateOAuthClientState()
  return useMutation({
    mutationFn: ({ clientId, ...input }: { clientId: string } & ChangeOAuthClientRefreshPolicyInput) =>
      changeOAuthClientRefreshPolicy(clientId, input),
    onSuccess: invalidate,
  })
}

/** 管理者: ブロックする。 */
export function useBlockOAuthClient() {
  const invalidate = useInvalidateOAuthClientState()
  return useMutation({
    mutationFn: (clientId: string) => blockOAuthClient(clientId),
    onSuccess: invalidate,
  })
}

/** 管理者: ブロックを解除する。 */
export function useUnblockOAuthClient() {
  const invalidate = useInvalidateOAuthClientState()
  return useMutation({
    mutationFn: (clientId: string) => unblockOAuthClient(clientId),
    onSuccess: invalidate,
  })
}

export function useOAuthAutoTrustRules() {
  return useQuery({
    queryKey: OAUTH_AUTO_TRUST_RULES_KEY,
    queryFn: fetchOAuthAutoTrustRules,
  })
}

/** ルールの変更後は、ルールの一覧と、OAuth2クライアントの一覧(未接続の「ルールに一致」の表示)を取り直す。 */
function useInvalidateAutoTrustRules() {
  const queryClient = useQueryClient()
  return () => {
    void queryClient.invalidateQueries({ queryKey: OAUTH_AUTO_TRUST_RULES_KEY })
    void queryClient.invalidateQueries({ queryKey: OAUTH_CLIENTS_KEY })
  }
}

export function useCreateOAuthAutoTrustRule() {
  const invalidate = useInvalidateAutoTrustRules()
  return useMutation({
    mutationFn: (input: CreateOAuthAutoTrustRuleInput) => createOAuthAutoTrustRule(input),
    onSuccess: invalidate,
  })
}

export function useUpdateOAuthAutoTrustRule() {
  const invalidate = useInvalidateAutoTrustRules()
  return useMutation({
    mutationFn: ({ ruleId, input }: { ruleId: string; input: UpdateOAuthAutoTrustRuleInput }) =>
      updateOAuthAutoTrustRule(ruleId, input),
    onSuccess: invalidate,
  })
}

export function useDeleteOAuthAutoTrustRule() {
  const invalidate = useInvalidateAutoTrustRules()
  return useMutation({
    mutationFn: (ruleId: string) => deleteOAuthAutoTrustRule(ruleId),
    onSuccess: invalidate,
  })
}
