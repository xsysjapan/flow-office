import { useState } from 'react'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { DatePicker } from '../../components/DatePicker/DatePicker'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { notify } from '../../lib/notify'
import { FormActions } from '../../components/FormActions/FormActions'
import { FormField } from '../../components/FormField/FormField'
import { FormLayout } from '../../components/FormLayout/FormLayout'
import { FormRow } from '../../components/FormRow/FormRow'
import { PageHeader } from '../../components/PageHeader/PageHeader'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { UserPicker } from '../../components/UserPicker/UserPicker'
import { Textarea } from '../../components/ui/textarea'
import { NativeSelect } from '../../components/ui/native-select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import { useEditableRows } from '../../hooks/useEditableRows'
import { useWorkStyles } from '../../hooks/useWorkStyles'
import { useUsersByIds } from '../../hooks/useUsers'
import type {
  CalendarBulkOperationConflictPolicy,
  CalendarBulkOperationType,
} from '../../api/types'
import {
  useCalendarBulkOperations,
  useCreateCalendarBulkOperation,
  usePreviewCalendarBulkOperation,
  useRevertCalendarBulkOperation,
} from '../../hooks/useCalendarBulkOperations'
import { fieldErrors } from '../../utils/fieldErrors'
import { workDayKindLabel } from '../../utils/statusLabels'

const OPERATION_TYPE_OPTIONS: { value: CalendarBulkOperationType; label: string }[] = [
  { value: 'calendar_apply', label: '会社カレンダー適用' },
  { value: 'rotation_generate', label: 'ローテーション生成' },
  { value: 'bulk_edit', label: '個別指定編集' },
]

const CONFLICT_POLICY_OPTIONS: { value: CalendarBulkOperationConflictPolicy; label: string }[] = [
  { value: 'skip_existing', label: '既存はスキップする' },
  { value: 'overwrite', label: '既存を上書きする' },
  { value: 'fail_on_conflict', label: '競合があれば全体を失敗させる' },
]

const STATUS_LABEL: Record<string, string> = {
  applied: '適用済み',
  reverted: '取消済み',
  failed: '失敗',
}

const STATUS_TONE: Record<string, 'success' | 'neutral' | 'danger'> = {
  applied: 'success',
  reverted: 'neutral',
  failed: 'danger',
}

/** 項目の下に出す422のキー(プレビューの入力)。描く項目と同じ条件で組み立てる。 */
const COMMON_ERROR_KEYS = ['operation_type', 'conflict_policy', 'reason'] as const
const PERIOD_ERROR_KEYS = ['target_scope.from', 'target_scope.to', 'target_scope.user_ids', 'target_scope.user_ids.*'] as const
const WORK_STYLE_ERROR_KEYS = ['target_scope.work_style_id'] as const
const ENTRY_ERROR_KEYS = [
  'target_scope.entries',
  'target_scope.entries.*.user_id',
  'target_scope.entries.*.work_date',
  'target_scope.entries.*.schedule_state',
] as const

interface UserRow {
  userId: string
}

interface BulkEditEntryRow {
  userId: string
  workDate: string
  scheduleState: 'WORK' | 'OFF' | 'LEAVE'
}

/**
 * UC-C013/UC-C041/UC-C042: 複数従業員予定の一括操作をプレビュー→確定適用→取消の
 * ウィザード形式で行う。プレビュー内容(対象件数・競合件数・実行可否)と競合ポリシーを
 * そのまま表示する簡潔なUIに留める。
 */
