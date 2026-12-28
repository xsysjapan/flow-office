import { ApiError } from '../../api/client'
import type { OAuthClient, OAuthClientRegisteredVia, OAuthClientRegistrationType, OAuthClientTokenEndpointAuthMethod } from '../../api/types'

export const NAME_MAX_LENGTH = 255
export const REDIRECT_URI_MAX_COUNT = 10

/** リダイレクトURLの入力欄(1行1件)を、前後の空白を除いた配列にする。空行は除く。 */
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

/** リダイレクトURLの最小限の検証(クライアント側。1件以上)。問題が無ければnull。詳細はbackendの422で出す。 */
export function validateRedirectUris(text: string): string | null {
  return parseRedirectUris(text).length === 0 ? 'リダイレクトURLを1件以上入力してください。' : null
}

/** 同名のOAuth2クライアントが既にあるか(前後の空白を除いて完全一致)。登録は妨げず警告にだけ使う。 */
export function hasSameNameClient(name: string, clients: OAuthClient[]): boolean {
  const trimmed = name.trim()
  return trimmed !== '' && clients.some((client) => client.name === trimmed)
}

const CLIENT_TYPE_LABELS: Record<OAuthClientTokenEndpointAuthMethod, string> = {
  none: '公開',
  client_secret_basic: '機密(Basic)',
  client_secret_post: '機密(Post)',
}

/** 一覧の「種別」の表示。孤児(MCPに無い)は認証方式が分からないので「不明」。 */
export function clientTypeLabel(method: OAuthClientTokenEndpointAuthMethod | null): string {
  return method === null ? '不明' : CLIENT_TYPE_LABELS[method]
}

const REGISTRATION_TYPE_LABELS: Record<OAuthClientRegistrationType, string> = {
  pre_registered: '事前登録',
  dynamic: '自動(DCR)',
  unknown: '不明',
}

export function registrationTypeLabel(type: OAuthClientRegistrationType): string {
  return REGISTRATION_TYPE_LABELS[type]
}

const REGISTERED_VIA_LABELS: Record<OAuthClientRegisteredVia, string> = {
  dcr: '自動(DCR)',
  admin: '管理者',
  pre_registered: '事前登録',
}

/** 一覧の「登録」の表示。登録の経路(`registered_via`)だけで決める。未知の値はそのまま返す。 */
export function registrationLabel(client: OAuthClient): string {
  return registeredViaLabel(client.registered_via)
}

/** 登録の経路(`registered_via`)の表示名。未知の値はそのまま返す。 */
export function registeredViaLabel(via: OAuthClientRegisteredVia): string {
  return REGISTERED_VIA_LABELS[via] ?? String(via)
}

/** 編集ボタンを出せるか。DCR由来と孤児は編集できない(削除のみ)。 */
export function canEditOAuthClient(client: OAuthClient): boolean {
  return client.registration_type !== 'dynamic' && !client.is_orphan
}

/** 削除確認の本文。結果(連携が消えること・元に戻せないこと)を書く。 */
export function deleteConfirmDescription(client: OAuthClient): string {
  const lines = [`「${client.name}」を削除します。`]
  if (client.is_orphan) {
    lines.push('MCPに存在しないOAuth2クライアントです。残っている連携を片付けます。')
  }
  if (client.integration_count > 0) {
    lines.push(`このOAuth2クライアントで連携中の${client.integration_count}件の連携も全て削除され、元に戻せません。`)
  } else {
    lines.push('このOAuth2クライアントで連携中の連携はありません。削除すると元に戻せません。')
  }
  lines.push('ブロックとは別の操作です。')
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

export const RULE_URL_MAX_LENGTH = 2048

/**
 * 自動信頼ルールのリダイレクトURLの入力の簡易検証(クライアント側)。問題が無ければnull。
 * 規則: https のURL(ローカル開発用の http://localhost・http://127.0.0.1 は可)。完全一致のため、クエリ・フラグメント・ワイルドカードは不可。2048字以内。
 * 詳細な検証はbackendの422で出す。
 */
export function validateRuleRedirectUrl(input: string): string | null {
  const value = input.trim()
  if (value === '') return 'リダイレクトURLを入力してください。'
  if (value.length > RULE_URL_MAX_LENGTH) return `リダイレクトURLは${RULE_URL_MAX_LENGTH}文字以内で入力してください。`
  if (value.includes('*')) return '*(ワイルドカード)は使えません。完全なURLを入力してください。'
  if (value.includes('?') || value.includes('#')) {
    return '?(クエリ)と#(フラグメント)は含めないでください。URLだけを入力してください。'
  }

  const invalid = 'https:// で始まるURLを入力してください。ローカル開発用に http://localhost・http://127.0.0.1 も使えます。'
  let url: URL
  try {
    url = new URL(value)
  } catch {
    return invalid
  }
  const isLocal = url.hostname === 'localhost' || url.hostname === '127.0.0.1'
  if (url.protocol === 'https:' || (url.protocol === 'http:' && isLocal)) return null
  return invalid
}

/** 自動信頼ルールの名前の入力の検証。問題が無ければnull。 */
export function validateRuleLabel(label: string): string | null {
  return label.trim() === '' ? '名前を入力してください。' : null
}
