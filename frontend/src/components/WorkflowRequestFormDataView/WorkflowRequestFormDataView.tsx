import { Fragment } from 'react'
import type { WorkflowRequest } from '../../api/types'

export interface WorkflowRequestFormDataViewProps {
  request: WorkflowRequest
  /** 「申請内容」の見出しを出すか。呼び出し側が同じ見出しを既に出している場合はfalseにする。 */
  showHeading?: boolean
}

/**
 * 汎用申請の`form_data`を、申請種別の`form_schema`の`label`(日本語名)で「申請内容」として表示する。
 * 許可リスト方式: `form_schema`に無いキーは表示しない(物理名を画面に出さない。ui-interaction-patterns §2.29)。
 * `request_type`が無い、または`form_schema`が空のときは何も描画しない。
 */
export function WorkflowRequestFormDataView({ request, showHeading = true }: WorkflowRequestFormDataViewProps) {
  const schema = request.request_type?.form_schema ?? []
  if (schema.length === 0) return null

  return (
    <div className="flex flex-col gap-2">
      {showHeading && <h3 className="text-sm font-semibold text-foreground">申請内容</h3>}
      <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
        {schema.map((field) => {
          const value = request.form_data[field.key]
          const display = value === undefined || value === null || value === '' ? '-' : String(value)
          return (
            <Fragment key={field.key}>
              <dt className="font-medium text-muted-foreground">{field.label}</dt>
              <dd className="text-foreground">{display}</dd>
            </Fragment>
          )
        })}
      </dl>
    </div>
  )
}
