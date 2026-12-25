import { formatLeavePeriod, leaveDatesOf } from './leaveDates'
import type { BadgeTone } from '../components/Badge/Badge'
import type {
  AssetHistoryEventType,
  CompensatoryLeaveHistoryEventType,
  PaidLeaveHistoryEventType,
  SpecialLeaveHistoryEventType,
} from '../generated/historyEventTypes'
import type {
  Asset,
  AssetInstallationStatus,
  AssetLendingMethod,
  AssetLendingStatus,
  AssetLoanRequestStatus,
  AssetManagementType,
  AttendanceDayLeave,
  AttendanceDayStatus,
  AttendanceMonthStatus,
  BackOfficeTaskStatus,
  ExpenseClaimStatus,
  ExpensePaymentBearer,
  LegalHolidayWarning,
  PaidLeaveRequestStatus,
  PaidLeaveScheduleCategory,
  PaidLeaveScheduleStatus,
  PaidLeaveType,
  PunchStatus,
  PunchType,
  ShiftSwapRequestStatus,
  StoredEvent,
  WorkflowRequestStatus,
  WorkLocationType,
} from '../api/types'

export interface StatusMeta {
  label: string
  tone: BadgeTone
}

/** 却下による業務側の差戻し(`is_rejection`が true)の表示。バッジの色は却下と同じ danger。 */
const REJECTED_BUSINESS_META: StatusMeta = { label: '却下', tone: 'danger' }

/**
 * 業務側の状態の表示。`returned` が却下による差戻し(`isRejection`)のときだけ「却下」にし、
 * それ以外(印なし・差戻し)は従来の表示のまま。状態は`returned`のままで、印だけで表記を分ける(変更セット 20261224)。
 */
function businessStatusMeta(status: string, meta: StatusMeta, isRejection: boolean | null | undefined): StatusMeta {
  return status === 'returned' && isRejection === true ? REJECTED_BUSINESS_META : meta
}

/** 業務側の差戻しの語。却下による差戻し(`is_rejection`)は「却下」、それ以外は「差戻し」。文中・見出しに使う。 */
export function businessReturnedWord(isRejection: boolean | null | undefined): '却下' | '差戻し' {
  return isRejection === true ? '却下' : '差戻し'
}

const workflowRequestStatusMeta: Record<WorkflowRequestStatus, StatusMeta> = {
  draft: { label: '下書き', tone: 'neutral' },
  submitted: { label: '提出済み', tone: 'info' },
  approved: { label: '承認済み', tone: 'success' },
  returned: { label: '差戻し', tone: 'warning' },
  cancelled: { label: '取消', tone: 'danger' },
  rejected: { label: '却下', tone: 'danger' },
}

const attendanceMonthStatusMeta: Record<AttendanceMonthStatus, StatusMeta> = {
  not_submitted: { label: '未提出', tone: 'neutral' },
  submitted: { label: '提出済み', tone: 'info' },
  approved: { label: '承認済み', tone: 'success' },
  returned: { label: '差戻し', tone: 'warning' },
  closed: { label: '締め済み', tone: 'success' },
}

const attendanceDayStatusMeta: Record<AttendanceDayStatus, StatusMeta> = {
  not_started: { label: '未出勤', tone: 'neutral' },
  working: { label: '勤務中', tone: 'info' },
  on_break: { label: '休憩中', tone: 'warning' },
  clocked_out: { label: '退勤済み', tone: 'success' },
}

const paidLeaveRequestStatusMeta: Record<PaidLeaveRequestStatus, StatusMeta> = {
  submitted: { label: '申請中', tone: 'info' },
  approved: { label: '承認済み', tone: 'success' },
  returned: { label: '差戻し', tone: 'warning' },
  cancelled: { label: '取消', tone: 'danger' },
}

const shiftSwapRequestStatusMeta: Record<ShiftSwapRequestStatus, StatusMeta> = {
  submitted: { label: '申請中', tone: 'info' },
  approved: { label: '承認済み', tone: 'success' },
  returned: { label: '差戻し', tone: 'warning' },
  cancelled: { label: '取消', tone: 'danger' },
}

const paidLeaveTypeLabels: Record<PaidLeaveType, string> = {
  full: '全休',
  am_half: '午前半休',
  pm_half: '午後半休',
  hourly: '時間休',
}

const backOfficeTaskStatusMeta: Record<BackOfficeTaskStatus, StatusMeta> = {
  not_started: { label: '未着手', tone: 'neutral' },
  in_review: { label: '確認中', tone: 'info' },
  needs_fix: { label: '要修正', tone: 'warning' },
  processing: { label: '処理中', tone: 'info' },
  ordered: { label: '発注済み', tone: 'info' },
  payment_scheduled: { label: '支払予定', tone: 'info' },
  shipped: { label: '発送済み', tone: 'success' },
  completed: { label: '完了', tone: 'success' },
  cancelled: { label: '取消', tone: 'danger' },
}

export function workflowRequestStatusLabel(status: WorkflowRequestStatus): StatusMeta {
  return workflowRequestStatusMeta[status]
}

const CANCELLABLE_WORKFLOW_REQUEST_STATUSES: WorkflowRequestStatus[] = ['draft', 'submitted']

