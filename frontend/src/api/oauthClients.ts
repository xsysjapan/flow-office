import { apiFetch } from './client'
import type { OAuthClient, OAuthClientCreated } from './types'

/** 管理者: OAuthアプリの一覧(名前昇順・ページングなし)。 */
export function fetchOAuthClients(): Promise<{ data: OAuthClient[] }> {
  return apiFetch('/admin/oauth-clients')
}

export interface CreateOAuthClientInput {
  name: string
  redirect_uris: string[]
  is_confidential: boolean
  is_certified: boolean
}

/** 管理者: OAuthアプリを登録する。機密のときのみ`client_secret`が返る(この1回だけ)。 */
export function createOAuthClient(input: CreateOAuthClientInput): Promise<OAuthClientCreated> {
  return apiFetch('/admin/oauth-clients', { method: 'POST', body: input })
}

export interface UpdateOAuthClientInput {
  name: string
  redirect_uris: string[]
}

/** 管理者: OAuthアプリの名前・redirect URIを変更する。種別・シークレットは変更できない。 */
export function updateOAuthClient(clientId: string, input: UpdateOAuthClientInput): Promise<OAuthClient> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}`, { method: 'PATCH', body: input })
}

/** 管理者: OAuthアプリを削除する。利用中の連携・認定も全て削除される。 */
export function deleteOAuthClient(clientId: string): Promise<void> {
  return apiFetch(`/admin/oauth-clients/${encodeURIComponent(clientId)}`, { method: 'DELETE' })
}
