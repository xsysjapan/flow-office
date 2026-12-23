import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, CheckCircle2, ClipboardList, Inbox, type LucideIcon } from 'lucide-react'
import { Card } from '../../components/Card/Card'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { TodayAttendancePanel } from '../../components/TodayAttendancePanel/TodayAttendancePanel'
import { useAuth } from '../../auth/useAuth'
import { useBackOfficeTasks } from '../../hooks/useBackOfficeTasks'
import { useMyExpenseClaims } from '../../hooks/useExpenseClaims'
import { useMyWorkflowRequests, useWorkflowRequestsToApprove } from '../../hooks/useWorkflowRequests'

/** 業務ステータスのうち「まだ処理が完了していない」ものだけを件数に含める(差戻しは終わりの結果なので数えない)。 */
const PENDING_WORKFLOW_STATUSES = new Set(['submitted'])
const PENDING_EXPENSE_STATUSES = new Set(['in_review', 'returned'])

function DashboardCard({
  title,
  to,
  icon: Icon,
  children,
}: {
  title: string
  to: string
  icon: LucideIcon
  children: ReactNode
}) {
  return (
    <Card
      title={
        <span className="flex items-center gap-2">
          <Icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
          {title}
        </span>
      }
      navigation={
        <Link
          to={to}
          className="flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
        >
          詳しく見る
          <ArrowRight className="size-3.5 shrink-0" aria-hidden="true" />
        </Link>
      }
    >
      {children}
    </Card>
  )
}

function BigNumber({ value, unit }: { value: number; unit: string }) {
  return (
    <p className="text-3xl font-bold tabular-nums text-foreground">
      {value}
      <span className="ml-1 text-sm font-normal text-muted-foreground">{unit}</span>
    </p>
  )
}

/**
 * ログイン後の着地点。案C: 個々の勤怠入力・申請一覧・承認一覧を1画面から俯瞰できるように、
 * 各ドメインの既存データ取得手段(hooks)をそのまま束ねるだけの薄いダッシュボード。
 * 「今日の勤怠」は旧`/attendance`(TodayAttendancePage)の実体である`TodayAttendancePanel`を
 * そのまま組み込み、単なるサマリーカードではなく実際の打刻・当日勤怠編集をここで行える
 * ようにする(独立ページは廃止し、`/attendance`はこのホームへリダイレクトする)。
 * 申請センター統合APIは別タスクで新設中のため、それ以外のカードでは既存の個別カウントで
 * 代用する(対象外: 申請センター統合画面自体)。
 */
export function HomeDashboardPage() {
  const { user } = useAuth()
  const features = user?.effective_features
  const featureUnknown = features === undefined
  const has = (feature: string) => featureUnknown || Boolean(features?.includes(feature))

  const canSeeAttendance = has('attendance.entry')
  const canSeeWorkflow = has('workflow.requests')
  const canSeeExpense = has('backoffice.expenses')
  // 承認一覧の取得API(to-approve)は approval.execute を要求するため、Featureに加えて権限も見る。
  // 権限が未取得(undefined)の間はFeatureと同じく暫定的に許可する。
  const permissions = user?.effective_permissions
  const canApprove = permissions === undefined || permissions.includes('approval.execute')
  const canSeeApprovals =
    canApprove &&
    (has('attendance.timesheet') ||
      has('paid_leave.requests') ||
      has('workflow.requests') ||
      has('backoffice.expenses'))
  const canSeeBackOfficeTasks = has('backoffice.tasks')

  const { data: myRequests, isLoading: isRequestsLoading } = useMyWorkflowRequests({}, canSeeWorkflow)
  const { data: myExpenses, isLoading: isExpensesLoading } = useMyExpenseClaims(canSeeExpense)
  const { data: toApprove, isLoading: isApprovalsLoading } = useWorkflowRequestsToApprove(
    { status: 'submitted' },
    canSeeApprovals,
  )
  // 件数は1件だけ取得し、総件数(meta.total)を使う(一覧の1ページ分では件数が過少になるため)
  const { data: openTasks, isLoading: isTasksLoading } = useBackOfficeTasks(
    { assignee: 'me', status: 'open', perPage: 1 },
    canSeeBackOfficeTasks,
  )

  const pendingRequestCount =
    (myRequests?.data.filter((r) => PENDING_WORKFLOW_STATUSES.has(r.status)).length ?? 0) +
    (myExpenses?.data.filter((c) => PENDING_EXPENSE_STATUSES.has(c.status)).length ?? 0)

  const approvalCount = toApprove?.meta.total ?? 0
  const openTaskCount = openTasks?.meta.total ?? 0

  return (
    <div className="flex flex-col gap-6">
      {canSeeAttendance && <TodayAttendancePanel />}

      <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
        {canSeeWorkflow && (
          <DashboardCard title="自分の申請ステータス" to="/requests" icon={Inbox}>
            {isRequestsLoading || isExpensesLoading ? (
              <LoadingState />
            ) : (
              <div className="flex flex-col gap-1">
                <BigNumber value={pendingRequestCount} unit="件 対応中" />
                <p className="text-sm text-muted-foreground">
                  申請一覧のうち、提出済み・差戻し中の件数の合計です。
                </p>
              </div>
            )}
          </DashboardCard>
        )}

        {canSeeApprovals && (
          <DashboardCard title="承認待ち" to="/approvals" icon={CheckCircle2}>
            {isApprovalsLoading ? (
              <LoadingState />
            ) : (
              <div className="flex flex-col gap-1">
                <BigNumber value={approvalCount} unit="件 承認待ち" />
                <p className="text-sm text-muted-foreground">自分宛の承認待ち申請の件数です。</p>
              </div>
            )}
          </DashboardCard>
        )}

        {canSeeBackOfficeTasks && (
          <DashboardCard title="バックオフィスタスク" to="/backoffice-tasks" icon={ClipboardList}>
            {isTasksLoading ? (
              <LoadingState />
            ) : (
              <div className="flex flex-col gap-1">
                <BigNumber value={openTaskCount} unit="件 未完了" />
                <p className="text-sm text-muted-foreground">自分が担当する未完了タスクの件数です。</p>
              </div>
            )}
          </DashboardCard>
        )}
      </div>
    </div>
  )
}