/** 申請者が取り消せる状態か(まだ確定していない下書き・提出中。差戻しは終わりの結果で取り消せない)。 */
export function isWorkflowRequestCancellable(status: WorkflowRequestStatus): boolean {
  return CANCELLABLE_WORKFLOW_REQUEST_STATUSES.includes(status)
}

const expenseClaimStatusMeta: Record<ExpenseClaimStatus, StatusMeta> = {
  draft: { label: '下書き', tone: 'neutral' },
  in_review: { label: '申請中', tone: 'info' },
  returned: { label: '差戻し', tone: 'warning' },
  approved: { label: '承認済み', tone: 'success' },
  cancelled: { label: '取消', tone: 'danger' },
}

export function expenseClaimStatusLabel(status: ExpenseClaimStatus, isRejection?: boolean | null): StatusMeta {
  return businessStatusMeta(status, expenseClaimStatusMeta[status], isRejection)
}

/** 申請者が明細・タイトルを編集し続けられる状態か(下書き・差戻し)。 */
export function isExpenseClaimEditable(status: ExpenseClaimStatus): boolean {
  return status === 'draft' || status === 'returned'
}

/** 申請者が精算自体を削除できる状態か(まだ提出していない下書きのみ)。 */
export function isExpenseClaimDeletable(status: ExpenseClaimStatus): boolean {
  return status === 'draft'
}

const CANCELLABLE_EXPENSE_CLAIM_STATUSES: ExpenseClaimStatus[] = ['draft', 'in_review', 'returned']

/** 申請者が取り消せる状態か(まだ確定していない下書き・申請中・差戻し)。 */
export function isExpenseClaimCancellable(status: ExpenseClaimStatus): boolean {
  return CANCELLABLE_EXPENSE_CLAIM_STATUSES.includes(status)
}

const paymentBearerLabels: Record<ExpensePaymentBearer, string> = {
  employee: '個人立替',
  company: '会社支払い',
  corporate_card: '法人カード',
  customer: '先方負担',
  other: 'その他',
}

/** 「経費精算機能 設計・実装指示書」6.4: 誰が支払ったかの表示ラベル。 */
export function paymentBearerLabel(bearer: ExpensePaymentBearer): string {
  return paymentBearerLabels[bearer]
}

export function attendanceMonthStatusLabel(status: AttendanceMonthStatus, isRejection?: boolean | null): StatusMeta {
  return businessStatusMeta(status, attendanceMonthStatusMeta[status], isRejection)
}

/**
 * 1か月単位の月次勤怠の画面(「出力」カード)からCSV・Excelを出力できる状態。backendの抽出条件
 * (ExportController::resolveExportableStatuses)と揃える(`include_submitted=true`を付けたとき)。
 * 差戻し・未提出の月は出力できない。一括出力(勤怠出力画面)と外部連携は承認済み・締め済みのみ。
 */
export const ATTENDANCE_MONTH_EXPORTABLE_STATUSES: AttendanceMonthStatus[] = ['submitted', 'approved', 'closed']

/** UC-C005: シフト制勤務者の法定休日要件不足を1行の警告文言に整形する。 */
export function legalHolidayWarningLabel(warning: LegalHolidayWarning): string {
  const rule = warning.rule === 'four_weeks_four_days' ? '4週4日以上' : '毎週1日'
  return `法定休日不足(${rule}, ${warning.period_start}〜${warning.period_end}: ${warning.legal_holiday_count}/${warning.required_count}日)`
}

export function attendanceDayStatusLabel(status: AttendanceDayStatus): StatusMeta {
  return attendanceDayStatusMeta[status]
}

const LEAVE_KIND_LABELS: Record<AttendanceDayLeave['leave_kind'], string> = {
  paid: '有給休暇',
  special: '特別休暇',
  compensatory: '代休',
}

/**
 * 勤怠日の休暇(休暇ビュー`leaves`の行)を表示文言にする。種類と取得単位を示す
 * (例: 有給休暇(全休)・代休(午前半休))。複数あれば複数返す。
 * 休暇は勤怠日のstatusやwork_type(作業内容)では表さないため、表示は必ずこの一覧から行う。
 */
export function attendanceDayLeaveLabels(leaves: AttendanceDayLeave[] | undefined): string[] {
  return (leaves ?? []).map((leave) => `${LEAVE_KIND_LABELS[leave.leave_kind]}(${paidLeaveTypeLabels[leave.unit]})`)
}

/**
 * 勤怠日1件分の表示ラベル。休暇がある日は休暇ラベルを表示し(複数は「・」で連結)、
 * 休暇が無い日はattendanceDayStatusLabel()と同じstatusベースの表示にフォールバックする。
 * 休暇の日は status が 'clocked_out' になっていなくても休暇ラベルを優先する。
 */
export function attendanceDayDisplayLabel(day: {
  status: AttendanceDayStatus
  leaves?: AttendanceDayLeave[]
}): StatusMeta {
  const labels = attendanceDayLeaveLabels(day.leaves)
  if (labels.length > 0) {
    return { label: labels.join('・'), tone: 'info' }
  }
  return attendanceDayStatusLabel(day.status)
}

