import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { BackLink } from '../../components/BackLink/BackLink'
import { ApiError } from '../../api/client'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormActions } from '../../components/FormActions/FormActions'
import { FormField } from '../../components/FormField/FormField'
import { FormLayout } from '../../components/FormLayout/FormLayout'
import { FormSection } from '../../components/FormSection/FormSection'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import { PermissionDenied } from '../../components/PermissionDenied/PermissionDenied'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { UserPicker } from '../../components/UserPicker/UserPicker'
import type { BackOfficeTaskStatus } from '../../api/types'
import {
  useAssignBackOfficeTask,
  useBackOfficeTask,
  useChangeBackOfficeTaskStatus,
} from '../../hooks/useBackOfficeTasks'
import { useAttendanceMonthById } from '../../hooks/useAttendance'
import { BACKOFFICE_TASK_STATUSES } from '../../utils/backOfficeTaskStatuses'
import { backOfficeTaskStatusLabel, backOfficeTaskTypeLabel, backOfficeTaskSourceTypeLabel } from '../../utils/statusLabels'
import { AttendanceMonthReferenceTabs } from '../attendance/AttendanceReferencePage'

/**
 * 月次勤怠承認(attendance.month_approved)から自動生成されたバックオフィスタスク専用の
 * 締め処理セクション。CSV/Excel出力・締める/締めを取り消すは管理画面の勤怠参照機能
 * (AttendanceReferencePage)と同一のAttendanceMonthReferenceTabsが権限に応じて表示するため、
 * ここでは対象月の解決だけを行う薄いラッパーにする。
 */
function AttendanceMonthConfirmationSection({ attendanceMonthId }: { attendanceMonthId: string }) {
  const { data: month, isLoading, error } = useAttendanceMonthById(attendanceMonthId)

  return (
    <div className="mt-5 border-t border-border pt-4">
      <h3 className="mb-3 text-sm font-semibold text-foreground">月次勤怠の締め処理</h3>

      {isLoading ? (
        <LoadingState />
      ) : error ? (
        <ErrorMessage error={error} fallback="月次勤怠の取得に失敗しました。" />
      ) : month ? (
        <AttendanceMonthReferenceTabs userId={month.user_id} yearMonth={month.year_month} />
      ) : null}
    </div>
  )
}


/** 担当者の変更・割り当てダイアログの説明(一括変更と同じ内容)。 */
const ASSIGN_DESCRIPTION =
  'ステータスは変わりません。未着手のタスクは確認中になります(申請種別の遷移ルールで許可されている場合)。新しい担当者と前の担当者に通知されます。'

/**
 * UC-11: バックオフィス処理タスクの詳細確認・担当者割り当て・状態更新。
 */
