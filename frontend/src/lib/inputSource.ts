import { DEVICE_TYPE_LABELS } from '../utils/deviceTypeLabels'

/**
 * 操作経路(入力元)の表示ラベル。打刻の`source`文字列と監査ログの`operation_route`の両方を、
 * 同じ表示ラベル表(変更セット20261220-input-source-display 決定3)で変換する。
 */

const INTEGRATION_PREFIX = 'integration:'
const DEVICE_PREFIX = 'device:'

/** 連携の種別(client_type)から表示名を決める。種別が無い・未知の値は「連携」。 */
function integrationLabel(clientType: string | null | undefined): string {
  if (clientType === 'mcp_client' || clientType === 'ai_application') return 'AI連携'
  if (clientType === 'api_client' || clientType === 'external_application') return 'API連携'
  return '連携'
}

/**
 * 監査ログの操作経路(`operation_route`)と連携種別(`integration_client_type`)から表示ラベルを作る。
 * `route`がnull(過去イベント・経路を記録していない操作)または未知の値は「不明」。
 */
export function labelForOperationRoute(route: string | null | undefined, clientType: string | null | undefined): string {
  switch (route) {
    case 'web':
      return 'Web'
    case 'integration':
      return integrationLabel(clientType)
    case 'device':
      return '端末'
    case 'system':
      return 'システム'
    default:
      return '不明'
  }
}

/**
 * 打刻(`attendance_punches.source`)の入力元から表示ラベルを作る。
 * `web` / `integration` / `integration:<client_type>` / `device:<device_type>` の形式。
 * 端末種別は既存の表示名(`DEVICE_TYPE_LABELS`)を使い、未知の端末種別は「端末」。
 * それ以外の未知の値は原文のまま表示する(空文字は「不明」)。
 */
export function labelForPunchSource(source: string): string {
  if (source === 'web') return 'Web'
  if (source === 'integration') return integrationLabel(null)
  if (source.startsWith(INTEGRATION_PREFIX)) return integrationLabel(source.slice(INTEGRATION_PREFIX.length) || null)
  if (source.startsWith(DEVICE_PREFIX)) {
    const deviceType = source.slice(DEVICE_PREFIX.length) as keyof typeof DEVICE_TYPE_LABELS
    return Object.prototype.hasOwnProperty.call(DEVICE_TYPE_LABELS, deviceType) ? DEVICE_TYPE_LABELS[deviceType] : '端末'
  }
  return source || '不明'
}
