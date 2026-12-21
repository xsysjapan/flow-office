import type { McpLinkRequest } from '../../api/types'

/**
 * 一般社員が「このアプリの利用を管理者に依頼する」を出せるか。
 * 未検証で、本人が認定できず(管理者ではない)、組織の認定も無く、依頼中の申請も無いときだけ出す。
 */
export function canRequestCertification(
  request: Pick<McpLinkRequest, 'verified' | 'can_certify' | 'certified_by_org' | 'pending_trust_request'>,
): boolean {
  return (
    !request.verified && !request.can_certify && !request.certified_by_org && request.pending_trust_request === null
  )
}