export function BackOfficeTaskDetailPage() {
  const { id } = useParams<{ id: string }>()
  const taskId = id ?? ''
  const { data: task, isLoading, error } = useBackOfficeTask(taskId)

  const assignTask = useAssignBackOfficeTask()
  const changeStatus = useChangeBackOfficeTaskStatus()

  const [assigned, setAssigned] = useState<{ id: string; name: string } | undefined>(undefined)
  const [status, setStatus] = useState<BackOfficeTaskStatus>('not_started')
  const [comment, setComment] = useState('')

  useEffect(() => {
    if (task?.status) setStatus(task.status)
  }, [task?.status])

  if (isLoading) return <LoadingState />
  if (error) {
    if (error instanceof ApiError && error.status === 403) return <PermissionDenied />
    return <ErrorMessage error={error} fallback="タスクの取得に失敗しました。" />
  }
  if (!task) return null

  const { label, tone } = backOfficeTaskStatusLabel(task.status)
  /** 選択肢は現在の状態と、遷移ルールで移れる状態だけ(APIが返さない場合は従来どおり全件)。 */
  const allowedNext = task.allowed_next_statuses
  const statusOptions = allowedNext
    ? BACKOFFICE_TASK_STATUSES.filter((option) => option === task.status || allowedNext.includes(option))
    : BACKOFFICE_TASK_STATUSES
  const noNextStatus = allowedNext !== undefined && allowedNext.length === 0
  const statusUnchanged = status === task.status
  /** 完了・取消のタスクは担当者を設定・変更できない(フォームを出さない)。 */
  const isClosedTask = task.status === 'completed' || task.status === 'cancelled'
  // 項目の下に出す422のキー。担当者の割り当ては完了・取消のタスクでは、状態の変更は変更できるステータスが無いときは描かない。
  const assignErrors = fieldErrors(assignTask.error, isClosedTask ? [] : ['assigned_user_id'])
  const statusErrors = fieldErrors(changeStatus.error, noNextStatus ? [] : ['status', 'comment'])

  return (
    <div className="flex flex-col gap-3">
      <BackLink />
      <Card title={task.title} actions={<Badge tone={tone}>{label}</Badge>}>
        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
          <dt className="font-medium text-muted-foreground">種別</dt>
          <dd className="text-foreground">{backOfficeTaskTypeLabel(task.task_type)}</dd>
          <dt className="font-medium text-muted-foreground">元データ</dt>
          <dd className="text-foreground">
            {backOfficeTaskSourceTypeLabel(task.source_type)} #{task.source_id}
          </dd>
          <dt className="font-medium text-muted-foreground">担当部署</dt>
          <dd className="text-foreground">{task.assigned_department ?? '未設定'}</dd>
          <dt className="font-medium text-muted-foreground">担当者</dt>
          <dd className="text-foreground">{task.assignee?.name ?? '未割り当て'}</dd>
          <dt className="font-medium text-muted-foreground">期限</dt>
          <dd className="text-foreground">{task.due_on ?? '未設定'}</dd>
          <dt className="font-medium text-muted-foreground">完了日時</dt>
          <dd className="text-foreground">{task.completed_at ?? '-'}</dd>
        </dl>

        {!isClosedTask && (
          <div className="mt-5 border-t border-border pt-4">
            <ConfirmActionDialog
              triggerLabel={task.assignee ? '担当者を変更' : '担当者を割り当てる'}
              triggerVariant="primary"
              title={task.assignee ? '担当者を変更しますか?' : '担当者を割り当てますか?'}
              description={ASSIGN_DESCRIPTION}
              confirmLabel={task.assignee ? '変更する' : '割り当てる'}
              confirmVariant="primary"
              confirmDisabled={!assigned}
              isPending={assignTask.isPending}
              error={assignErrors.rest}
              onOpenChange={(open) => {
                if (open) {
                  setAssigned(undefined)
                  assignTask.reset()
                }
              }}
              onConfirm={async () => {
                if (!assigned) return
                const wasAssigned = Boolean(task.assignee)
                await assignTask.mutateAsync({ id: taskId, assignedUserId: assigned.id })
                notify.success(
                  wasAssigned
                    ? `担当者を${assigned.name}さんに変更しました`
                    : `担当者を${assigned.name}さんに割り当てました`,
                )
              }}
            >
              <FormField label="担当者" htmlFor="assignee" error={assignErrors.of('assigned_user_id')}>
                <UserPicker
                  id="assignee"
                  value={assigned?.id}
                  onChange={(id, picked) => setAssigned(id && picked ? { id, name: picked.name } : undefined)}
                />
              </FormField>
              {!assigned && <p className="text-xs text-muted-foreground">担当者を選択してください</p>}
            </ConfirmActionDialog>
          </div>
        )}

        <FormSection title="状態を変更する">
          {noNextStatus ? (
            <p className="text-sm text-muted-foreground">この状態から変更できるステータスはありません</p>
          ) : (
            <FormLayout>
              <FormField label="状態" htmlFor="status" error={statusErrors.of('status')}>
                <NativeSelect
                  id="status"
                  value={status}
                  onChange={(e) => setStatus(e.target.value as BackOfficeTaskStatus)}
                >
                  {statusOptions.map((option) => (
                    <option key={option} value={option}>
                      {backOfficeTaskStatusLabel(option).label}
                    </option>
                  ))}
                </NativeSelect>
              </FormField>
              <FormField label="コメント(任意)" htmlFor="status-comment" error={statusErrors.of('comment')}>
                <Input id="status-comment" value={comment} onChange={(e) => setComment(e.target.value)} />
              </FormField>
              {statusUnchanged && (
                <p className="mb-2 text-xs text-muted-foreground">変更後のステータスを選択してください。</p>
              )}
              {statusErrors.rest != null && <ErrorMessage error={statusErrors.rest} />}
              <FormActions>
                <Button
                  isLoading={changeStatus.isPending}
                  disabled={statusUnchanged}
                  onClick={() =>
                    changeStatus.mutate(
                      { id: taskId, status, comment: comment || undefined },
                      {
                        onSuccess: () => {
                          notify.success(`ステータスを${backOfficeTaskStatusLabel(status).label}に変更しました`)
                          setComment('')
                        },
                      },
                    )
                  }
                >
                  状態を変更
                </Button>
              </FormActions>
            </FormLayout>
          )}
        </FormSection>

        {task.task_type === 'attendance_month_confirmation' && task.source_type === 'attendance_month' && (
          <AttendanceMonthConfirmationSection attendanceMonthId={task.source_id} />
        )}
      </Card>
    </div>
  )
}