interface ScheduleHolidayInfo {
  is_legal_holiday?: boolean
  is_company_holiday?: boolean
  is_working_day?: boolean
}

/** 勤務予定(schedule)から、その日が休日として計画されているかどうかのバッジを返す。
 *  休日でなければnull。 */
export function attendanceScheduleHolidayLabel(schedule: ScheduleHolidayInfo | null | undefined): StatusMeta | null {
  if (!schedule) return null
  if (schedule.is_legal_holiday) return { label: '法定休日', tone: 'danger' }
  if (schedule.is_company_holiday || schedule.is_working_day === false) return { label: '所定休日', tone: 'warning' }
  return null
}

/**
 * 1日分の「休みの予定」バッジ。法定/所定休日 → 祝日名 → 休暇(申請中・承認済)の順。何もなければ空配列。
 */
export function attendanceDayOffBadges(
  schedule: (ScheduleHolidayInfo & { public_holiday_name?: string | null }) | null | undefined,
  leaves: AttendanceDayLeave[] | undefined,
): StatusMeta[] {
  const badges: StatusMeta[] = []
  const holiday = attendanceScheduleHolidayLabel(schedule)
  if (holiday) badges.push(holiday)
  if (schedule?.public_holiday_name) badges.push({ label: schedule.public_holiday_name, tone: 'neutral' })
  for (const label of attendanceDayLeaveLabels(leaves)) badges.push({ label, tone: 'info' })
  return badges
}

interface AttendanceDayRecordInfo {
  status: AttendanceDayStatus
  leaves?: AttendanceDayLeave[]
  actual_start_at?: string | null
  actual_end_at?: string | null
}

function hasActualAttendanceRecord(day: AttendanceDayRecordInfo | null | undefined): boolean {
  if (!day) return false
  // 休暇だけの日(実績なし・休暇あり)も、休暇ラベルを所定休日より優先して見せるため記録ありとする。
  return day.status !== 'not_started' || Boolean(day.actual_start_at) || Boolean(day.actual_end_at) || (day.leaves?.length ?? 0) > 0
}

/**
 * 週次・月次・日次の各画面で共通の、勤怠日1行分の表示ラベル。休日出勤等で実績(day)が
 * 既にある場合は、その実績の状態(退勤済み等)を優先する。休日出勤という区分そのものは
 * 別途day_classification/公休名の表示で示すため、ここでは「勤務予定が休日だから」という
 * 理由だけで実績の状態バッジを隠さない。実績がまだ無い日は、勤務予定(schedule)が休日かどうか
 * を先に見せる(その日の予定が分かるようにする)。
 */
export function attendanceRowDisplayLabel(
  day: AttendanceDayRecordInfo | null | undefined,
  schedule?: ScheduleHolidayInfo | null,
): StatusMeta {
  if (!hasActualAttendanceRecord(day)) {
    const holidayMeta = attendanceScheduleHolidayLabel(schedule)
    if (holidayMeta) return holidayMeta
  }
  if (day) return attendanceDayDisplayLabel(day)
  return { label: '未入力', tone: 'neutral' }
}

export function backOfficeTaskStatusLabel(status: BackOfficeTaskStatus): StatusMeta {
  return backOfficeTaskStatusMeta[status]
}

export function paidLeaveRequestStatusLabel(status: PaidLeaveRequestStatus, isRejection?: boolean | null): StatusMeta {
  return businessStatusMeta(status, paidLeaveRequestStatusMeta[status], isRejection)
}

export function shiftSwapRequestStatusLabel(status: ShiftSwapRequestStatus, isRejection?: boolean | null): StatusMeta {
  return businessStatusMeta(status, shiftSwapRequestStatusMeta[status], isRejection)
}

const paidLeaveScheduleStatusMeta: Record<PaidLeaveScheduleStatus, StatusMeta> = {
  Scheduled: { label: '予定', tone: 'neutral' },
  AssessmentPending: { label: '判定待ち', tone: 'neutral' },
  Eligible: { label: '付与対象', tone: 'success' },
  NotEligible: { label: '対象外', tone: 'warning' },
  NeedsReview: { label: '要確認', tone: 'warning' },
  Granted: { label: '付与済み', tone: 'success' },
  Cancelled: { label: '取消', tone: 'neutral' },
}

export function paidLeaveScheduleStatusLabel(status: PaidLeaveScheduleStatus): StatusMeta {
  return paidLeaveScheduleStatusMeta[status]
}

const paidLeaveScheduleCategoryLabels: Record<PaidLeaveScheduleCategory, string> = {
  normal: '通常',
  proportional: '比例',
  shift: 'シフト',
  needs_review: '要確認',
}

export function paidLeaveScheduleCategoryLabel(category: PaidLeaveScheduleCategory): string {
  return paidLeaveScheduleCategoryLabels[category]
}

export function paidLeaveTypeLabel(leaveType: PaidLeaveType): string {
  return paidLeaveTypeLabels[leaveType]
}

const workLocationTypeLabels: Record<WorkLocationType, string> = {
  office: '出社',
  remote: '在宅',
  client_site: '客先',
  business_trip: '出張',
  direct_to_site: '直行',
  direct_from_site: '直帰',
  other: 'その他',
}

