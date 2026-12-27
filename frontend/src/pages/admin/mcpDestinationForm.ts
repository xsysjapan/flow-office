import type { McpDestinationRefreshTokenPolicy } from '../../api/types'

export const DESTINATION_URL_MAX_LENGTH = 2048

/** 「入れ替えなし」の警告。接続先の認定の追加・更新の扱いの変更で、「入れ替えなし」を選んだときに出す。 */
export const REUSE_POLICY_WARNING =
  'この接続先から接続する全てのアプリに適用されます。アプリが新しい更新用の鍵を保存しない場合にだけ使ってください。鍵が漏れると、30日間、気づかずに使われる恐れがあります。'

/**
 * 接続先のURLの入力の簡易検証(クライアント側)。問題が無ければnull。
 * 規則: https のURL(ローカル開発用の http://localhost・http://127.0.0.1 は可)。クエリ・フラグメント・ワイルドカードは不可。2048字以内。
 * 詳細な検証はbackendの422で出す。
 */
export function validateDestinationUrl(input: string): string | null {
  const value = input.trim()
  if (value === '') return '接続先のURLを入力してください。'
  if (value.length > DESTINATION_URL_MAX_LENGTH) {
    return `接続先のURLは${DESTINATION_URL_MAX_LENGTH}文字以内で入力してください。`
  }
  if (value.includes('*')) return '*(ワイルドカード)は使えません。接続先の完全なURLを入力してください。'
  if (value.includes('?') || value.includes('#')) {
    return '?(クエリ)と#(フラグメント)は含めないでください。接続先のURLだけを入力してください。'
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

/** 接続先の名前(メモ)の入力の検証。問題が無ければnull。 */
export function validateDestinationLabel(label: string): string | null {
  return label.trim() === '' ? '名前を入力してください。' : null
}

/** 更新の扱いの表示名。rotate=入れ替える、reuse=入れ替えなし。 */
export function refreshTokenPolicyLabel(policy: McpDestinationRefreshTokenPolicy): string {
  return policy === 'reuse' ? '入れ替えなし' : '入れ替える'
}
