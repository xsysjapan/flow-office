import { apiFetch } from './client'
import type { RequestFormFieldSchema, RequestType } from './types'

export function fetchRequestTypes(includeInactive = false): Promise<RequestType[]> {
  return apiFetch('/request-types', { query: { include_inactive: includeInactive || undefined } })
}

/** 申請種別の作成入力。`code` は作成時のみ指定でき、作成後は変更できない。 */
export interface CreateRequestTypeInput extends UpdateRequestTypeInput {
  code: string
}

/** 申請種別の更新入力。`code` は含めない(作成後に変更できない)。 */
export interface UpdateRequestTypeInput {
  name: string
  description?: string
  form_schema: RequestFormFieldSchema[]
  requires_attachment?: boolean
  attachment_max_size_kb?: number
  attachment_allowed_extensions?: string[]
  eligible_role_codes?: string[]
  requires_backoffice_task?: boolean
  backoffice_task_type?: string
  backoffice_department?: string
  allowed_status_transitions?: Record<string, string[]>
  is_active?: boolean
}

export function createRequestType(input: CreateRequestTypeInput): Promise<RequestType> {
  return apiFetch('/admin/request-types', { method: 'POST', body: input })
}

export function updateRequestType(id: string, input: UpdateRequestTypeInput): Promise<RequestType> {
  return apiFetch(`/admin/request-types/${id}`, { method: 'PUT', body: input })
}