/** attendance_days.work_location_type(出社/在宅/客先等)のセレクト肢一覧。 */
export const WORK_LOCATION_TYPE_OPTIONS: Array<{ value: WorkLocationType; label: string }> = (
  Object.entries(workLocationTypeLabels) as Array<[WorkLocationType, string]>
).map(([value, label]) => ({ value, label }))

export function workLocationTypeLabel(type: WorkLocationType): string {
  return workLocationTypeLabels[type]
}

const punchTypeLabels: Record<PunchType, string> = {
  clock_in: '出勤',
  break_start: '休憩開始',
  break_end: '休憩終了',
  clock_out: '退勤',
}

const punchStatusMeta: Record<PunchStatus, StatusMeta> = {
  active: { label: '有効', tone: 'neutral' },
  corrected: { label: '訂正済み', tone: 'info' },
  deleted: { label: '削除済み', tone: 'danger' },
}

export function punchTypeLabel(type: PunchType): string {
  return punchTypeLabels[type]
}

export function punchStatusLabel(status: PunchStatus): StatusMeta {
  return punchStatusMeta[status]
}

/**
 * 有給・特別休暇・代休の履歴イベントは「ドメイン.種別」の形で、末尾の種別(grant_created/request_approved等)で
 * 表示を引き当てる。文脈をまたいで同じ種別名は同じ意味で使う(口座は grant_*・usage_*、申請は requested 等の
 * 申請種別。有給の申請集約は requested/approved/returned/cancelled/resubmitted/shared、特別休暇・代休は request_*)。
 * 本変更前の種別(paid_leave.granted・special_leave.used 等)は作り直しで無くなったため扱わない。
 */
/** 「ドメイン.種別」から末尾の種別を取り出す型(ドメイン名にはドットを含まない前提)。 */
type EventSuffix<T extends string> = T extends `${string}.${infer S}` ? S : never

/** 生成ファイルの種別一覧(backend の events:export-history-types)から、キーの漏れを型で検出する。 */
const leaveEventSuffixMeta: Record<
  EventSuffix<PaidLeaveHistoryEventType | SpecialLeaveHistoryEventType | CompensatoryLeaveHistoryEventType>,
  StatusMeta
> = {
  grant_created: { label: '付与', tone: 'success' },
  grant_registered: { label: '付与', tone: 'success' },
  grant_manually_granted: { label: '付与', tone: 'success' },
  grant_warning_raised: { label: '警告', tone: 'warning' },
  /** 有給・特別休暇の付与取消(口座の RevokePaidLeaveGrant・RevokeSpecialLeaveAccountGrant)。 */
  grant_revoked: { label: '取消', tone: 'danger' },
  /** 有給・特別休暇の付与日数の変更(grant_amount_changed)。 */
  grant_amount_changed: { label: '付与日数の変更', tone: 'info' },
  /** 有給の付与日の変更(grant_date_changed)。 */
  grant_date_changed: { label: '付与日の変更', tone: 'info' },
  /** 有給の有効期限の変更(grant_expiry_changed)。 */
  grant_expiry_changed: { label: '有効期限の変更', tone: 'info' },
  /** 代休固有: 休日出勤実績からの自動計上(下書き)。 */
  grant_synced: { label: '自動計上', tone: 'success' },
  /** 代休固有: 月次確定前の下書き付与の取消。 */
  grant_removed: { label: '計上取消', tone: 'danger' },
  /** 代休固有: 月次確定により付与が使用可能になった。 */
  grant_confirmed: { label: '確定', tone: 'success' },
  /** 代休固有: 確定後の付与取消。 */
  grant_cancelled: { label: '取消', tone: 'danger' },
  requested: { label: '申請', tone: 'info' },
  approved: { label: '承認', tone: 'success' },
  returned: { label: '差戻し', tone: 'warning' },
  cancelled: { label: '取消', tone: 'danger' },
  resubmitted: { label: '再申請', tone: 'info' },
  shared: { label: '連携', tone: 'neutral' },
  /** 承認済みの休暇の取消の申請(承認が必要な設定)の開始・終わり(承認・差戻し・取下げ)。 */
  cancellation_requested: { label: '取消の申請', tone: 'info' },
  cancellation_ended: { label: '取消の申請の終了', tone: 'neutral' },
  request_approved: { label: '承認', tone: 'success' },
  request_returned: { label: '差戻し', tone: 'warning' },
  request_cancelled: { label: '取消', tone: 'danger' },
  request_resubmitted: { label: '再申請', tone: 'info' },
  request_shared: { label: '連携', tone: 'neutral' },
  usage_designated: { label: '消化指定', tone: 'info' },
  usage_confirmed: { label: '消化', tone: 'info' },
  usage_cancelled: { label: '消化取消', tone: 'warning' },
  usage_allocated: { label: '充当', tone: 'info' },
  usage_allocation_released: { label: '充当取消', tone: 'warning' },
  /** 代休固有: 付与の確定後に、未充当の消化を確定した付与へ充当した(口座単位の再計画)。 */
  unallocated_usage_allocated: { label: '未充当の充当', tone: 'info' },
}

