import { apiFetch } from './client'
import type {
  OAuthAutoTrustRule,
  OAuthClient,
  OAuthClientCreated,
  OAuthClientState,
  OAuthRefreshTokenPolicy,
} from './types'

/** 管理者: OAuth2クライアントの一覧(名前昇順・ページングなし)。 */
export function fetchOAuthClients(): Promise<{ data: OAuthClient[] }> {
  return apiFetch('/admin/oauth-clients')
}

export interface CreateOAuthClientInput {
  name: string
  redirect_uris: string[]
  is_confidential: boolean
  /** 登録と同時に信頼済みにする(画面の既定はオン)。 */
  is_trusted: boolean
}

/** 管理者: OAuth2クライアントを登録する。機密のときのみ`client_secret`が返る(この1回だけ)。 */
export function createOAuthClient(input: CreateOAuthClientInput): Promise<OAuthClientCreated> {
  return apiFetch('/admin/oauth-clients', { method: 'POST', body: input })
}

export interface UpdateOAuthClientInput {
  name: string
  redirect_uris: string[]
}

/** 管理者: OAuth2クライアントの名前・redirect URIを変更する。種別・シークレットは変更できない。 */
export function updateOAuthClient(clientId: string, input: UpdateOAuthClientInput): Promise<OAuthClient> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}`, { method: 'PATCH', body: input })
}

/** 管理者: OAuth2クライアントを削除する。利用中の連携も全て削除される。 */
export function deleteOAuthClient(clientId: string): Promise<void> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}`, { method: 'DELETE' })
}

/** 許可画面から呼ぶときだけ、署名付きの許可リクエスト(`request`)を付ける。連携画面・管理画面からは付けない。 */
export interface OAuthClientTrustInput {
  request?: string
}

/** ログイン済みの利用者: OAuth2クライアントを信頼する。この設定は、そのOAuth2クライアントを使う全員に適用される。 */
export function trustOAuthClient(clientId: string, input: OAuthClientTrustInput = {}): Promise<{ data: OAuthClientState }> {
  return apiFetch(`/oauth-clients/${encodeURIComponent(clientId)}/trust`, { method: 'POST', body: input })
}

/** ログイン済みの利用者: OAuth2クライアントの信頼を解除する(すでにある連携は残る)。 */
export function untrustOAuthClient(clientId: string, input: OAuthClientTrustInput = {}): Promise<{ data: OAuthClientState }> {
  return apiFetch(`/oauth-clients/${encodeURIComponent(clientId)}/trust`, { method: 'DELETE', body: input })
}

export interface ChangeOAuthClientRefreshPolicyInput extends OAuthClientTrustInput {
  refresh_token_policy: OAuthRefreshTokenPolicy
}

/** ログイン済みの利用者: リフレッシュトークンの更新方式を変える。次の更新から効く。 */
export function changeOAuthClientRefreshPolicy(
  clientId: string,
  input: ChangeOAuthClientRefreshPolicyInput,
): Promise<{ data: OAuthClientState }> {
  return apiFetch(`/oauth-clients/${encodeURIComponent(clientId)}/refresh-policy`, { method: 'PATCH', body: input })
}

/** 管理者(`oauth_client.trust`): OAuth2クライアントをブロックする。信頼とは別の状態で、無効化・削除とも別。 */
export function blockOAuthClient(clientId: string): Promise<{ data: OAuthClientState }> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}/block`, { method: 'POST' })
}

/** 管理者(`oauth_client.trust`): ブロックを解除する。 */
export function unblockOAuthClient(clientId: string): Promise<{ data: OAuthClientState }> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}/block`, { method: 'DELETE' })
}

/** 管理者: 自動信頼ルールの一覧。 */
export function fetchOAuthAutoTrustRules(): Promise<{ data: OAuthAutoTrustRule[] }> {
  return apiFetch('/admin/oauth-auto-trust-rules')
}

export interface CreateOAuthAutoTrustRuleInput {
  redirect_url: string
  label: string
  initial_trusted?: boolean
  initial_refresh_token_policy?: OAuthRefreshTokenPolicy
}

/** 管理者(`oauth_client.trust`): 自動信頼ルールを登録する。すでにあるリダイレクトURLは422。 */
export function createOAuthAutoTrustRule(input: CreateOAuthAutoTrustRuleInput): Promise<{ data: OAuthAutoTrustRule }> {
  return apiFetch('/admin/oauth-auto-trust-rules', { method: 'POST', body: input })
}

export interface UpdateOAuthAutoTrustRuleInput {
  initial_trusted?: boolean
  initial_refresh_token_policy?: OAuthRefreshTokenPolicy
}

/** 管理者(`oauth_client.trust`): 自動信頼ルールの初期設定を変える。すでに登録されたOAuth2クライアントには影響しない。 */
export function updateOAuthAutoTrustRule(
  ruleId: string,
  input: UpdateOAuthAutoTrustRuleInput,
): Promise<{ data: OAuthAutoTrustRule }> {
  return apiFetch(`/admin/oauth-auto-trust-rules/${encodeURIComponent(ruleId)}`, { method: 'PATCH', body: input })
}

/** 管理者(`oauth_client.trust`): 自動信頼ルールを削除する。すでに登録されたOAuth2クライアントには影響しない。 */
export function deleteOAuthAutoTrustRule(ruleId: string): Promise<void> {
  return apiFetch(`/admin/oauth-auto-trust-rules/${encodeURIComponent(ruleId)}`, { method: 'DELETE' })
}