export function CalendarBulkOperationsPage() {
  const { data: workStyles } = useWorkStyles()
  const { data: history, isLoading: isLoadingHistory, error: historyError } = useCalendarBulkOperations()
  const preview = usePreviewCalendarBulkOperation()
  const apply = useCreateCalendarBulkOperation()
  const revert = useRevertCalendarBulkOperation()
  // プレビュー表の社員名は、プレビュー結果のIDからUI側で引く(APIは名称を返さない)。
  const previewUserIds = [...new Set(preview.data?.targets.map((target) => target.user_id) ?? [])]
  const previewUsers = useUsersByIds(previewUserIds)
  const previewUserNames = new Map<string, string>(
    previewUsers.data?.data.map((user): [string, string] => [user.id, user.name]),
  )

  const [isApplyConfirmOpen, setIsApplyConfirmOpen] = useState(false)
  const [operationType, setOperationType] = useState<CalendarBulkOperationType>('calendar_apply')
  const [conflictPolicy, setConflictPolicy] = useState<CalendarBulkOperationConflictPolicy>('skip_existing')
  const [reason, setReason] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [workStyleId, setWorkStyleId] = useState('')

  const { rows: userRows, addRow: addUserRow, updateRow: updateUserRow, removeRow: removeUserRow } =
    useEditableRows<UserRow>([{ userId: '' }])
  const {
    rows: entryRows,
    addRow: addEntryRow,
    updateRow: updateEntryRow,
    removeRow: removeEntryRow,
  } = useEditableRows<BulkEditEntryRow>([{ userId: '', workDate: '', scheduleState: 'WORK' }])

  const isEntryBased = operationType === 'bulk_edit'

  const buildTargetScope = (): Record<string, unknown> => {
    if (isEntryBased) {
      return {
        entries: entryRows
          .filter((row) => row.userId && row.workDate)
          .map((row) => ({ user_id: row.userId, work_date: row.workDate, schedule_state: row.scheduleState })),
      }
    }

    const scope: Record<string, unknown> = {
      user_ids: userRows.map((row) => row.userId).filter(Boolean),
      from,
      to,
    }
    if (operationType === 'calendar_apply') scope.work_style_id = workStyleId
    return scope
  }

  const canPreview = isEntryBased
    ? entryRows.some((row) => row.userId && row.workDate)
    : userRows.some((row) => row.userId) && Boolean(from) && Boolean(to) && (operationType !== 'calendar_apply' || Boolean(workStyleId))

  const { of, ofRow, ofAny, rest: previewRest } = fieldErrors(preview.error, [
    ...COMMON_ERROR_KEYS,
    ...(isEntryBased ? ENTRY_ERROR_KEYS : PERIOD_ERROR_KEYS),
    ...(!isEntryBased && operationType === 'calendar_apply' ? WORK_STYLE_ERROR_KEYS : []),
  ] as const)
  // 個別指定編集は、社員と対象日が入った行だけを送るため、422の行番号は送った行の順番になる。
  const sentEntryRowIds = entryRows.filter((row) => row.userId && row.workDate).map((row) => row.rowId)
  const entryRowError = (rowId: number) => {
    const index = sentEntryRowIds.indexOf(rowId)
    if (index < 0) return undefined
    return ofRow('target_scope.entries', index, 'user_id') ?? ofRow('target_scope.entries', index, 'work_date') ?? ofRow('target_scope.entries', index, 'schedule_state')
  }

  const handlePreview = () => {
    preview.mutate({
      operation_type: operationType,
      target_scope: buildTargetScope(),
      conflict_policy: conflictPolicy,
      reason: reason || '(未入力)',
    })
  }

  const handleApply = () =>
    apply
      .mutateAsync({
        operation_type: operationType,
        target_scope: buildTargetScope(),
        conflict_policy: conflictPolicy,
        reason,
      })
      .then(() => {
        notify.success('一括操作を適用しました')
        preview.reset()
      })

  return (
    <div className="flex flex-col gap-6">
      <PageHeader description="複数従業員の勤務予定を一括で適用・取消します。プレビューで確認してから確定します。" />
      <Card title="一括操作を作成">
        <FormLayout>
          <FormField label="操作種別" htmlFor="bulk-op-type" required error={of('operation_type')}>
            <NativeSelect
              id="bulk-op-type"
              value={operationType}
              onChange={(e) => {
                setOperationType(e.target.value as CalendarBulkOperationType)
                preview.reset()
              }}
            >
              {OPERATION_TYPE_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </NativeSelect>
          </FormField>

          <FormField label="競合時の方針" htmlFor="bulk-op-conflict-policy" required error={of('conflict_policy')}>
            <NativeSelect
              id="bulk-op-conflict-policy"
              value={conflictPolicy}
              onChange={(e) => setConflictPolicy(e.target.value as CalendarBulkOperationConflictPolicy)}
            >
              {CONFLICT_POLICY_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </NativeSelect>
          </FormField>

        <FormField label="理由" htmlFor="bulk-op-reason" required error={of('reason')}>
          <Textarea id="bulk-op-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
        </FormField>

        {!isEntryBased && (
          <>
            <FormRow>
              <FormField label="対象期間(開始)" htmlFor="bulk-op-from" required error={of('target_scope.from')}>
                <DatePicker id="bulk-op-from" value={from || undefined} onChange={(date) => setFrom(date ?? '')} />
              </FormField>
              <FormField label="対象期間(終了)" htmlFor="bulk-op-to" required error={of('target_scope.to')}>
                <DatePicker id="bulk-op-to" value={to || undefined} onChange={(date) => setTo(date ?? '')} />
              </FormField>
            </FormRow>

            {operationType === 'calendar_apply' && (
              <FormField label="勤務形態" htmlFor="bulk-op-work-style" required error={of('target_scope.work_style_id')}>
                <NativeSelect id="bulk-op-work-style" value={workStyleId} onChange={(e) => setWorkStyleId(e.target.value)}>
                  <option value="">選択してください</option>
                  {workStyles?.map((workStyle) => (
                    <option key={workStyle.id} value={workStyle.id}>
                      {workStyle.name}
                    </option>
                  ))}
                </NativeSelect>
              </FormField>
            )}

            <p className="mb-2 text-sm font-medium text-foreground">対象社員</p>
            <div className="mb-4 flex flex-col gap-2">
              {userRows.map((row) => (
                <div key={row.rowId} className="flex items-center gap-2">
                  <div className="flex-1">
                    <UserPicker
                      id={`bulk-op-user-${row.rowId}`}
                      value={row.userId || undefined}
                      onChange={(userId) => updateUserRow(row.rowId, { userId: userId ?? '' })}
                    />
                  </div>
                  <Button variant="secondary" onClick={() => removeUserRow(row.rowId)}>
                    削除
                  </Button>
                </div>
              ))}
              <Button variant="secondary" onClick={() => addUserRow({ userId: '' })}>
                社員を追加
              </Button>
              {ofAny('target_scope.user_ids').map((message) => (
                <p key={message} className="text-xs text-destructive">
                  {message}
                </p>
              ))}
            </div>
          </>
        )}
        </FormLayout>

        {isEntryBased && (
          <div className="mb-4">
            <p className="mb-2 text-sm font-medium text-foreground">対象社員・日付・勤務区分</p>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>社員</TableHead>
                  <TableHead>対象日</TableHead>
                  <TableHead>勤務区分</TableHead>
                  <TableHead />
                </TableRow>
              </TableHeader>
              <TableBody>
                {entryRows.map((row) => (
                  <TableRow key={row.rowId}>
                    <TableCell>
                      <UserPicker
                        id={`bulk-op-entry-user-${row.rowId}`}
                        value={row.userId || undefined}
                        onChange={(userId) => updateEntryRow(row.rowId, { userId: userId ?? '' })}
                      />
                    </TableCell>
                    <TableCell>
                      <DatePicker
                        aria-label="対象日"
                        value={row.workDate || undefined}
                        onChange={(date) => updateEntryRow(row.rowId, { workDate: date ?? '' })}
                      />
                    </TableCell>
                    <TableCell>
                      <NativeSelect
                        aria-label="勤務区分"
                        value={row.scheduleState}
                        onChange={(e) =>
                          updateEntryRow(row.rowId, { scheduleState: e.target.value as BulkEditEntryRow['scheduleState'] })
                        }
                      >
                        <option value="WORK">{workDayKindLabel('WORK')}</option>
                        <option value="OFF">{workDayKindLabel('OFF')}</option>
                        <option value="LEAVE">{workDayKindLabel('LEAVE')}</option>
                      </NativeSelect>
                    </TableCell>
                    <TableCell>
                      <Button variant="secondary" onClick={() => removeEntryRow(row.rowId)}>
                        削除
                      </Button>
                      {entryRowError(row.rowId) && <p className="mt-1 text-xs text-destructive">{entryRowError(row.rowId)}</p>}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
            <Button
              variant="secondary"
              className="mt-2"
              onClick={() => addEntryRow({ userId: '', workDate: '', scheduleState: 'WORK' })}
            >
              行を追加
            </Button>
            {ofAny('target_scope.entries').map((message) => (
              <p key={message} className="mt-1 text-xs text-destructive">
                {message}
              </p>
            ))}
          </div>
        )}

        <FormLayout>
          {!canPreview && (
            <p className="mb-2 text-xs text-muted-foreground">
              {isEntryBased
                ? '対象社員・対象日を1件以上入力してください。'
                : `対象社員を1名以上、対象期間(開始・終了)を入力してください${operationType === 'calendar_apply' ? '(会社カレンダー適用は勤務形態も必須)' : ''}。`}
            </p>
          )}
          {previewRest != null && <ErrorMessage error={previewRest} />}
          <FormActions>
            <Button isLoading={preview.isPending} disabled={!canPreview} onClick={handlePreview}>
              プレビューする
            </Button>
          </FormActions>
        </FormLayout>
      </Card>

      {preview.data && (
        <Card title="プレビュー結果">
          <dl className="mb-4 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
            <dt className="font-medium text-muted-foreground">対象件数</dt>
            <dd className="text-foreground">{preview.data.targets.length}件</dd>
            <dt className="font-medium text-muted-foreground">競合件数</dt>
            <dd className="text-foreground">{preview.data.conflict_count}件</dd>
            <dt className="font-medium text-muted-foreground">実行可否</dt>
            <dd>
              <Badge tone={preview.data.executable ? 'success' : 'danger'}>
                {preview.data.executable ? '実行可能' : '実行不可(競合あり)'}
              </Badge>
            </dd>
          </dl>

          {preview.data.targets.length > 0 && (
            <div className="mb-4 overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>社員</TableHead>
                    <TableHead>対象日</TableHead>
                    <TableHead>競合</TableHead>
                    <TableHead>結果</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {preview.data.targets.map((target) => (
                    <TableRow key={`${target.user_id}-${target.work_date}`}>
                      <TableCell>
                        {previewUserNames.get(target.user_id) ??
                          (previewUsers.isLoading ? '読み込み中…' : '社員(名前不明)')}
                      </TableCell>
                      <TableCell>{target.work_date}</TableCell>
                      <TableCell>{target.conflict ? 'あり' : 'なし'}</TableCell>
                      <TableCell>
                        <Badge tone={target.result === 'applied' ? 'success' : target.result === 'failed' ? 'danger' : 'neutral'}>
                          {target.result === 'applied' ? '適用' : target.result === 'failed' ? '失敗' : 'スキップ'}
                        </Badge>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}

          <FormLayout>
          {(!preview.data.executable || !reason) && (
            <p className="mb-2 text-xs text-muted-foreground">
              {!preview.data.executable && !reason
                ? '競合があり実行不可のため確定適用できません。理由を入力してください。'
                : !preview.data.executable
                  ? '競合があり実行不可のため確定適用できません。競合ポリシーを見直すか対象を変更してください。'
                  : '理由を入力してください。'}
            </p>
          )}
          <FormActions>
            <Button disabled={!preview.data.executable || !reason} onClick={() => setIsApplyConfirmOpen(true)}>
              この内容で確定適用する
            </Button>
          </FormActions>
          </FormLayout>
          <ConfirmActionDialog
            open={isApplyConfirmOpen}
            onOpenChange={(open) => {
              setIsApplyConfirmOpen(open)
              if (open) apply.reset()
            }}
            title="この内容で確定適用しますか?"
            description={`「${OPERATION_TYPE_OPTIONS.find((o) => o.value === operationType)?.label ?? operationType}」を対象${preview.data.targets.length}件に適用します。適用後は履歴から取り消せます。`}
            confirmLabel="確定適用する"
            confirmVariant="primary"
            isPending={apply.isPending}
            error={apply.error}
            onConfirm={handleApply}
          />
        </Card>
      )}

      <Card title="一括操作の履歴">
        {isLoadingHistory && <LoadingState />}
        {historyError && <ErrorMessage error={historyError} fallback="履歴の取得に失敗しました。" />}
        {!isLoadingHistory && !historyError && (history ?? []).length === 0 && (
          <EmptyState title="一括操作の履歴はまだありません。" />
        )}
        {!isLoadingHistory && !historyError && (history ?? []).length > 0 && (
          <ul className="divide-y divide-border">
            {(history ?? []).map((operation) => (
              <li key={operation.id} className="flex flex-wrap items-center gap-3 py-3">
                <div className="flex flex-1 flex-col">
                  <span className="text-sm font-medium text-foreground">
                    {OPERATION_TYPE_OPTIONS.find((o) => o.value === operation.operation_type)?.label ??
                      operation.operation_type}
                  </span>
                  <span className="text-sm text-muted-foreground">{operation.reason}</span>
                </div>
                <Badge tone={STATUS_TONE[operation.status] ?? 'neutral'}>
                  {STATUS_LABEL[operation.status] ?? operation.status}
                </Badge>
                {operation.status === 'applied' && (
                  <ConfirmActionDialog
                    triggerLabel="取消す"
                    title="この一括操作を取り消しますか?"
                    description="この操作で適用した予定・カレンダー設定がすべて元に戻ります。取消は元に戻せません。"
                    confirmLabel="取り消す"
                    isPending={revert.isPending && revert.variables === operation.id}
                    error={revert.variables === operation.id ? revert.error : undefined}
                    onConfirm={() =>
                      revert.mutateAsync(operation.id).then(() => notify.success('一括操作を取り消しました'))
                    }
                  />
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  )
}