/** 取消の申請の終わりの詳細文(outcome: approved=承認、returned=差戻し・却下、cancelled=取下げ等)。 */
function cancellationEndedDetail(domainLabel: string, outcome: unknown, isRejection: unknown): string {
  if (outcome === 'approved') return `${domainLabel}の取消の申請が承認されました`
  if (outcome === 'returned' && isRejection === true) return `${domainLabel}の取消の申請が却下されました(休暇はそのままです)`
  if (outcome === 'returned') return `${domainLabel}の取消の申請が差し戻されました(休暇はそのままです)`
  return `${domainLabel}の取消の申請が取り下げられました(休暇はそのままです)`
}

/** 実行時に未知の種別が来た場合の表示名。イベントコードは利用者に見せない。 */
const UNKNOWN_EVENT_LABEL = 'その他'

/** Recordから自身のキーだけを引く(Object.prototype由来の値を拾わない)。 */
function ownValue<T>(record: Record<string, T>, key: string): T | undefined {
  return Object.prototype.hasOwnProperty.call(record, key) ? record[key] : undefined
}

function leaveEventTypeLabel(eventType: string, isRejection?: boolean | null): StatusMeta {
  const suffix = eventType.split('.').slice(1).join('.')
  const meta = ownValue(leaveEventSuffixMeta, suffix) ?? { label: UNKNOWN_EVENT_LABEL, tone: 'neutral' }
  // 差戻しのイベントは、却下による差戻し(payload.is_rejection)のとき「却下」と表示する(印なしの旧イベントは差戻し)。
  return (suffix === 'returned' || suffix === 'request_returned') && isRejection === true ? REJECTED_BUSINESS_META : meta
}

export function paidLeaveEventTypeLabel(eventType: string, isRejection?: boolean | null): StatusMeta {
  return leaveEventTypeLabel(eventType, isRejection)
}

export function specialLeaveEventTypeLabel(eventType: string, isRejection?: boolean | null): StatusMeta {
  return leaveEventTypeLabel(eventType, isRejection)
}

/** 申請イベントの日の表示(`dates`があればその期間、旧イベントは`target_date`の1日)。 */
function requestedDatesLabel(payload: Record<string, unknown>): string {
  const dates = Array.isArray(payload.dates) ? (payload.dates as string[]) : []
  const targetDate = typeof payload.target_date === 'string' ? payload.target_date : null
  return formatLeavePeriod(leaveDatesOf({ dates, target_date: targetDate }))
}

/**
 * 有給・特別休暇履歴の各イベントを、payloadの内容を使って人が読める1行に整形する。
 * イベントの種類ごとにpayloadの形が異なるため(docs/17-events.md参照)、末尾の種別
 * (leaveEventTypeLabelと同じ考え方)で分岐して必要なフィールドだけを取り出す。
 * 有給には無い(法定の時効が無い)特別休暇の無期限付与に対応するため、`expires_on`が
 * 無い場合は「有効期限なし」と表示する。未知の種別はイベントコードを見せず空文字を返す。
 */
function leaveEventDetail(event: StoredEvent, domainLabel: string): string {
  const payload = event.payload
  const suffix = event.event_type.split('.').slice(1).join('.') as EventSuffix<
    PaidLeaveHistoryEventType | SpecialLeaveHistoryEventType
  >

  switch (suffix) {
    case 'grant_created':
    case 'grant_registered': {
      const expiry = payload.expires_on ? `有効期限 ${payload.expires_on}` : '有効期限なし'
      return `${payload.granted_days}日を付与(${expiry})`
    }
    case 'grant_amount_changed': {
      const reason = payload.reason ? `(${payload.reason})` : ''
      return `付与日数を${payload.new_granted_days}日に変更${reason}`
    }
    case 'grant_revoked': {
      const reason = payload.reason ? `(${payload.reason})` : ''
      return `付与を取り消しました${reason}`
    }
    case 'grant_date_changed': {
      const reason = payload.reason ? `(${payload.reason})` : ''
      return `付与日を${payload.new_granted_on}に変更${reason}`
    }
    case 'grant_expiry_changed': {
      const reason = payload.reason ? `(${payload.reason})` : ''
      return `有効期限を${payload.new_expires_on}に変更${reason}`
    }
    case 'usage_designated': {
      // 時間単位の消化は有給(hours)と特別休暇(used_minutes)でキーが異なる。どちらも無ければ日数で表示する。
      let amount: string
      if (payload.hours !== null && payload.hours !== undefined) {
        amount = `${payload.hours}時間`
      } else if (payload.used_minutes !== null && payload.used_minutes !== undefined) {
        const usedMinutes = Number(payload.used_minutes)
        const hours = Math.floor(usedMinutes / 60)
        const minutes = usedMinutes % 60
        amount = `${hours > 0 ? `${hours}時間` : ''}${minutes > 0 ? `${minutes}分` : ''}`
      } else {
        amount = `${payload.used_days}日`
      }
      return `対象日 ${payload.used_on} に${amount}の消化を指定`
    }
    case 'usage_allocated':
      return `付与へ${payload.allocated_days}日を充当`
    case 'usage_allocation_released':
      return `付与への充当${payload.released_days}日を解除`
    case 'shared':
    case 'request_shared':
      return '申請がワークフローに連携されました'
    case 'requested':
      return `対象日 ${requestedDatesLabel(payload)} の${paidLeaveTypeLabel(payload.leave_type as PaidLeaveType)}を申請(${payload.requested_days}日)`
    case 'approved':
    case 'request_approved':
      return `${domainLabel}申請が承認されました`
    case 'returned':
    case 'request_returned':
      return `${domainLabel}申請が${payload.is_rejection === true ? '却下' : '差し戻'}されました: ${payload.comment}`
    case 'cancelled':
    case 'request_cancelled':
      return `${domainLabel}申請を取り消しました`
    case 'resubmitted':
    case 'request_resubmitted':
      return `${domainLabel}申請が再提出されました`
    case 'usage_confirmed':
      return `${domainLabel}の消化が確定しました`
    case 'usage_cancelled':
      return `${domainLabel}の消化を取り消しました`
    case 'grant_warning_raised':
      return String(payload.message)
    case 'cancellation_requested':
      return `${domainLabel}の取消を申請しました`
    case 'cancellation_ended':
      return cancellationEndedDetail(domainLabel, payload.outcome, payload.is_rejection)
    default: {
      // 生成された種別の全件を扱っていれば never になる。種別を足して詳細文を足し忘れると tsc が失敗する。
      const unhandled: never = suffix
      void unhandled
      return ''
    }
  }
}

