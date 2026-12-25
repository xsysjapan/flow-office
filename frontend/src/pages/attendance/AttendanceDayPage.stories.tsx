import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import type { AttendanceDay, AttendancePunch, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { AttendanceDayPage } from './AttendanceDayPage'

const currentUser: User = {
  id: 'user-1',
  name: '本人太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const authValue: AuthContextValue = {
  user: currentUser,
  status: 'authenticated',
  login: fn(),
  completeLogin: fn(),
  applySession: fn(),
  logout: fn(),
}

const date = '2026-07-06'

const recordedDay: AttendanceDay = {
  id: 'day-1',
  user_id: 'user-1',
  work_date: date,
  status: 'clocked_out',
  actual_start_at: `${date}T09:00:00+09:00`,
  actual_end_at: `${date}T18:00:00+09:00`,
  utc_offset_minutes: 540,
  work_type: null,
  note: null,
  is_locked: false,
  breaks: [{ id: 1, break_start_at: `${date}T12:00:00+09:00`, break_end_at: `${date}T12:45:00+09:00` }],
  calculation: {
    planned_work_minutes: 480,
    work_minutes: 480,
    prescribed_work_minutes: 480,
    statutory_within_overtime_minutes: 0,
    statutory_excess_overtime_minutes: 0,
    late_night_work_minutes: 0,
    late_night_prescribed_work_minutes: 0,
    late_night_statutory_within_overtime_minutes: 0,
    late_night_statutory_excess_overtime_minutes: 0,
    legal_holiday_work_minutes: 0,
    prescribed_holiday_work_minutes: 0,
    late_night_legal_holiday_work_minutes: 0,
    late_night_prescribed_holiday_work_minutes: 0,
    has_core_time_violation: false,
    is_manually_adjusted: false,
  },
}

const punch: AttendancePunch = {
  id: 'punch-10',
  user_id: 'user-1',
  work_date: date,
  punch_type: 'clock_in',
  punched_at: `${date}T09:00:00+09:00`,
  source: 'web',
  is_time_specified: null,
  note: null,
  status: 'active',
  correction_reason: null,
  corrected_by_user_id: null,
  corrected_at: null,
  superseded_by_punch_id: null,
  created_at: null,
}

function withSeeded(days: AttendanceDay[], punches: AttendancePunch[] = []) {
  const monday = '2026-07-06'
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['attendance', 'week', monday], days)
  // usePunchesのキーは userId(本人の場合 undefined)を末尾に含むため、同じ形で seed する
  queryClient.setQueryData(['attendance', 'punches', date, date, undefined], punches)
  queryClient.setQueryData(['attendance', 'day-defaults', currentUser.id, date], {
    source: 'none',
    actual_start_at: null,
    actual_end_at: null,
    breaks: [],
  })

  return function Decorator() {
    return (
      <AuthContext.Provider value={authValue}>
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[`/attendance/days/${date}`]}>
            <Routes>
              <Route path="/attendance/days/:date" element={<AttendanceDayPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      </AuthContext.Provider>
    )
  }
}

const meta = {
  title: 'Pages/Attendance/AttendanceDayPage',
  component: AttendanceDayPage,
} satisfies Meta<typeof AttendanceDayPage>

export default meta
type Story = StoryObj<typeof meta>

export const Recorded: Story = {
  render: withSeeded([recordedDay], [punch]),
}

export const NoRecordYet: Story = {
  render: withSeeded([]),
}

const dayWithAbsence: AttendanceDay = {
  ...recordedDay,
  actual_start_at: `${date}T11:00:00+09:00`,
  leave_segments: [
    { id: 1, start_at: `${date}T09:00:00+09:00`, end_at: `${date}T11:00:00+09:00`, note: '寝坊のため' },
  ],
  calculation: { ...recordedDay.calculation!, work_minutes: 360, absence_minutes: 120 },
}

/** 2時間遅刻し、その時間を欠勤扱いにした日(docs/07-usecases-attendance.md「不就労時間の処理区分」参照)。 */
export const WithAbsence: Story = {
  render: withSeeded([dayWithAbsence], [punch]),
}

/** 打刻の入力元(Web・AI連携・API連携・端末)が混在する日。打刻行の入力元バッジを確かめる。 */
export const PunchInputSources: Story = {
  render: withSeeded(
    [recordedDay],
    [
      { ...punch, id: 'punch-30', punch_type: 'clock_in', punched_at: `${date}T09:02:00+09:00`, source: 'web' },
      { ...punch, id: 'punch-31', punch_type: 'break_start', punched_at: `${date}T12:00:00+09:00`, source: 'integration:mcp_client' },
      { ...punch, id: 'punch-32', punch_type: 'break_end', punched_at: `${date}T13:00:00+09:00`, source: 'device:nfc_reader' },
      { ...punch, id: 'punch-33', punch_type: 'clock_out', punched_at: `${date}T18:05:00+09:00`, source: 'integration:api_client' },
    ],
  ),
}

/** 時刻指定の打刻と押した時刻の打刻が混在する日。「時刻指定」バッジは時刻指定の行だけに出る。訂正済みの行と並ぶ表示も確かめる。 */
export const PunchTimeSpecification: Story = {
  render: withSeeded(
    [recordedDay],
    [
      { ...punch, id: 'punch-40', punch_type: 'clock_in', punched_at: `${date}T09:00:00+09:00`, source: 'web', is_time_specified: false },
      {
        ...punch,
        id: 'punch-41',
        punch_type: 'break_start',
        punched_at: `${date}T12:00:00+09:00`,
        source: 'integration:mcp_client',
        is_time_specified: true,
      },
      {
        ...punch,
        id: 'punch-42',
        punch_type: 'break_end',
        punched_at: `${date}T13:00:00+09:00`,
        source: 'integration:mcp_client',
        status: 'corrected',
        is_time_specified: true,
        correction_reason: '休憩終了の入力ミス',
      },
      { ...punch, id: 'punch-43', punch_type: 'clock_out', punched_at: `${date}T18:05:00+09:00`, source: 'web', is_time_specified: null },
    ],
  ),
}
