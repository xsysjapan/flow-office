import type { Page } from '@playwright/test'
import { toLocalIsoDate } from './date'

const API_BASE_URL = process.env.E2E_API_BASE_URL ?? 'http://localhost:8000/api'

/**
 * `page`にログイン済みのSanctumトークンでAPIを直接叩く共通ヘルパー。画面がまだ無い/
 * 繰り返し実行のための前提データ調整用(このファイルの他関数と同じ用途)。
 */
export async function apiFetch<T>(page: Page, path: string, init?: { method?: string; body?: unknown }): Promise<T> {
  return page.evaluate(
    async ({ apiBase, path, method, body }) => {
      const token = localStorage.getItem('flow-office.token')
      const response = await fetch(`${apiBase}${path}`, {
        method: method ?? 'GET',
        headers: {
          Authorization: `Bearer ${token}`,
          Accept: 'application/json',
          ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
      })
      const text = await response.text()
      if (!response.ok) {
        // バックエンドのJSONエラーレスポンスは(JSON_UNESCAPED_UNICODEを付けていないため)
        // 日本語メッセージが`\uXXXX`形式にエスケープされた文字列で返る。そのまま
        // `${text}`で埋め込むと、呼び出し側の`error.message.includes('既に存在します')`
        // のような日本語文字列マッチが常に不一致になってしまうため、JSONとしてデコードした
        // `message`フィールドを優先してエラーメッセージに含める。
        let decodedMessage = text
        try {
          const parsed = JSON.parse(text) as { message?: string }
          if (parsed?.message) decodedMessage = parsed.message
        } catch {
          // JSONとして解釈できない場合は元のテキストのまま扱う。
        }
        throw new Error(`E2E setup: ${method ?? 'GET'} ${path} failed (${response.status}): ${decodedMessage}`)
      }
      return text ? JSON.parse(text) : null
    },
    { apiBase: API_BASE_URL, path, method: init?.method, body: init?.body },
  )
}

/**
 * E2Eテストを何度も実行すると、有給消化シナリオなどでシード時点の付与日数
 * (ScenarioSeederが1回だけ付与する10日)を使い切ってしまう。テストの前提を
 * 満たすため、管理者としてログイン中の`page`を使って対象社員に有給を追加付与する。
 *
 * `PaidLeaveAccountAggregate`は新規Grantに「非取消の現在最新Grantより後の日付
 * (同日・過去日付は不可)」という不変条件を課す
 * (docs/changesets/20260906-paid-leave-domain-redesign/spec.md 仕様確定事項)。
 * 同一テスト実行内でこのヘルパーを同じ社員へ複数回呼ぶ(scenario-03の終日/半休の
 * 各テストが同じ社員へ追加付与する等)と、常に「今日」を付与日にしていては2回目以降が
 * 同日Grantとして拒否されるため、既存Grantの最新`granted_on`を取得し、それより後の
 * 日付(今日以降)を付与日として使う。
 *
 * 呼び出し前に `loginAs(page, SCENARIO_USERS.admin)` 済みであること。
 * (admin/hr_staffのSanctumトークンがlocalStorageに入っている前提)
 */
export async function grantAdditionalPaidLeave(page: Page, email: string, days: number): Promise<void> {
  // 既存Grantの最新付与日はブラウザ側(トークン)で取得し、付与日の計算はNode側(toLocalIsoDate)で行う。
  const { userId, latestActiveGrantedOn } = await page.evaluate(
    async ({ apiBase, email }) => {
      const token = localStorage.getItem('flow-office.token')
      const headers = {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
      }

      const usersResponse = await fetch(`${apiBase}/users?q=${encodeURIComponent(email)}`, { headers })
      const usersBody = await usersResponse.json()
      const user = usersBody.data?.[0]
      if (!user) throw new Error(`E2E setup: user not found for ${email}`)

      const existingGrantsResponse = await fetch(`${apiBase}/paid-leave/grants/user/${user.id}`, { headers })
      const existingGrants: Array<{ granted_on: string; status: string }> = existingGrantsResponse.ok
        ? await existingGrantsResponse.json()
        : []
      const latest = existingGrants
        .filter((grant) => grant.status !== 'revoked')
        .map((grant) => grant.granted_on.slice(0, 10))
        .sort()
        .at(-1)
      return { userId: String(user.id), latestActiveGrantedOn: latest ?? null }
    },
    { apiBase: API_BASE_URL, email },
  )

  // 付与日は実行日(ローカル)。既存の最新付与日以降になるよう、その翌日を使う。
  const today = new Date()
  let grantedOn = toLocalIsoDate(today)
  if (latestActiveGrantedOn !== null && latestActiveGrantedOn >= grantedOn) {
    const [year, month, day] = latestActiveGrantedOn.split('-').map(Number)
    grantedOn = toLocalIsoDate(new Date(year, month - 1, day + 1))
  }
  const expiresOn = `${Number(grantedOn.slice(0, 4)) + 2}-03-31`

  await page.evaluate(
    async ({ apiBase, userId, grantedOn, expiresOn, days }) => {
      const token = localStorage.getItem('flow-office.token')
      const headers = {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
      }
      const grantResponse = await fetch(`${apiBase}/paid-leave/grants`, {
        method: 'POST',
        headers,
        body: JSON.stringify({
          user_id: userId,
          granted_on: grantedOn,
          expires_on: expiresOn,
          granted_days: days,
          grant_reason: 'E2Eテスト用追加付与(scenario-03)',
        }),
      })
      if (!grantResponse.ok) {
        throw new Error(`E2E setup: failed to grant paid leave (${grantResponse.status})`)
      }
    },
    { apiBase: API_BASE_URL, userId, grantedOn, expiresOn, days },
  )
}

/**
 * 経費CSV出力(UC-E001, GET /exports/expenses)の画面がまだ無いため、APIを直接叩いて
 * 確認する(docs/testing/scenario-tests.md シナリオ4参照)。呼び出し前に
 * accounting_staff/adminでログイン済みであること。
 */
export async function fetchExpensesCsv(page: Page, from: string, to: string): Promise<string> {
  return page.evaluate(
    async ({ apiBase, from, to }) => {
      const token = localStorage.getItem('flow-office.token')
      const response = await fetch(`${apiBase}/exports/expenses?from=${from}&to=${to}`, {
        headers: { Authorization: `Bearer ${token}` },
      })
      if (!response.ok) {
        throw new Error(`E2E: failed to fetch expenses CSV (${response.status})`)
      }
      return response.text()
    },
    { apiBase: API_BASE_URL, from, to },
  )
}

export async function fetchOwnUserId(page: Page): Promise<string> {
  const me = await apiFetch<{ id: string }>(page, '/auth/me')
  return me.id
}

/** 氏名/メールアドレスで社員を検索し、`user_id`を取得する(管理者/人事担当者でログイン済みであること)。 */
export async function fetchUserIdByEmail(page: Page, email: string): Promise<string> {
  const body = await apiFetch<{ data: Array<{ id: string }> }>(page, `/users?q=${encodeURIComponent(email)}`)
  const user = body.data?.[0]
  if (!user) throw new Error(`E2E setup: user not found for ${email}`)
  return user.id
}

/**
 * UC-P003: 有給を申請する(承認が必要な設定のワークフローの入口を直接叩く版)。scenario-03のUI経由の申請と異なり、
 * 実在しない未来年月(通年運用シミュレーション等)を対象にする場合、画面上の日付入力より
 * 直接APIを叩く方が確実なため用意する。
 */
export async function requestPaidLeave(
  page: Page,
  input: { targetDate: string; leaveType: 'full' | 'am_half' | 'pm_half' | 'hourly'; hours?: number; approverUserId: string; reason?: string },
): Promise<{ id: string; workflow_request_id: string | null }> {
  return apiFetch(page, '/paid-leave/requests/workflow', {
    method: 'POST',
    body: {
      target_date: input.targetDate,
      leave_type: input.leaveType,
      hours: input.hours,
      approver_user_id: input.approverUserId,
      reason: input.reason ?? 'E2Eテスト用有給申請',
    },
  })
}

/**
 * UC-P004: 有給申請を承認する(承認者でログイン済みの`page`から呼び出す)。承認は共通の承認API
 * (`POST /workflow-requests/{id}/approve`)で行い、申請IDは`requestPaidLeave`の応答の`workflow_request_id`を使う。
 */
export async function approvePaidLeaveRequest(page: Page, request: { workflow_request_id: string | null }): Promise<void> {
  if (!request.workflow_request_id) throw new Error('E2E setup: paid leave request has no workflow_request_id')
  await apiFetch(page, `/workflow-requests/${request.workflow_request_id}/approve`, { method: 'POST' })
}

/**
 * 有給を任意の付与日・失効日で付与する(`grantAdditionalPaidLeave`とは異なり、実際の
 * 「今日」基準ではなく任意の年月を対象にした検証(通年運用シミュレーション等)向け)。
 * 呼び出し前に管理者/人事担当者でログイン済みであること。
 */
export async function createPaidLeaveGrant(
  page: Page,
  input: { userId: string; grantedOn: string; expiresOn: string; days: number; reason: string },
): Promise<{ id: string }> {
  return apiFetch(page, '/paid-leave/grants', {
    method: 'POST',
    body: {
      user_id: input.userId,
      granted_on: input.grantedOn,
      expires_on: input.expiresOn,
      granted_days: input.days,
      grant_reason: input.reason,
    },
  })
}

/** UC-P002: 対象社員の有給付与一覧を取得する(管理者/人事担当者限定)。 */
export async function fetchPaidLeaveGrantsForUser(
  page: Page,
  userId: string,
): Promise<Array<{ id: string; granted_on: string; expires_on: string; granted_days: number; used_days: number; remaining_days: number }>> {
  return apiFetch(page, `/paid-leave/grants/user/${userId}`)
}

/** UC-P002: 社員の入社日を設定する(管理者/人事担当者限定)。年次自動付与の起算日になる。 */
export async function setUserHireDate(page: Page, userId: string, hireDate: string): Promise<void> {
  await apiFetch(page, `/users/${userId}/hire-date`, { method: 'PUT', body: { hire_date: hireDate } })
}

/**
 * UC-A012: 打刻ログを記録する。専用の打刻端末/画面がまだ無いため、APIを直接叩く。
 * 打刻ログは矛盾があっても常に記録される(1日分の勤務として組み立てられる場合のみ
 * `attendance_days` に反映される)。
 */
export async function recordAttendancePunch(
  page: Page,
  input: { workDate: string; punchType: 'clock_in' | 'break_start' | 'break_end' | 'clock_out'; punchedAt: string },
): Promise<{ id: string }> {
  return apiFetch(page, '/attendance-punches', {
    method: 'POST',
    body: {
      work_date: input.workDate,
      punch_type: input.punchType,
      punched_at: input.punchedAt,
      source: 'e2e_test_device',
    },
  })
}

/** UC-A014: 打刻ログを削除する(テスト用に記録した打刻ログを後始末する用途)。 */
export async function deleteAttendancePunch(page: Page, id: string, reason: string): Promise<void> {
  await apiFetch(page, `/attendance-punches/${id}`, { method: 'DELETE', body: { reason } })
}

export async function fetchAttendancePunches(page: Page, from: string, to: string): Promise<unknown[]> {
  return apiFetch(page, `/attendance-punches?from=${from}&to=${to}`)
}

/** 日次勤怠の詳細(calculation含む)を取得する。UI未表示の内訳項目をAPIで直接確認する用途。 */
export async function fetchAttendanceDay(
  page: Page,
  dayId: string,
): Promise<{
  id: string
  actual_start_at: string | null
  actual_end_at: string | null
  calculation: {
    work_minutes: number
    deemed_work_minutes: number | null
    payroll_work_minutes: number
    statutory_within_overtime_minutes: number
    statutory_excess_overtime_minutes: number
    late_night_work_minutes: number
    legal_holiday_work_minutes: number
    prescribed_holiday_work_minutes: number
    late_night_legal_holiday_work_minutes: number
  } | null
}> {
  return apiFetch(page, `/attendance/days/${dayId}`)
}

export async function fetchEmploymentCategories(page: Page): Promise<Array<{ id: number; code: string; name: string }>> {
  return apiFetch(page, '/employment-categories')
}

/**
 * UC-C009: 会社カレンダー本体を作成し、続けて最初のカレンダー年度も作成する。専用の画面
 * (`/admin/work-calendars`)はscenario-00で確認済みだが、通年運用シミュレーション
 * (scenario-08)のように実在の暦年と衝突しない`fiscal_year`を指定しつつ`starts_on`/
 * `ends_on`は実在の日付にしたい場合、フォーム経由よりAPIを直接叩く方が確実なため用意する。
 * 返り値の`id`は本体(`company_calendars`)のid(`work_styles.company_calendar_id`に渡す用)。
 * `yearId`は年度(`company_calendar_years`)のid(`putWorkCalendarDays`/`publishWorkCalendar`用)。
 */
export async function createWorkCalendar(
  page: Page,
  input: { name: string; fiscalYear: number; startsOn: string; endsOn: string; weekStartsOn?: number },
): Promise<{ id: string; yearId: string }> {
  const calendar = await apiFetch<{ id: string }>(page, '/company-calendars', {
    method: 'POST',
    body: {
      name: input.name,
      week_starts_on: input.weekStartsOn ?? 1,
    },
  })

  const year = await apiFetch<{ id: string }>(page, `/company-calendars/${calendar.id}/years`, {
    method: 'POST',
    body: {
      fiscal_year: input.fiscalYear,
      starts_on: input.startsOn,
      ends_on: input.endsOn,
    },
  })

  return { id: calendar.id, yearId: year.id }
}

/** UC-C010: カレンダー年度の日別設定(勤務区分・祝日区分)をまとめて登録する。 */
export async function putWorkCalendarDays(
  page: Page,
  companyCalendarYearId: string,
  days: Array<{ date: string; day_type: string; is_working_day: boolean; is_legal_holiday: boolean; is_company_holiday: boolean }>,
): Promise<void> {
  await apiFetch(page, `/company-calendar-years/${companyCalendarYearId}/days`, { method: 'PUT', body: { days } })
}

/** UC-C009: カレンダー年度を公開する。公開前は勤務形態から参照できない。 */
export async function publishWorkCalendar(page: Page, companyCalendarYearId: string): Promise<void> {
  await apiFetch(page, `/company-calendar-years/${companyCalendarYearId}/publish`, { method: 'POST' })
}

/** UC-C003: 会社カレンダーの日区分をもとに、指定期間分の勤務予定を一括生成する。 */
export async function generateShiftAssignments(
  page: Page,
  input: { userId: string; workStyleId: string; from: string; to: string },
): Promise<void> {
  await apiFetch(page, '/employee-calendar-entries/generate', {
    method: 'POST',
    body: { user_id: input.userId, work_style_id: input.workStyleId, from: input.from, to: input.to },
  })
}

/**
 * UC-A016: 出勤日(attendance_days)を任意の勤務日に新規作成する。打刻していない日にも
 * 実績を入力できるようにするAPI(2026-07-12追加)。専用の画面がまだ無いため
 * APIを直接叩く(scenario-02参照)。
 */
export async function createAttendanceDay(
  page: Page,
  input: {
    userId: string
    workDate: string
    actualStartAt?: string
    actualEndAt?: string
    breaks?: Array<{ start: string; end: string }>
    reason: string
  },
): Promise<{ id: string }> {
  return apiFetch(page, '/attendance/days', {
    method: 'POST',
    body: {
      user_id: input.userId,
      work_date: input.workDate,
      actual_start_at: input.actualStartAt,
      actual_end_at: input.actualEndAt,
      breaks: input.breaks ?? [],
      reason: input.reason,
    },
  })
}

/**
 * UC-C002: 勤務形態を作成する。1か月単位変形労働時間制・裁量労働制・管理監督者・
 * 法定休日「決めない方式」など、管理画面のフォームにまだ項目が無い設定
 * (employment_category_id/deemed_daily_minutes/variable_period_start_day/
 * legal_holiday_rule=undetermined)はAPIを直接叩いて作成する(scenario-07参照)。
 */
export async function createWorkStyleViaApi(
  page: Page,
  input: {
    code: string
    name: string
    workTimeSystem: string
    prescribedDailyMinutes: number
    prescribedWeeklyMinutes: number
    deemedDailyMinutes?: number
    variablePeriodStartDay?: number
    calendarId?: string
    isShiftBased?: boolean
    legalHolidayRule?: string
    employmentCategoryId?: number
  },
): Promise<{ id: string }> {
  return apiFetch(page, '/work-styles', {
    method: 'POST',
    body: {
      code: input.code,
      name: input.name,
      work_time_system: input.workTimeSystem,
      prescribed_daily_minutes: input.prescribedDailyMinutes,
      prescribed_weekly_minutes: input.prescribedWeeklyMinutes,
      deemed_daily_minutes: input.deemedDailyMinutes,
      variable_period_start_day: input.variablePeriodStartDay,
      company_calendar_id: input.calendarId,
      is_shift_based: input.isShiftBased ?? false,
      legal_holiday_rule: input.legalHolidayRule,
      employment_category_id: input.employmentCategoryId,
    },
  })
}

/**
 * UC-C006: 1か月単位変形労働時間制の所定労働時間を編集する。専用の画面がまだ無いため
 * APIを直接叩く(scenario-07参照)。
 */
export async function editEmployeeShiftAssignment(
  page: Page,
  assignmentId: string,
  input: { plannedStartAt?: string; plannedEndAt?: string; plannedBreakMinutes: number; reason: string },
): Promise<void> {
  await apiFetch(page, `/employee-calendar-entries/${assignmentId}`, {
    method: 'PUT',
    body: {
      planned_start_at: input.plannedStartAt,
      planned_end_at: input.plannedEndAt,
      planned_break_minutes: input.plannedBreakMinutes,
      reason: input.reason,
    },
  })
}

export async function fetchShiftAssignment(
  page: Page,
  userId: string,
  workDate: string,
): Promise<{ id: string } | undefined> {
  const response = await apiFetch<{ data: Array<{ id: string; work_date: string }> }>(
    page,
    `/employee-calendar-entries?user_id=${userId}&from=${workDate}&to=${workDate}`,
  )
  return response.data[0]
}

/**
 * UC-C007: 法定休日「決めない方式」の週の法定休日を指定する。専用の画面がまだ無いため
 * APIを直接叩く(scenario-07参照)。
 */
export async function designateLegalHoliday(
  page: Page,
  input: { userId: string; weekStartDate: string; designatedDate: string; reason: string },
): Promise<void> {
  await apiFetch(page, '/attendance/legal-holiday-designations', {
    method: 'POST',
    body: {
      user_id: input.userId,
      week_start_date: input.weekStartDate,
      designated_date: input.designatedDate,
      reason: input.reason,
    },
  })
}

/**
 * 当日の勤怠(`attendance_days`)が`clocked_out`になっていることを保証する。
 * 打刻は同じ日に2回出勤できない設計のため(scenario-01参照)、既に出勤・退勤済みなら
 * 何もしない冪等な実装にする。
 */
export async function ensureTodayClockedOut(page: Page): Promise<{ dayId: string; workDate: string }> {
  let today = await apiFetch<{ id: string; status: string; work_date: string }>(page, '/attendance/today')

  if (today.status === 'not_started') {
    await apiFetch(page, '/attendance/clock-in', { method: 'POST' })
    today = await apiFetch(page, '/attendance/today')
  }
  if (today.status === 'working') {
    await apiFetch(page, '/attendance/clock-out', { method: 'POST' })
    today = await apiFetch(page, '/attendance/today')
  }
  if (today.status !== 'clocked_out') {
    throw new Error(`E2E setup: unexpected attendance status ${today.status}`)
  }

  return { dayId: today.id, workDate: today.work_date }
}

type MonthSummary = { id: string; year_month: string; status: string; workflow_request_id: string | null }

/**
 * UC-A008〜UC-A009: 指定した年月の月次勤怠を提出〜承認まで進める(締めまでは行わない)。
 * 同一月に何度実行しても冪等に動くよう、既に進んでいるステータスはスキップする。
 * 呼び出し前に`employeePage`/`approverPage`それぞれで対応するロールでログイン済みであること。
 * `yearMonth`は"today"の月に限らず任意の年月を指定できる(対象日の`attendance_days`が
 * 既に存在している必要がある)。
 */
export async function submitAndApproveMonth(
  employeePage: Page,
  approverPage: Page,
  yearMonth: string,
): Promise<{ monthId: string }> {
  const approverId = await fetchOwnUserId(approverPage)
  const findMonth = (months: MonthSummary[]) => months.find((m) => m.year_month === yearMonth)

  let months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
  let month = findMonth(months)

  if (!month || month.status === 'not_submitted' || month.status === 'returned') {
    await apiFetch(employeePage, `/attendance/months/${yearMonth}/submit`, {
      method: 'POST',
      body: { approver_user_id: approverId },
    })
    months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
    month = findMonth(months)
  }
  if (!month) throw new Error(`E2E setup: month ${yearMonth} not found after submit`)

  if (month.status === 'submitted') {
    // 承認は共通の承認API。申請IDは月次一覧(GET /attendance/months/mine)の`workflow_request_id`を使う。
    if (!month.workflow_request_id) throw new Error(`E2E setup: month ${yearMonth} has no workflow_request_id`)
    await apiFetch(approverPage, `/workflow-requests/${month.workflow_request_id}/approve`, { method: 'POST' })
  }

  return { monthId: month.id }
}

/**
 * UC-A008〜UC-A011: 当月の月次勤怠を提出〜承認〜締めまで進める。同一日に何度実行しても
 * 冪等に動くよう、既に進んでいるステータスはスキップする(締めた月は二重に締められない
 * ため)。呼び出し前に3つの`page`それぞれで対応するロールでログイン済みであること
 * (社員/承認者/admin・hr_staff)。
 */
export async function submitApproveAndCloseCurrentMonth(
  employeePage: Page,
  approverPage: Page,
  adminPage: Page,
): Promise<{ yearMonth: string; monthId: string; dayId: string; workDate: string }> {
  const { dayId, workDate } = await ensureTodayClockedOut(employeePage)
  const yearMonth = workDate.slice(0, 7)

  const { monthId } = await submitAndApproveMonth(employeePage, approverPage, yearMonth)

  const months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
  const month = months.find((m) => m.id === monthId)
  if (month?.status === 'approved') {
    await apiFetch(adminPage, `/attendance-months/${monthId}/close`, { method: 'POST' })
  }

  return { yearMonth, monthId, dayId, workDate }
}

/**
 * UC-A008〜UC-A011: 「今日」に依存せず、固定の過去の年月・勤務日で、ログイン中の社員の
 * 日次実績作成〜提出〜承認〜締めまでを行う。`submitApproveAndCloseCurrentMonth`は日本時間の
 * 0時をまたぐと、締め済みの月に出勤打刻を試して422になる(`ensureTodayClockedOut`)ため、
 * 当月を締めたくない・日付境界に依存したくないテストはこちらを使う。
 * 同じ年月に何度実行しても冪等(既に日次実績がある・締め済みならスキップ)。
 * `yearMonth`と`workDate`は、他のspecが使う年月と重ならない専用の値を呼び出し側が選ぶ。
 */
export async function submitApproveAndCloseFixedMonth(
  employeePage: Page,
  approverPage: Page,
  adminPage: Page,
  input: { yearMonth: string; workDate: string },
): Promise<{ yearMonth: string; monthId: string; workDate: string }> {
  const { yearMonth, workDate } = input

  if ((await fetchMonthStatus(employeePage, yearMonth)) !== 'closed') {
    const userId = await fetchOwnUserId(employeePage)
    try {
      await createAttendanceDay(employeePage, {
        userId,
        workDate,
        actualStartAt: `${workDate}T09:00:00+09:00`,
        actualEndAt: `${workDate}T18:00:00+09:00`,
        breaks: [{ start: `${workDate}T12:00:00+09:00`, end: `${workDate}T13:00:00+09:00` }],
        reason: '固定の過去月の月次締め確認用(E2E)',
      })
    } catch (error) {
      const message = error instanceof Error ? error.message : String(error)
      // 前回実行分の日次実績が残っている場合は、そのまま続ける。
      if (!message.includes('既に存在します')) throw error
    }
    await submitAndApproveMonth(employeePage, approverPage, yearMonth)
    await closeMonth(adminPage, employeePage, yearMonth)
  }

  const months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
  const month = months.find((m) => m.year_month === yearMonth)
  if (!month) throw new Error(`E2E setup: month ${yearMonth} not found`)
  return { yearMonth, monthId: month.id, workDate }
}

export async function fetchMonthStatus(page: Page, yearMonth: string): Promise<string | undefined> {
  const months = await apiFetch<MonthSummary[]>(page, '/attendance/months/mine')
  return months.find((m) => m.year_month === yearMonth)?.status
}

/**
 * 対象月の日次内訳・9区分の月合計(`monthly_calculation_totals`、月60時間超残業判定含む)を
 * 取得する。提出前でも都度計算されるため、月次提出を待たずに集計結果を確認できる
 * (`GET /attendance/months/{yearMonth}`)。
 */
export async function fetchAttendanceMonthDetail(
  page: Page,
  yearMonth: string,
): Promise<{
  month: { id: string; status: string } | null
  monthly_calculation_totals: {
    work_minutes: number
    statutory_excess_overtime_minutes: number
    statutory_excess_overtime_within_60h_minutes: number
    statutory_excess_overtime_over_60h_minutes: number
    paid_leave_days: number
  }
}> {
  return apiFetch(page, `/attendance/months/${yearMonth}`)
}

/**
 * UC-A008: 指定した年月の月次勤怠を提出のみ行う(承認は行わない)。`submitAndApproveMonth`と
 * 異なり、複数社員分をまとめて「提出済み」状態にしてから承認者側の一覧・絞り込みを確認したい
 * ケース(§5-15、複数の労働時間制度が混在する月の月次締め)向け。既に提出済み以降のステータス
 * であれば何もしない(冪等)。
 */
export async function submitMonth(employeePage: Page, approverUserId: string, yearMonth: string): Promise<{ monthId: string }> {
  const findMonth = (months: MonthSummary[]) => months.find((m) => m.year_month === yearMonth)

  let months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
  let month = findMonth(months)

  if (!month || month.status === 'not_submitted' || month.status === 'returned') {
    await apiFetch(employeePage, `/attendance/months/${yearMonth}/submit`, {
      method: 'POST',
      body: { approver_user_id: approverUserId },
    })
    months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
    month = findMonth(months)
  }
  if (!month) throw new Error(`E2E setup: month ${yearMonth} not found after submit`)

  return { monthId: month.id }
}

/**
 * UC-A011: 指定した年月の月次勤怠を締める(管理部・admin/hr_staff)。承認済みでなければ
 * 何もしない(冪等)。
 */
export async function closeMonth(adminPage: Page, employeePage: Page, yearMonth: string): Promise<void> {
  const status = await fetchMonthStatus(employeePage, yearMonth)
  if (status !== 'approved') return

  const months = await apiFetch<MonthSummary[]>(employeePage, '/attendance/months/mine')
  const month = months.find((m) => m.year_month === yearMonth)
  if (!month) throw new Error(`E2E setup: month ${yearMonth} not found`)

  await apiFetch(adminPage, `/attendance-months/${month.id}/close`, { method: 'POST' })
}

/**
 * 外部連携(freee/マネーフォワード)設定を登録する(管理者限定)。freeeはOAuth2認可コード
 * フローの実画面操作(scenario-13参照)でaccess_token/refresh_tokenを取得させるため、
 * ここではclient_id/client_secretのみ登録する。マネーフォワードはAPIキー方式のため
 * ここで直接api_keyを登録する。
 */
export async function createExternalIntegrationConnection(
  page: Page,
  input: {
    provider: 'freee' | 'moneyforward'
    name: string
    authType: 'oauth2' | 'api_key'
    clientId?: string
    clientSecret?: string
    apiKey?: string
    accessToken?: string
    refreshToken?: string
    tokenExpiresAt?: string
    externalOfficeId?: string
    enabled?: boolean
  },
): Promise<{ id: string }> {
  return apiFetch(page, '/admin/external-integration-connections', {
    method: 'POST',
    body: {
      provider: input.provider,
      name: input.name,
      auth_type: input.authType,
      client_id: input.clientId,
      client_secret: input.clientSecret,
      api_key: input.apiKey,
      access_token: input.accessToken,
      refresh_token: input.refreshToken,
      token_expires_at: input.tokenExpiresAt,
      external_office_id: input.externalOfficeId,
      publishing_enabled: input.enabled ?? true,
    },
  })
}

/**
 * 外部連携先の従業員番号マッピングを登録する(勤怠・経費のfreee/MF送信対象に必要)。
 * 管理者向けAPIがまだ無いため、`DevDatabaseResetController`と同じ開発専用エンドポイント
 * (`POST /dev/external-employee-mappings`、`MICROSOFT_MOCK_ENABLED=true`の時のみ到達可能)
 * 経由で登録する(backend/app/Http/Controllers/Api/DevCreateExternalEmployeeMappingController.php参照)。
 */
export async function createExternalEmployeeMapping(
  page: Page,
  input: { provider: 'freee' | 'moneyforward'; userId: string; externalEmployeeCode: string },
): Promise<{ id: string }> {
  return apiFetch(page, '/dev/external-employee-mappings', {
    method: 'POST',
    body: {
      provider: input.provider,
      user_id: input.userId,
      external_employee_code: input.externalEmployeeCode,
    },
  })
}

/**
 * フェーズ2: 勤怠月次確定データを外部API(freeeのみ)へ送信する
 * (`POST /exports/attendance/external-publish`、管理者限定)。
 * `userIds`を省略すると対象月の全社員が送信対象になる(共有DBでは他specの社員が混ざるため、
 * 検証対象の社員を指定する場合に使う)。
 */
export async function publishAttendanceExternal(
  page: Page,
  input: { yearMonth: string; provider: 'freee'; userIds?: string[] },
): Promise<{ provider: string; successes: unknown[]; failures: unknown[] }> {
  return apiFetch(page, '/exports/attendance/external-publish', {
    method: 'POST',
    body: {
      year_month: [input.yearMonth],
      provider: input.provider,
      ...(input.userIds ? { user_id: input.userIds } : {}),
    },
  })
}

/** UC-X001: 経費区分一覧を取得する(承認スキップ閾値・証跡区分の既定値を確認する用途)。 */
export async function fetchExpenseCategories(
  page: Page,
): Promise<Array<{ id: number; code: string; name: string; approval_skip_threshold: number | null }>> {
  // AppServiceProviderがJsonResource::withoutWrapping()しているため、`{data: [...]}`ではなく
  // 配列そのものが返る(他のResourceCollectionエンドポイントと同じ)。
  return apiFetch(page, '/expense-categories')
}

/**
 * UC-X004〜UC-X010: 経費精算を新規作成〜明細追加〜申請まで進める(APIを直接叩く版)。
 * `承認スキップ閾値`以下の金額かつ`fact_reference_available`の明細のみで構成すれば
 * 提出と同時に自動承認されるため、承認者ログインを経由せず「承認済み」の経費精算を
 * 用意できる(scenario-13参照。外部送信の前提データ作りのみが目的で、承認フロー自体の
 * 確認はscenario-04が担う)。
 */
export async function createAutoApprovedExpenseClaim(
  page: Page,
  input: { categoryCode: string; amount: number; usageDate: string; description: string; approverUserId: string },
): Promise<{ id: string }> {
  const categories = await fetchExpenseCategories(page)
  const category = categories.find((c) => c.code === input.categoryCode)
  if (!category) throw new Error(`E2E setup: expense category not found for code ${input.categoryCode}`)

  const claim = await apiFetch<{ id: string }>(page, '/expense-claims', { method: 'POST' })
  await apiFetch(page, `/expense-claims/${claim.id}/items`, {
    method: 'POST',
    body: {
      category_id: category.id,
      amount: input.amount,
      usage_date: input.usageDate,
      description: input.description,
      evidence_type: 'fact_reference_available',
    },
  })
  await apiFetch(page, `/expense-claims/${claim.id}/submit`, {
    method: 'POST',
    body: { approver_user_id: input.approverUserId },
  })

  return claim
}

/**
 * フェーズ3: 経費確定データを外部API(freee/マネーフォワード)へ送信する
 * (`POST /exports/expenses/external-publish`、経理担当者/管理者限定)。
 * `employeeIds`を省略すると対象月の全社員の承認済み経費が送信対象になる(共有DBでは他specの
 * 経費が混ざるため、検証対象の社員を指定する場合に使う。バックエンドの`employee_id`に対応)。
 */
export async function publishExpensesExternal(
  page: Page,
  input: { yearMonth: string; provider: 'freee' | 'moneyforward'; employeeIds?: string[] },
): Promise<{ provider: string; successes: unknown[]; failures: unknown[] }> {
  return apiFetch(page, '/exports/expenses/external-publish', {
    method: 'POST',
    body: {
      year_month: [input.yearMonth],
      provider: input.provider,
      ...(input.employeeIds ? { employee_id: input.employeeIds } : {}),
    },
  })
}

/**
 * 自己承認(承認者に自分を指定)ができるよう、対象社員に承認の権限(approval.execute)を付与する。
 * 自己承認は承認を実行できる社員だけが選べる(承認者の候補にも出る)ため、一般社員(EMPLOYEEのみ)で
 * 自己承認を確かめるシナリオの前提として、承認ルートと同じ承認タスクスコープのbackoffice_staffを割り当てる。
 * 既に同じ割当があれば何もしない。管理者でログイン済みの`page`で呼ぶこと。
 */
export async function grantApprovalPermission(page: Page, email: string): Promise<void> {
  const userId = await fetchUserIdByEmail(page, email)
  const roles = await apiFetch<Array<{ id: number; code: string }>>(page, '/admin/access-control/roles')
  const role = roles.find((candidate) => candidate.code === 'backoffice_staff')
  if (!role) throw new Error('E2E setup: role backoffice_staff not found')
  const assignments = await apiFetch<Array<{ subject_type: string; subject_id: string; role_id: number; scope_type: string }>>(
    page,
    '/admin/access-control/role-assignments',
  )
  const exists = assignments.some(
    (assignment) =>
      assignment.subject_type === 'user' &&
      assignment.subject_id === userId &&
      assignment.role_id === role.id &&
      assignment.scope_type === 'approval_task',
  )
  if (exists) return
  await apiFetch(page, '/admin/access-control/role-assignments', {
    method: 'POST',
    body: {
      subject_type: 'user',
      subject_id: userId,
      role_id: role.id,
      scope_type: 'approval_task',
      scope_group_id: null,
      includes_descendants: false,
    },
  })
}