export function paidLeaveEventDetail(event: StoredEvent): string {
  return leaveEventDetail(event, '有給')
}

export function specialLeaveEventDetail(event: StoredEvent): string {
  return leaveEventDetail(event, '特別休暇')
}

export function compensatoryLeaveEventTypeLabel(eventType: string, isRejection?: boolean | null): StatusMeta {
  return leaveEventTypeLabel(eventType, isRejection)
}

/**
 * 代休履歴の各イベントを、payloadの内容を使って人が読める1行に整形する。代休は
 * 有給・特別休暇と付与の仕組み(休日出勤実績からの自動計上→月次確定、または手動付与)が
 * 異なり、payloadの形も別イベントごとに大きく違うため、共通のleaveEventDetail()には
 * 寄せず専用の関数として実装する(docs/17-events.md参照)。
 */
export function compensatoryLeaveEventDetail(event: StoredEvent): string {
  const payload = event.payload
  const suffix = event.event_type.split('.').slice(1).join('.') as EventSuffix<CompensatoryLeaveHistoryEventType>

  switch (suffix) {
    case 'grant_synced':
      return `対象日 ${payload.source_work_date} の休日出勤分として${payload.granted_days}日を自動計上`
    case 'grant_manually_granted': {
      const expiry = payload.expires_on ? `有効期限 ${payload.expires_on}` : '有効期限なし'
      return `対象日 ${payload.source_work_date} の休日出勤分として${payload.granted_days}日を手動付与(${expiry})`
    }
    case 'grant_confirmed':
      return '代休の付与が確定しました'
    case 'grant_removed':
      return `付与前に取り消されました: ${payload.reason}`
    case 'grant_cancelled':
      return `付与が取り消されました${payload.reason ? `(${payload.reason})` : ''}`
    case 'usage_designated':
      return `対象日 ${payload.used_on} に${payload.used_days}日の消化を指定`
    case 'usage_confirmed':
      return '代休の消化が確定しました'
    case 'usage_cancelled':
      return '代休の消化を取り消しました'
    case 'requested':
      return `対象日 ${requestedDatesLabel(payload)} の${paidLeaveTypeLabel(payload.leave_type as PaidLeaveType)}を申請(${payload.requested_days}日)`
    case 'request_approved':
      return '代休申請が承認されました'
    case 'request_returned':
      return `代休申請が${payload.is_rejection === true ? '却下' : '差し戻'}されました: ${payload.comment}`
    case 'request_cancelled':
      return '代休申請を取り消しました'
    case 'request_resubmitted':
      return '代休申請が再提出されました'
    case 'request_shared':
      return '申請がワークフローに連携されました'
    case 'cancellation_requested':
      return '代休の取消を申請しました'
    case 'cancellation_ended':
      return cancellationEndedDetail('代休', payload.outcome, payload.is_rejection)
    case 'unallocated_usage_allocated': {
      // 再計画の対象は未充当の消化記録の一覧(usages)。件数で示す(充当の内訳は付与の画面で確認する)。
      const count = Array.isArray(payload.usages) ? payload.usages.length : 0
      return `未充当の消化${count}件を付与へ充当`
    }
    default: {
      // 生成された種別の全件を扱っていれば never になる。種別を足して詳細文を足し忘れると tsc が失敗する。
      const unhandled: never = suffix
      void unhandled
      return ''
    }
  }
}

const workflowRequestHistoryActionLabels: Record<string, string> = {
  drafted: '下書き作成',
  submitted: '提出',
  approved: '承認',
  returned: '差戻し',
  cancelled: '取消',
  rejected: '却下',
}

export function workflowRequestHistoryActionLabel(action: string): string {
  return workflowRequestHistoryActionLabels[action] ?? action
}

// --- 備品管理 (docs/changesets/20260830-equipment-management/spec.md) ---

const assetManagementTypeLabels: Record<AssetManagementType, string> = {
  lending: '貸出品',
  installation: '設置品',
}

