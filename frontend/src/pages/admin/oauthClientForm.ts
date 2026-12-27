import { ApiError } from '../../api/client'
import type { OAuthClient, OAuthClientRegistrationType, OAuthClientTokenEndpointAuthMethod } from '../../api/types'

export const NAME_MAX_LENGTH = 255
export const REDIRECT_URI_MAX_COUNT = 10

/** redirect URIの入力欄(1行1件)を、前後の空白を除いた配列にする。空行は除く。 */
export function parseRedirectUris(text: string): string[] {
  return text
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')
}

/** 名前の最小限の検証(クライアント側)。問題が無ければnull。 */
export function validateOAuthClientName(name: string): string | null {
  return name.trim() === '' ? '名前を入力してください。' : null
}

/** redirect URIの最小限の検証(クライアント側。1件以上)。問題が無ければnull。詳細はbackendの422で出す。 */
export function validateRedirectUris(text: string): string | null {
  return parseRedirectUris(text).length === 0 ? 'redirect URIを1件以上入力してください。' : null
}

/** 同名のOAuthアプリが既にあるか(前後の空白を除いて完全一致)。登録は妨げず警告にだけ使う。 */
export function hasSameNameClient(name: string, clients: OAuthClient[]): boolean {
  const trimmed = name.trim()
  return trimmed !== '' && clients.some((client) => client.name === trimmed)
}

const CLIENT_TYPE_LABELS: Record<OAuthClientTokenEndpointAuthMethod, string> = {
  none: '公開(認証なし)',
  client_secret_basic: '機密(Basic)',
  client_secret_post: '機密(Post)',
}

/** 一覧の「種別」の表示。孤児(MCPに無い)は認証方式が分からないので「不明」。 */
export function clientTypeLabel(method: OAuthClientTokenEndpointAuthMethod | null): string {
  return method === null ? '不明' : CLIENT_TYPE_LABELS[method]
}

const REGISTRATION_TYPE_LABELS: Record<OAuthClientRegistrationType, string> = {
  pre_registered: '事前登録',
  dynamic: '自動登録(DCR)',
  unknown: '不明',
}

export function registrationTypeLabel(type: OAuthClientRegistrationType): string {
  return REGISTRATION_TYPE_LABELS[type]
}

/** 編集ボタンを出せるか。DCR由来と孤児は編集できない(削除のみ)。 */
export function canEditOAuthClient(client: OAuthClient): boolean {
  return client.registration_type !== 'dynamic' && !client.is_orphan
}

/** 削除確認の本文。結果(連携が消えること・元に戻せないこと)を書く。 */
export function deleteConfirmDescription(client: OAuthClient): string {
  const lines = [`「${client.name}」を削除します。`]
  if (client.is_orphan) {
    lines.push('MCPに存在しないアプリです。残っている連携・認定を片付けます。')
  }
  if (client.integration_count > 0) {
    lines.push(`このアプリで連携中の${client.integration_count}件の連携も全て削除され、元に戻せません。`)
  } else {
    lines.push('このアプリで連携中の連携はありません。削除すると元に戻せません。')
  }
  if (client.is_certified) {
    lines.push('認定も解除されます。')
  }
  return lines.join('')
}

/**
 * 項目に出さなかったエラーを送信全体のエラーとして出すべきか。
 * 422で全ての項目が項目の下に出ている(`errors`が空になった)ときは、見出しだけのエラーを出さない。
 */
export function hasRemainingError(rest: unknown): boolean {
  if (rest == null) return false
  if (rest instanceof ApiError && rest.status === 422 && rest.errors !== undefined && Object.keys(rest.errors).length === 0) {
    return false
  }
  return true
}
