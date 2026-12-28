import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import type { WorkflowRequest } from '../../api/types'
import { WorkflowRequestSubjectDetail } from './WorkflowRequestSubjectDetail'

const applicant = {
  id: 'applicant-1',
  name: '申請者太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const baseRequest: WorkflowRequest = {
  id: 'workflow-request-1',
  title: '有給休暇申請',
  status: 'submitted',
  form_data: {},
  applicant,
  submitted_at: '2026-07-01T00:00:00+09:00',
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  created_at: '2026-07-01T00:00:00+09:00',
}

describe('WorkflowRequestSubjectDetail', () => {
  it('renders the paid leave subject detail (target date, days, reason)', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'paid_leave_request',
          subject: {
            type: 'paid_leave_request',
            id: 'paid-leave-1',
            user_id: 'applicant-1',
            status: 'submitted',
            target_date: '2026-08-10',
            dates: ['2026-08-10'],
            leave_type: 'full',
            leave_type_label: '全休',
            hours: null,
            requested_days: 1,
            reason: '私用のため',
            submitted_at: '2026-08-01T00:00:00+09:00',
            approved_at: null,
            returned_at: null,
            cancelled_at: null,
            request_group_dates: null,
            used_days_last_year: 3,
            pending_days_last_year: 1,
            approved_days_last_year: 2,
          },
        }}
      />,
    )

    expect(screen.getByText('2026-08-10')).toBeInTheDocument()
    expect(screen.getByText('全休')).toBeInTheDocument()
    expect(screen.getByText('1日')).toBeInTheDocument()
    expect(screen.getByText('私用のため')).toBeInTheDocument()
  })

  it('renders the period (dates and days) of a multi-day paid leave subject', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'paid_leave_request',
          subject: {
            type: 'paid_leave_request',
            id: 'paid-leave-2',
            user_id: 'applicant-1',
            status: 'submitted',
            target_date: '2026-08-10',
            dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
            leave_type: 'full',
            leave_type_label: '全休',
            hours: null,
            requested_days: 3,
            reason: null,
            submitted_at: '2026-08-01T00:00:00+09:00',
            approved_at: null,
            returned_at: null,
            cancelled_at: null,
            request_group_dates: null,
            used_days_last_year: 0,
            pending_days_last_year: 0,
            approved_days_last_year: 0,
          },
        }}
      />,
    )

    expect(screen.getByText('期間')).toBeInTheDocument()
    expect(screen.getByText('2026-08-10〜2026-08-12(3日)')).toBeInTheDocument()
    expect(screen.getByText('3日')).toBeInTheDocument()
    expect(screen.queryByText(/まとめて申請されています/)).not.toBeInTheDocument()
  })

  it('renders the expense claim subject detail (total amount, line items)', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'expense_claim',
          subject: {
            type: 'expense_claim',
            id: 'expense-claim-1',
            employee_id: 'applicant-1',
            title: '7月分の立替経費',
            status: 'in_review',
            total_amount: 3000,
            period_from: '2026-07-01',
            period_to: '2026-07-31',
            submitted_at: '2026-08-01T00:00:00+09:00',
            approved_at: null,
            items: [
              {
                id: 'item-1',
                category_id: 1,
                category_name: 'タクシー代',
                usage_date: '2026-07-10',
                description: '来客対応',
                amount: 1000,
                commuting_deduction_amount: null,
                reimbursement_amount: 1000,
                payment_bearer: 'employee',
              },
            ],
          },
        }}
      />,
    )

    expect(screen.getByText('3,000円')).toBeInTheDocument()
    expect(screen.getByText('来客対応')).toBeInTheDocument()
  })

  it('shows 却下 and 却下理由 for a shift swap rejected by the approver, and 差戻し for a plain return', () => {
    const subject = (isRejection: boolean | undefined) => ({
      type: 'shift_swap_request' as const,
      id: 'shift-swap-1',
      user_id: 'applicant-1',
      status: 'returned' as const,
      is_rejection: isRejection,
      target_date: '2026-08-10',
      substitute_date: '2026-08-12',
      reason: null,
      return_comment: '振替先を確認してください',
      submitted_at: null,
      approved_at: null,
      returned_at: '2026-08-02T00:00:00+09:00',
      cancelled_at: null,
    })

    const { unmount } = render(
      <WorkflowRequestSubjectDetail
        request={{ ...baseRequest, status: 'rejected', subject_type: 'shift_swap_request', subject: subject(true) }}
      />,
    )
    expect(screen.getByText('却下')).toBeInTheDocument()
    expect(screen.getByText('却下理由: 振替先を確認してください')).toBeInTheDocument()
    expect(screen.queryByText(/差戻し理由/)).not.toBeInTheDocument()
    unmount()

    render(
      <WorkflowRequestSubjectDetail
        request={{ ...baseRequest, status: 'returned', subject_type: 'shift_swap_request', subject: subject(false) }}
      />,
    )
    expect(screen.getByText('差戻し')).toBeInTheDocument()
    expect(screen.getByText('差戻し理由: 振替先を確認してください')).toBeInTheDocument()
  })

  it('renders nothing when the request has no subject_type', () => {
    const { container } = render(<WorkflowRequestSubjectDetail request={{ ...baseRequest, subject_type: null }} />)

    expect(container).toBeEmptyDOMElement()
  })

  it('renders a leave cancellation request as a cancellation of the original leave (period, kind, days)', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          title: '有給休暇の取消の申請',
          subject_type: 'paid_leave_cancellation',
          subject: {
            type: 'paid_leave_cancellation',
            cancellation_reason: '予定変更',
            id: 'paid-leave-3',
            user_id: 'applicant-1',
            status: 'approved',
            target_date: '2026-08-10',
            dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
            leave_type: 'full',
            leave_type_label: '全休',
            hours: null,
            requested_days: 3,
            reason: null,
            submitted_at: '2026-08-01T00:00:00+09:00',
            approved_at: '2026-08-02T00:00:00+09:00',
            returned_at: null,
            cancelled_at: null,
            request_group_dates: null,
            used_days_last_year: 3,
            pending_days_last_year: 0,
            approved_days_last_year: 3,
          },
        }}
      />,
    )

    expect(screen.getByText('取消の申請')).toBeInTheDocument()
    expect(screen.getByText('承認済みの休暇の取消の申請です。承認すると休暇が取り消され、消化した残数が戻ります。')).toBeInTheDocument()
    expect(screen.getByText('取り消す休暇の期間')).toBeInTheDocument()
    expect(screen.getByText('2026-08-10〜2026-08-12(3日)')).toBeInTheDocument()
    expect(screen.getByText('全休')).toBeInTheDocument()
    expect(screen.getByText('取消の理由')).toBeInTheDocument()
    expect(screen.getByText('予定変更')).toBeInTheDocument()
    expect(screen.getByText('申請内容の理由')).toBeInTheDocument()
  })

  it('shows the original leave reason and the cancellation reason separately', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          title: '有給休暇の取消の申請',
          subject_type: 'paid_leave_cancellation',
          subject: {
            type: 'paid_leave_cancellation',
            id: 'paid-leave-4',
            user_id: 'applicant-1',
            status: 'approved',
            target_date: '2026-08-10',
            dates: ['2026-08-10'],
            leave_type: 'full',
            leave_type_label: '全休',
            hours: null,
            requested_days: 1,
            reason: '私用のため',
            cancellation_reason: '体調不良のため',
            submitted_at: null,
            approved_at: null,
            returned_at: null,
            cancelled_at: null,
            request_group_dates: null,
            used_days_last_year: 1,
            pending_days_last_year: 0,
            approved_days_last_year: 1,
          },
        }}
      />,
    )

    expect(screen.getByText('私用のため')).toBeInTheDocument()
    expect(screen.getByText('体調不良のため')).toBeInTheDocument()
  })

  it('shows the special leave type name in a special leave cancellation request', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'special_leave_cancellation',
          subject: {
            type: 'special_leave_cancellation',
            cancellation_reason: null,
            id: 'special-leave-1',
            user_id: 'applicant-1',
            status: 'approved',
            target_date: '2026-08-10',
            dates: ['2026-08-10'],
            leave_type: 'full',
            leave_type_label: '全休',
            special_leave_type_id: '1',
            special_leave_type_name: '誕生日休暇',
            hours: null,
            requested_days: 1,
            reason: null,
            submitted_at: null,
            approved_at: null,
            returned_at: null,
            cancelled_at: null,
            request_group_dates: null,
            used_days_last_year: 1,
            pending_days_last_year: 0,
            approved_days_last_year: 1,
          },
        }}
      />,
    )

    expect(screen.getByText('誕生日休暇')).toBeInTheDocument()
    expect(screen.getByText('取消の申請')).toBeInTheDocument()
  })

  it('shows the app request (name as self-declared, redirect host, purpose) for an mcp_client subject', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          title: 'アプリ利用の依頼',
          subject_type: 'mcp_client',
          subject: {
            type: 'mcp_client',
            client_id: 'client-uuid-1',
            client_name: 'Claude Desktop',
            redirect_host: 'claude.ai',
            purpose: '勤怠の下書き作成',
          },
        }}
      />,
    )

    expect(screen.getByRole('heading', { name: 'アプリの利用の依頼' })).toBeInTheDocument()
    expect(screen.getByText('Claude Desktop')).toBeInTheDocument()
    expect(screen.getByText('(接続先が自己申告した名称)')).toBeInTheDocument()
    expect(screen.getByText('claude.ai')).toBeInTheDocument()
    expect(screen.getByText('勤怠の下書き作成')).toBeInTheDocument()
    expect(
      screen.getByText('承認するとこのアプリが組織で認定され、全社員が打刻・下書き作成などの更新操作を許可できるようになります。'),
    ).toBeInTheDocument()
    expect(screen.queryByText(/この申請は完了しています/)).not.toBeInTheDocument()
  })

  it.each(['approved', 'rejected', 'cancelled'] as const)('does not show the future-tense warning for a %s mcp_client request', (status) => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          status,
          subject_type: 'mcp_client',
          subject: { type: 'mcp_client', client_id: 'c', client_name: 'Claude Desktop', redirect_host: 'claude.ai', purpose: null },
        }}
      />,
    )

    expect(screen.queryByText(/承認するとこのアプリが組織で認定され/)).not.toBeInTheDocument()
    expect(screen.getByText('Claude Desktop')).toBeInTheDocument()
    const note = screen.queryByText('この申請は完了しています。認定の仕組みは廃止され、現在は誰でも信頼を変更できます。')
    if (status === 'approved') expect(note).toBeInTheDocument()
    else expect(note).not.toBeInTheDocument()
  })

  it('does not use the word 「信頼」 in the mcp_client subject detail', () => {
    const { container } = render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'mcp_client',
          subject: {
            type: 'mcp_client',
            client_id: 'client-uuid-1',
            client_name: 'Claude Desktop',
            redirect_host: 'claude.ai',
            purpose: null,
          },
        }}
      />,
    )

    expect(container.textContent).not.toContain('信頼')
  })

  it('shows a dash for the missing name, host and purpose of an mcp_client subject', () => {
    render(
      <WorkflowRequestSubjectDetail
        request={{
          ...baseRequest,
          subject_type: 'mcp_client',
          subject: {
            type: 'mcp_client',
            client_id: 'client-uuid-2',
            client_name: null,
            redirect_host: null,
            purpose: null,
          },
        }}
      />,
    )

    expect(screen.getByText('名前').nextElementSibling).toHaveTextContent('-')
    expect(screen.getByText('接続先ホスト').nextElementSibling).toHaveTextContent('-')
    expect(screen.getByText('利用目的').nextElementSibling).toHaveTextContent('-')
  })
})