export function assetManagementTypeLabel(type: AssetManagementType): string {
  return assetManagementTypeLabels[type]
}

const assetLendingMethodLabels: Record<AssetLendingMethod, string> = {
  self_service: 'セルフ貸出',
  backoffice: 'バックオフィス貸与',
  approval: '承認制',
}

export function assetLendingMethodLabel(method: AssetLendingMethod): string {
  return assetLendingMethodLabels[method]
}

const assetLendingStatusMeta: Record<AssetLendingStatus, StatusMeta> = {
  available: { label: '利用可能', tone: 'success' },
  loaned: { label: '貸出中', tone: 'info' },
  repair: { label: '修理中', tone: 'warning' },
  lost: { label: '紛失', tone: 'danger' },
  disposed: { label: '廃棄済み', tone: 'neutral' },
}

export function assetLendingStatusLabel(status: AssetLendingStatus): StatusMeta {
  return assetLendingStatusMeta[status]
}

const assetInstallationStatusMeta: Record<AssetInstallationStatus, StatusMeta> = {
  stored: { label: '保管中', tone: 'neutral' },
  installed: { label: '設置中', tone: 'success' },
  repair: { label: '修理中', tone: 'warning' },
  lost: { label: '紛失', tone: 'danger' },
  disposed: { label: '廃棄済み', tone: 'neutral' },
}

export function assetInstallationStatusLabel(status: AssetInstallationStatus): StatusMeta {
  return assetInstallationStatusMeta[status]
}

const assetLoanRequestStatusMeta: Record<AssetLoanRequestStatus, StatusMeta> = {
  pending: { label: '承認待ち', tone: 'info' },
  approved: { label: '承認済み(未貸与)', tone: 'success' },
  rejected: { label: '却下', tone: 'danger' },
  withdrawn: { label: '取下げ', tone: 'neutral' },
  cancelled: { label: '取消', tone: 'danger' },
  returned: { label: '差戻し', tone: 'warning' },
  lent: { label: '貸与済み', tone: 'success' },
}

export function assetLoanRequestStatusLabel(status: AssetLoanRequestStatus): StatusMeta {
  return assetLoanRequestStatusMeta[status]
}

/** 一覧行の「現在の状況」1セル分の要約(spec「UI設計方針」相当: 貸出中なら誰へ、
 *  設置品なら設置場所、それ以外は状態バッジのラベルのみ)。 */
export function assetStatusSummary(asset: Pick<Asset, 'management_type' | 'lending_status' | 'installation_status' | 'current_loan' | 'current_placement'>): string {
  if (asset.management_type === 'lending') {
    if (asset.lending_status === 'loaned') {
      return `貸出中: ${asset.current_loan?.borrower?.name ?? '不明'}`
    }
    return asset.lending_status ? assetLendingStatusLabel(asset.lending_status).label : ''
  }
  if (asset.installation_status === 'installed') {
    return `設置中: ${asset.current_placement?.location_text ?? '不明'}`
  }
  return asset.installation_status ? assetInstallationStatusLabel(asset.installation_status).label : ''
}

const assetHistoryEventTypeLabels: Record<AssetHistoryEventType, string> = {
  'asset.registered': '登録',
  'asset.details_updated': '詳細編集',
  'asset.deleted': '削除',
  'asset.management_type_changed': '管理区分変更',
  'asset.lending_method_changed': '貸出方式変更',
  'asset.qr_code_reissued': 'QRコード再発行',
  'asset.default_location_set': '通常配置場所設定',
  'asset.loaned': '貸与',
  'asset.returned': '返却',
  'asset.installed': '設置',
  'asset.relocated': '移設',
  'asset.removed_from_installation': '撤去',
  'asset.repair_started': '修理開始',
  'asset.repair_completed': '修理完了',
  'asset.reported_lost': '紛失登録',
  'asset.recovered_from_lost': '発見',
  'asset.disposed': '廃棄',
}

export function assetHistoryEventTypeLabel(eventType: string): string {
  return ownValue(assetHistoryEventTypeLabels, eventType) ?? UNKNOWN_EVENT_LABEL
}

/**
 * APIの列挙値(内部コード)を画面に出すときの表示名。未知の値はそのまま返す
 * (spec: docs/changesets/20261124-list-display-fixes/spec.md 論点1)。
 */
function labelOrRaw(labels: Record<string, string>, value: string): string {
  return Object.prototype.hasOwnProperty.call(labels, value) ? labels[value] : value
}

const backOfficeTaskTypeLabels: Record<string, string> = {
  attendance_month_confirmation: '月次勤怠の確定',
  expense_reimbursement: '経費の精算',
}

/** タスクの種別。既知のコードは表示名にし、申請種別で管理者が付けた語などの未知の値はそのまま返す。 */
export function backOfficeTaskTypeLabel(taskType: string): string {
  return labelOrRaw(backOfficeTaskTypeLabels, taskType)
}

const backOfficeTaskSourceTypeLabels: Record<string, string> = {
  attendance_month: '月次勤怠',
  workflow_request: '申請',
  expense_claim: '経費精算',
}

/** タスクの元データの種類(`backoffice_tasks.source_type`)。 */
export function backOfficeTaskSourceTypeLabel(sourceType: string): string {
  return labelOrRaw(backOfficeTaskSourceTypeLabels, sourceType)
}

const backOfficeTaskCategoryLabels: Record<string, string> = {
  attendance_month: '月次勤怠の確定',
  expense_claim: '経費の精算',
  workflow_request: '申請の処理',
}

/** タスクの種別(作成経路=`source_type`)の区分名。一覧の種別列と種別の絞り込みで使う。未知の値はそのまま返す。 */
export function backOfficeTaskCategoryLabel(sourceType: string): string {
  return labelOrRaw(backOfficeTaskCategoryLabels, sourceType)
}

const groupStatusLabels: Record<string, string> = {
  active: '有効',
  inactive: '無効',
  planned_inactive: '無効化予定',
}

/** グループの状態。 */
export function groupStatusLabel(status: string): string {
  return labelOrRaw(groupStatusLabels, status)
}

const membershipKindLabels: Record<string, string> = {
  primary: '主所属',
  member: '所属',
}

/**
 * 所属の区分。主所属の印(`is_primary`)と重ねて表示しないよう、主所属なら区分に関わらず「主所属」の1つにまとめる。
 */
export function membershipKindLabel(membershipKind: string, isPrimary: boolean): string {
  if (isPrimary) return membershipKindLabels.primary
  return labelOrRaw(membershipKindLabels, membershipKind)
}

const adminCommandRunStatusLabels: Record<string, string> = {
  queued: '待機中',
  running: '実行中',
  succeeded: '成功',
  failed: '失敗',
}

/** 運用コマンドの実行の状態。 */
export function adminCommandRunStatusLabel(status: string): string {
  return labelOrRaw(adminCommandRunStatusLabels, status)
}

const shiftDayTypeLabels: Record<string, string> = {
  weekday: '平日',
  legal_holiday: '法定休日',
  company_holiday: '所定休日',
  special_working_day: '特別稼働日',
}

/** シフトの日の区分(`day_type`)。 */
export function shiftDayTypeLabel(dayType: string): string {
  return labelOrRaw(shiftDayTypeLabels, dayType)
}

const userSourceTypeLabels: Record<string, string> = {
  local: 'ローカル',
  external_hr: '外部人事',
  microsoft_entra: 'Microsoft 365',
}

/** 利用者の管理元(`source_type`)。 */
export function userSourceTypeLabel(sourceType: string): string {
  return labelOrRaw(userSourceTypeLabels, sourceType)
}

const userFieldKeyLabels: Record<string, string> = {
  display_name: '氏名',
  email: 'メールアドレス',
  employee_number: '社員番号',
  department: '部署',
  job_title: '役職',
  employment_status: '在籍状況',
  account_status: 'アカウント状態',
  hire_date: '入社日',
  termination_date: '退社日',
  usage_start_date: '利用開始日',
}

/** 項目の管理元の設定(`field_authorities.field_key`)の項目名。社員一覧・利用者編集のラベルと揃える。 */
export function userFieldKeyLabel(fieldKey: string): string {
  return labelOrRaw(userFieldKeyLabels, fieldKey)
}

const workDayKindLabels: Record<'WORK' | 'OFF' | 'LEAVE', string> = {
  WORK: '勤務日',
  OFF: '休日',
  LEAVE: '休暇日',
}

/** 個別指定編集の勤務区分(`schedule_state`)。値の型は3種に限定しているため未定義の生表示は起きない。 */
export function workDayKindLabel(kind: 'WORK' | 'OFF' | 'LEAVE'): string {
  return workDayKindLabels[kind]
}

const permissionResourceLabels: Record<string, string> = {
  user: 'ユーザー',
  group: 'グループ',
  group_type: 'グループ種別',
  role: 'ロール',
  feature: '機能',
  external_identity: '外部ID',
  field_authority: '項目の管理元',
  authentication_key: '認証キー',
  external_hr: '外部HR取込',
  backoffice_task: 'バックオフィスタスク',
  attendance: '勤怠',
  leave: '休暇',
  expense: '経費',
  expense_preset: '共有経費プリセット',
  expense_category: '経費区分',
  request_type: '申請種別',
  attendance_reminder_exclusion: '勤怠未提出の督促除外',
  device: '共有端末',
  external_integration_connection: '外部連携設定',
  audit_log: '監査ログ',
  approval: '承認',
  system_settings: 'システム設定',
  admin_command: '運用コマンド',
  asset: '備品',
}

// 権限グループ(resource)の見出し用。未定義の値は物理名を出さず「その他」にする(§2.29)。
export function permissionResourceLabel(resource: string): string {
  return Object.prototype.hasOwnProperty.call(permissionResourceLabels, resource)
    ? permissionResourceLabels[resource]
    : 'その他'
}

const fieldOwnerLabels: Record<string, string> = {
  LOCAL: 'ローカル',
  EXTERNAL_HR: '外部HR',
}

/** 項目の管理元(`field_authorities.authority_type`)の表示名。option の value(コード)は変えない。 */
export function fieldOwnerLabel(authorityType: string): string {
  return labelOrRaw(fieldOwnerLabels, authorityType)
}
