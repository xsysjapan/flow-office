<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\Leave\Support\LeaveUsageQuery;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\ApproveWorkflowRequests;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Domain\Workflow\Commands\CancelWorkflowRequests;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\RejectWorkflowRequest;
use App\Domain\Workflow\Commands\ReturnWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestViewPolicy;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRequestHistoryEntryResource;
use App\Http\Resources\WorkflowRequestResource;
use App\Models\AttendanceDay;
use App\Models\AttendanceMonth;
use App\Models\CompensatoryLeaveRequest;
use App\Models\ExpenseClaim;
use App\Models\PaidLeaveRequest;
use App\Models\ShiftSwapRequest;
use App\Models\SpecialLeaveRequest;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestHistoryEntry;
use App\Support\TokenAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * UC-W002〜UC-W005: 汎用申請の作成・提出・承認・差戻し・取消。
 */
#[OA\Tag(name: '汎用申請', description: '申請の作成・提出・承認・差戻し・取消')]
class WorkflowRequestController extends Controller
{
    /**
     * 申請センター画面向け: 自分が申請者(applicant_user_id)である申請の一覧を、
     * ステータス・申請種別(subject_type)で絞り込んでページネーション付きで返す。
     * レスポンス形状はindexToApprove/showと同じWorkflowRequestResourceを使い、
     * 各行に`subject_summary`(ドメインごとの要約)を含める(request_center_itemsの
     * ような専用Projectionは持たず、既存のworkflow_requestsを正として参照する)。
     * `status`を省略した場合はdraftを除く全件を返す(自分の申請一覧なのでdraftを
     * 含めても支障はないが、他のto-approve系と挙動を揃えるため既定は絞り込みなしとする)。
     */
    #[OA\Get(
        path: '/workflow-requests/mine',
        operationId: 'workflowRequests.mine',
        summary: '自分の申請一覧を取得する',
        tags: ['汎用申請'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['draft', 'submitted', 'approved', 'returned', 'cancelled', 'rejected'])),
            new OA\Parameter(name: 'subject_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function indexMine(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'submitted', 'approved', 'returned', 'cancelled', 'rejected'])],
            'subject_type' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $requests = WorkflowRequest::query()
            ->with(['requestType', 'applicant', 'approver'])
            ->where('applicant_user_id', $request->user()->id)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['subject_type'] ?? null, fn ($query, $subjectType) => $query->where('subject_type', $subjectType))
            ->latest()
            ->paginate($data['per_page'] ?? 20);

        return WorkflowRequestResource::collection($requests);
    }

    /**
     * UC-W004: 自分が承認者に指定された申請の一覧。既定では承認待ち(submitted)のみを返すが、
     * ステータス・年月での絞り込みにより過去の承認履歴(approved/returned/cancelled)も
     * 検索できる(AttendanceController::monthsToApproveと同じ絞り込み+ページングの形)。
     * `status`を省略した場合は常に`submitted`のみを返す(既存呼び出し元との後方互換)。
     * 一方、「すべて」を明示的に検索したい場合は`status=all`を渡す(絞り込みなしの意味の
     * 予約語。draft状態の他人の下書きを検索させないよう、'draft'自体は許可しない)。
     * `status=all`は下書き(draft)を除いた全件(rejectedを含む)を返す。
     * 応答の`meta.status_counts`(submitted/approved/returned/cancelled/rejected/all)は、自分が承認者の申請を
     * `year_month`だけで絞った件数(`status`・ページングは件数に影響しない。allはdraftを除く)。
     */
    #[OA\Get(
        path: '/workflow-requests/to-approve',
        operationId: 'workflowRequests.toApprove',
        summary: '承認対象申請一覧を取得する',
        description: '自分が承認者の申請を返す。status省略時はsubmitted、status=allはdraftを除く全件。meta.status_counts(submitted/approved/returned/cancelled/rejected/all)は年月のみ適用した件数で、status・ページングに影響されない。',
        tags: ['汎用申請'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['submitted', 'approved', 'returned', 'cancelled', 'rejected', 'all'])),
            new OA\Parameter(name: 'year_month', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function indexToApprove(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['submitted', 'approved', 'returned', 'cancelled', 'rejected', 'all'])],
            'year_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $status = $data['status'] ?? 'submitted';
        $yearMonth = $data['year_month'] ?? null;
        $userId = $request->user()->id;

        $requests = WorkflowRequest::query()
            ->with(['requestType', 'applicant', 'approver'])
            ->where('approver_user_id', $userId)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($status === 'all', fn ($query) => $query->where('status', '!=', 'draft'))
            ->when($yearMonth, fn ($query, $yearMonth) => $this->applySubmittedYearMonth($query, $yearMonth))
            ->latest()
            ->paginate($data['per_page'] ?? 20);

        return WorkflowRequestResource::collection($requests)->additional([
            'meta' => ['status_counts' => $this->toApproveStatusCounts($userId, $yearMonth)],
        ]);
    }

    /**
     * 承認対象一覧の状態別件数。year_monthは適用し、statusは適用しない(タブの件数に使う)。
     * allはdraftを除く(rejectedを含む)。
     *
     * @return array{submitted: int, approved: int, returned: int, cancelled: int, rejected: int, all: int}
     */
    private function toApproveStatusCounts(string $userId, ?string $yearMonth): array
    {
        $row = WorkflowRequest::query()
            ->where('approver_user_id', $userId)
            ->when($yearMonth, fn ($query, $yearMonth) => $this->applySubmittedYearMonth($query, $yearMonth))
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS submitted_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS approved_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS returned_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS cancelled_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS rejected_count, '
                .'SUM(CASE WHEN status <> ? THEN 1 ELSE 0 END) AS all_count',
                ['submitted', 'approved', 'returned', 'cancelled', 'rejected', 'draft'],
            )
            ->first();

        return [
            'submitted' => (int) $row->submitted_count,
            'approved' => (int) $row->approved_count,
            'returned' => (int) $row->returned_count,
            'cancelled' => (int) $row->cancelled_count,
            'rejected' => (int) $row->rejected_count,
            'all' => (int) $row->all_count,
        ];
    }

    private function applySubmittedYearMonth(Builder $query, string $yearMonth): Builder
    {
        [$year, $month] = explode('-', $yearMonth);

        return $query->whereYear('submitted_at', $year)->whereMonth('submitted_at', $month);
    }

    #[OA\Get(
        path: '/workflow-requests/{workflowRequest}',
        operationId: 'workflowRequests.show',
        summary: '申請詳細を取得する',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function show(Request $request, WorkflowRequest $workflowRequest, WorkflowRequestViewPolicy $viewPolicy): JsonResponse
    {
        // 閲覧の可否はWorkflowRequestViewPolicy(フルアクセス以外は申請者・承認者・共有先のみ)。
        $viewPolicy->authorizeView($workflowRequest, $request->user(), TokenAccess::hasFullAccess($request));

        $workflowRequest->load(['requestType', 'applicant', 'approver', 'attachments']);

        // AppServiceProviderでJsonResource::withoutWrapping()しているため、他のエンドポイント
        // と同じくトップレベルを"data"でラップしない(WorkflowRequestResourceの形状に合わせる)。
        // resolve()経由で呼ぶことで、$this->when()が返すMissingValueが正しくフィルタされる
        // (toArray()を直接呼ぶとMissingValueがそのまま残ってしまう)。
        $data = (new WorkflowRequestResource($workflowRequest))->resolve($request);

        if ($workflowRequest->subject_type === null) {
            return response()->json($data);
        }

        $data['subject'] = match ($workflowRequest->subject_type) {
            'attendance_month' => $this->buildAttendanceMonthSubject($workflowRequest->subject_id),
            'expense_claim' => $this->buildExpenseClaimSubject($workflowRequest->subject_id),
            'paid_leave_request', 'paid_leave_cancellation' => $this->buildPaidLeaveRequestSubject($workflowRequest),
            'special_leave_request', 'special_leave_cancellation' => $this->buildSpecialLeaveRequestSubject($workflowRequest),
            'compensatory_leave_request', 'compensatory_leave_cancellation' => $this->buildCompensatoryLeaveRequestSubject($workflowRequest),
            'shift_swap_request' => $this->buildShiftSwapRequestSubject($workflowRequest->subject_id),
            'mcp_client' => $this->buildMcpClientTrustSubject($workflowRequest),
            default => null,
        };

        return response()->json($data);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildAttendanceMonthSubject(?string $subjectId): ?array
    {
        $month = AttendanceMonth::query()->find($subjectId);

        if ($month === null) {
            return null;
        }

        $days = AttendanceDay::query()
            ->with('breaks')
            ->where('user_id', $month->user_id)
            ->where('work_date', 'like', "{$month->year_month}%")
            ->orderBy('work_date')
            ->get();

        return [
            'type' => 'attendance_month',
            'id' => $month->id,
            'user_id' => $month->user_id,
            'year_month' => $month->year_month,
            'status' => $month->status,
            'is_rejection' => (bool) $month->is_rejection,
            'submitted_at' => $month->submitted_at?->toIso8601String(),
            'approved_at' => $month->approved_at?->toIso8601String(),
            'returned_at' => $month->returned_at?->toIso8601String(),
            'return_comment' => $month->return_comment,
            'days' => $days->map(fn (AttendanceDay $day) => [
                'id' => $day->id,
                'work_date' => $day->work_date?->toDateString(),
                'status' => $day->status,
                'actual_start_at' => $day->actual_start_at?->toIso8601String(),
                'actual_end_at' => $day->actual_end_at?->toIso8601String(),
                'breaks' => $day->breaks->map(fn ($break) => [
                    'id' => $break->id,
                    'break_start_at' => $break->break_start_at?->toIso8601String(),
                    'break_end_at' => $break->break_end_at?->toIso8601String(),
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildExpenseClaimSubject(?string $subjectId): ?array
    {
        $claim = ExpenseClaim::query()->with('items.category')->find($subjectId);

        if ($claim === null) {
            return null;
        }

        return [
            'type' => 'expense_claim',
            'id' => $claim->id,
            'employee_id' => $claim->employee_id,
            'title' => $claim->title,
            'status' => $claim->status,
            'is_rejection' => (bool) $claim->is_rejection,
            'total_amount' => $claim->total_amount,
            'period_from' => $claim->period_from?->toDateString(),
            'period_to' => $claim->period_to?->toDateString(),
            'submitted_at' => $claim->submitted_at?->toIso8601String(),
            'approved_at' => $claim->approved_at?->toIso8601String(),
            'items' => $claim->items->map(fn ($item) => [
                'id' => $item->id,
                'category_id' => $item->category_id,
                'category_name' => $item->category?->name,
                'usage_date' => $item->usage_date?->toDateString(),
                'description' => $item->description,
                'amount' => $item->amount,
                'commuting_deduction_amount' => $item->commuting_deduction_amount,
                'reimbursement_amount' => $item->reimbursement_amount,
                'payment_bearer' => $item->payment_bearer,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPaidLeaveRequestSubject(WorkflowRequest $workflowRequest): ?array
    {
        $request = PaidLeaveRequest::query()->with(['user', 'approver', 'days'])->find($workflowRequest->subject_id);

        if ($request === null) {
            return null;
        }

        return [
            // 取消の申請のワークフローでは*_leave_cancellation(元の休暇の申請の内容と取消の申請の状態を返す)。
            'type' => $workflowRequest->subject_type,
            'id' => $request->id,
            'user_id' => $request->user_id,
            'status' => $request->status,
            'is_rejection' => (bool) $request->is_rejection,
            // 日の一覧(昇順。期間・複数日の申請は2日以上。日数はrequested_days)。target_dateは日の一覧の最初の日(互換)。
            'dates' => $request->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
            'target_date' => $request->target_date?->toDateString(),
            'leave_type' => $request->leave_type,
            'leave_type_label' => WorkflowRequestResource::leaveTypeLabel($request->leave_type),
            'hours' => $request->hours !== null ? (float) $request->hours : null,
            'requested_days' => (float) $request->requested_days,
            // 申請内容の理由(元の休暇の理由)。取消の理由は下のcancellation_reason。
            'reason' => $request->reason,
            ...$this->cancellationReasonFields($workflowRequest),
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'approved_at' => $request->approved_at?->toIso8601String(),
            'returned_at' => $request->returned_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'cancellation' => LeaveCancellationRequestStatus::summary($request->cancellation_workflow_request_id, $request->cancellation_status, (bool) $request->cancellation_is_rejection),
            'request_group_dates' => $this->requestGroupDates(PaidLeaveRequest::class, $request->request_group_id),
            'used_days_last_year' => LeaveUsageQuery::usedDaysWithinPastYear($request->user_id, PaidLeaveRequest::class),
            ...$this->leaveUsageBreakdownFields($request->user_id, PaidLeaveRequest::class),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildSpecialLeaveRequestSubject(WorkflowRequest $workflowRequest): ?array
    {
        $request = SpecialLeaveRequest::query()->with(['user', 'approver', 'specialLeaveType', 'days'])->find($workflowRequest->subject_id);

        if ($request === null) {
            return null;
        }

        return [
            // 取消の申請のワークフローでは*_leave_cancellation(元の休暇の申請の内容と取消の申請の状態を返す)。
            'type' => $workflowRequest->subject_type,
            'id' => $request->id,
            'user_id' => $request->user_id,
            'status' => $request->status,
            'is_rejection' => (bool) $request->is_rejection,
            // 日の一覧(昇順。期間・複数日の申請は2日以上。日数はrequested_days)。target_dateは日の一覧の最初の日(互換)。
            'dates' => $request->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
            'target_date' => $request->target_date?->toDateString(),
            'leave_type' => $request->leave_type,
            'leave_type_label' => WorkflowRequestResource::leaveTypeLabel($request->leave_type),
            'special_leave_type_id' => $request->special_leave_type_id,
            'special_leave_type_name' => $request->specialLeaveType?->name,
            'hours' => $request->hours !== null ? (float) $request->hours : null,
            'requested_days' => (float) $request->requested_days,
            // 申請内容の理由(元の休暇の理由)。取消の理由は下のcancellation_reason。
            'reason' => $request->reason,
            ...$this->cancellationReasonFields($workflowRequest),
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'approved_at' => $request->approved_at?->toIso8601String(),
            'returned_at' => $request->returned_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'cancellation' => LeaveCancellationRequestStatus::summary($request->cancellation_workflow_request_id, $request->cancellation_status, (bool) $request->cancellation_is_rejection),
            'request_group_dates' => $this->requestGroupDates(SpecialLeaveRequest::class, $request->request_group_id),
            'used_days_last_year' => LeaveUsageQuery::usedDaysWithinPastYear(
                $request->user_id,
                SpecialLeaveRequest::class,
                $request->special_leave_type_id,
            ),
            ...$this->leaveUsageBreakdownFields($request->user_id, SpecialLeaveRequest::class, $request->special_leave_type_id),
        ];
    }

    /**
     * 取消の申請のワークフロー(subject_type=*_leave_cancellation)だけ、取消の理由(form_data.reason。無ければnull)を返す。
     * 元の休暇の理由(subject.reason)とは別の項目(承認者が区別して見られるように分けている)。
     *
     * @return array<string, string|null>
     */
    private function cancellationReasonFields(WorkflowRequest $workflowRequest): array
    {
        if (! str_ends_with((string) $workflowRequest->subject_type, '_cancellation')) {
            return [];
        }

        return ['cancellation_reason' => $workflowRequest->form_data['reason'] ?? null];
    }

    /**
     * 「申請中(submitted)」「承認済み(approved)」の直近1年内訳をAPIレスポンス用のキー名で返す
     * (残数は承認済み分のみで消化されるため、申請中の積み上がりを別枠で可視化するために使う。
     * LeaveUsageQuery::usageBreakdownWithinPastYear参照)。
     *
     * @param  class-string<PaidLeaveRequest>|class-string<SpecialLeaveRequest>|class-string<CompensatoryLeaveRequest>  $requestModelClass
     * @return array{pending_days_last_year: float, approved_days_last_year: float}
     */
    private function leaveUsageBreakdownFields(string $userId, string $requestModelClass, ?string $specialLeaveTypeId = null): array
    {
        $breakdown = LeaveUsageQuery::usageBreakdownWithinPastYear($userId, $requestModelClass, $specialLeaveTypeId);

        return [
            'pending_days_last_year' => $breakdown['pending_days'],
            'approved_days_last_year' => $breakdown['approved_days'],
        ];
    }

    /**
     * 同じ`request_group_id`を持つ全行の対象日一覧(既存の「期間でまとめて申請された日ごとの申請」(兄弟の申請)であることを
     * 承認者に示すため。新しい期間・複数日の申請は1つの申請でdatesを持つ)。request_group_idがnullの場合はnullを返す。
     *
     * @param  class-string<PaidLeaveRequest>|class-string<SpecialLeaveRequest>  $requestModelClass
     * @return list<string>|null
     */
    private function requestGroupDates(string $requestModelClass, ?string $requestGroupId): ?array
    {
        if ($requestGroupId === null) {
            return null;
        }

        return $requestModelClass::query()
            ->where('request_group_id', $requestGroupId)
            ->orderBy('target_date')
            ->get()
            ->map(fn ($row) => $row->target_date->toDateString())
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildCompensatoryLeaveRequestSubject(WorkflowRequest $workflowRequest): ?array
    {
        $request = CompensatoryLeaveRequest::query()->with(['user', 'approver', 'days'])->find($workflowRequest->subject_id);

        if ($request === null) {
            return null;
        }

        return [
            // 取消の申請のワークフローでは*_leave_cancellation(元の休暇の申請の内容と取消の申請の状態を返す)。
            'type' => $workflowRequest->subject_type,
            'id' => $request->id,
            'user_id' => $request->user_id,
            'status' => $request->status,
            'is_rejection' => (bool) $request->is_rejection,
            // 日の一覧(昇順。期間・複数日の申請は2日以上。日数はrequested_days)。target_dateは日の一覧の最初の日(互換)。
            'dates' => $request->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all(),
            'target_date' => $request->target_date?->toDateString(),
            'leave_type' => $request->leave_type,
            'leave_type_label' => WorkflowRequestResource::leaveTypeLabel($request->leave_type),
            'hours' => $request->hours !== null ? (float) $request->hours : null,
            'requested_days' => (float) $request->requested_days,
            // 申請内容の理由(元の休暇の理由)。取消の理由は下のcancellation_reason。
            'reason' => $request->reason,
            ...$this->cancellationReasonFields($workflowRequest),
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'approved_at' => $request->approved_at?->toIso8601String(),
            'returned_at' => $request->returned_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'cancellation' => LeaveCancellationRequestStatus::summary($request->cancellation_workflow_request_id, $request->cancellation_status, (bool) $request->cancellation_is_rejection),
            'request_group_dates' => $this->requestGroupDates(CompensatoryLeaveRequest::class, $request->request_group_id),
            'used_days_last_year' => LeaveUsageQuery::usedDaysWithinPastYear($request->user_id, CompensatoryLeaveRequest::class),
            ...$this->leaveUsageBreakdownFields($request->user_id, CompensatoryLeaveRequest::class),
        ];
    }

    /**
     * MCPクライアントの認定の依頼(subject_type=mcp_client)。表示は申請フォームの値(依頼の時点の値)から作る。
     * クライアントの状態(認定済みか等)は他文脈のため含めない(Integration文脈の対応表を読まない)。
     *
     * @return array<string, mixed>
     */
    private function buildMcpClientTrustSubject(WorkflowRequest $workflowRequest): array
    {
        $form = $workflowRequest->form_data ?? [];

        return [
            'type' => 'mcp_client',
            'client_id' => $workflowRequest->subject_id,
            'client_name' => $form['client_name'] ?? null,
            'redirect_host' => $form['redirect_host'] ?? null,
            'purpose' => $form['purpose'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildShiftSwapRequestSubject(?string $subjectId): ?array
    {
        $swap = ShiftSwapRequest::query()->find($subjectId);

        if ($swap === null) {
            return null;
        }

        return [
            'type' => 'shift_swap_request',
            'id' => $swap->id,
            'user_id' => $swap->user_id,
            'status' => $swap->status,
            'is_rejection' => (bool) $swap->is_rejection,
            'target_date' => $swap->target_date?->toDateString(),
            'substitute_date' => $swap->substitute_date?->toDateString(),
            'reason' => $swap->reason,
            'return_comment' => $swap->return_comment,
            'submitted_at' => $swap->submitted_at?->toIso8601String(),
            'approved_at' => $swap->approved_at?->toIso8601String(),
            'returned_at' => $swap->returned_at?->toIso8601String(),
            'cancelled_at' => $swap->cancelled_at?->toIso8601String(),
        ];
    }

    #[OA\Post(
        path: '/workflow-requests',
        operationId: 'workflowRequests.store',
        summary: '申請の下書きを作成する',
        tags: ['汎用申請'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request_type_code', 'title', 'form_data'], properties: [new OA\Property(property: 'request_type_code', type: 'string'), new OA\Property(property: 'title', type: 'string'), new OA\Property(property: 'form_data', type: 'object'), new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'resubmission_of', type: 'string', format: 'uuid', nullable: true, description: '「申請し直す」の元の(差戻し・却下された)申請ID')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'request_type_code' => ['required', 'string'],
            'title' => ['required', 'string', 'max:255'],
            'form_data' => ['present', 'array'],
            'approver_user_id' => ['nullable', 'string', 'exists:users,id'],
            'resubmission_of' => ['nullable', 'string', 'exists:workflow_requests,id'],
        ]);

        $workflowRequest = $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $data['request_type_code'],
            applicantUserId: $request->user()->id,
            title: $data['title'],
            formData: $data['form_data'],
            approverUserId: $data['approver_user_id'] ?? null,
            resubmissionOf: $data['resubmission_of'] ?? null,
        ));

        $resource = new WorkflowRequestResource($workflowRequest->load(['requestType', 'applicant', 'approver']));

        return $resource->response()->setStatusCode(201);
    }

    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/resubmit-draft',
        operationId: 'workflowRequests.resubmitDraft',
        summary: '差し戻された・却下された汎用申請を「申請し直す」ための新しい下書きを作る(元のフォームの値・添付を複製する)',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function resubmitDraft(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): JsonResponse
    {
        // 申請者・差戻し・同じ種類の検証はDraftWorkflowRequestHandlerが行う。添付は添付の文脈のReactorが複製する。
        $draft = $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $workflowRequest->requestType?->code,
            applicantUserId: $request->user()->id,
            title: $workflowRequest->title,
            formData: $workflowRequest->form_data ?? [],
            approverUserId: $workflowRequest->approver_user_id,
            resubmissionOf: $workflowRequest->id,
        ));

        $resource = new WorkflowRequestResource($draft->load(['requestType', 'applicant', 'approver', 'attachments']));

        return $resource->response()->setStatusCode(201);
    }

    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/submit',
        operationId: 'workflowRequests.submit',
        summary: '申請を提出する',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function submit(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): WorkflowRequestResource
    {
        $data = $request->validate([
            'approver_user_id' => ['nullable', 'string', 'exists:users,id'],
        ]);

        $commandBus->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            submittedByUserId: $request->user()->id,
            approverUserId: $data['approver_user_id'] ?? null,
        ));

        return new WorkflowRequestResource($workflowRequest->refresh()->load(['requestType', 'applicant', 'approver']));
    }

    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/approve',
        operationId: 'workflowRequests.approve',
        summary: '申請を承認する',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function approve(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): WorkflowRequestResource
    {
        $commandBus->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            approvedByUserId: $request->user()->id,
        ));

        return new WorkflowRequestResource($workflowRequest->refresh()->load(['requestType', 'applicant', 'approver']));
    }

    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/return',
        operationId: 'workflowRequests.return',
        summary: '申請を差し戻す',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['comment'], properties: [new OA\Property(property: 'comment', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function return(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): WorkflowRequestResource
    {
        $data = $request->validate(['comment' => ['required', 'string']]);

        $commandBus->dispatch(new ReturnWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            returnedByUserId: $request->user()->id,
            comment: $data['comment'],
        ));

        return new WorkflowRequestResource($workflowRequest->refresh()->load(['requestType', 'applicant', 'approver']));
    }

    /**
     * spec 論点2-2 (UC-L09相当): 承認者が申請を却下する(最終状態。再申請は「申請し直す」で新しい申請を作る)。
     * 業務と連携した申請も却下できる(業務側は差戻しと同じ結果)。MCPクライアントの認定の依頼は却下できない。
     */
    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/reject',
        operationId: 'workflowRequests.reject',
        summary: '申請を却下する',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['reason'], properties: [new OA\Property(property: 'reason', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function reject(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): WorkflowRequestResource
    {
        $data = $request->validate(['reason' => ['required', 'string']]);

        $commandBus->dispatch(new RejectWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            rejectedByUserId: $request->user()->id,
            reason: $data['reason'],
        ));

        return new WorkflowRequestResource($workflowRequest->refresh()->load(['requestType', 'applicant', 'approver']));
    }

    /**
     * UC-W003/UC-W004 コメント履歴: この申請の専用履歴Projection
     * (workflow_request_history_entries)を時系列で返す。stored_events(EventStore)を
     * 直接公開しない(イベントクラス名・payload形状への依存を避けるため。
     * docs/29-event-sourcing-framework-migration.md参照)。
     * 申請者・承認者・管理者のみ閲覧可能(汎用監査ログAPIとは別に、資源に紐づけて認可する)。
     */
    #[OA\Get(
        path: '/workflow-requests/{workflowRequest}/history',
        operationId: 'workflowRequests.history',
        summary: '申請の履歴を取得する',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function history(Request $request, WorkflowRequest $workflowRequest): AnonymousResourceCollection
    {
        $user = $request->user();

        abort_unless(
            $user->id === $workflowRequest->applicant_user_id
                || $user->id === $workflowRequest->approver_user_id
                || app(EffectiveAccessResolver::class)->hasGlobalPermission($user, 'approval.execute'),
            403,
            'この申請の履歴を閲覧する権限がありません。'
        );

        $entries = WorkflowRequestHistoryEntry::query()
            ->where('workflow_request_id', $workflowRequest->id)
            ->orderBy('occurred_at')
            ->get();

        return WorkflowRequestHistoryEntryResource::collection($entries);
    }

    #[OA\Post(
        path: '/workflow-requests/{workflowRequest}/cancel',
        operationId: 'workflowRequests.cancel',
        summary: '申請を取り消す',
        tags: ['汎用申請'],
        parameters: [new OA\Parameter(name: 'workflowRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['reason'], properties: [new OA\Property(property: 'reason', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function cancel(Request $request, WorkflowRequest $workflowRequest, CommandBus $commandBus): WorkflowRequestResource
    {
        $data = $request->validate(['reason' => ['required', 'string']]);

        $commandBus->dispatch(new CancelWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            cancelledByUserId: $request->user()->id,
            reason: $data['reason'],
        ));

        return new WorkflowRequestResource($workflowRequest->refresh()->load(['requestType', 'applicant', 'approver']));
    }

    #[OA\Post(
        path: '/workflow-requests/bulk-cancel',
        operationId: 'workflowRequests.bulkCancel',
        summary: '自分の申請を一括で取り消す(全部か無しか)',
        description: '1件でも取り消せない申請があれば何も取り消さず、422(code: bulk_operation_rejected)で対象ごとの理由を返す。',
        tags: ['汎用申請'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['workflow_request_ids', 'reason'], properties: [
            new OA\Property(property: 'workflow_request_ids', type: 'array', maxItems: 100, items: new OA\Items(type: 'string', format: 'uuid')),
            new OA\Property(property: 'reason', type: 'string'),
        ])),
        responses: [new OA\Response(response: 200, description: '処理した申請の一覧'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: '入力の検証エラー、または処理できない申請がある(bulk_operation_rejected)')],
    )]
    public function bulkCancel(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'workflow_request_ids' => ['required', 'array', 'min:1', 'max:100'],
            'workflow_request_ids.*' => ['required', 'string', 'distinct', 'exists:workflow_requests,id'],
            'reason' => ['required', 'string'],
        ]);

        $result = $commandBus->dispatch(new CancelWorkflowRequests(
            workflowRequestIds: $data['workflow_request_ids'],
            cancelledByUserId: $request->user()->id,
            reason: $data['reason'],
        ));

        return $this->bulkResponse($result);
    }

    #[OA\Post(
        path: '/workflow-requests/bulk-approve',
        operationId: 'workflowRequests.bulkApprove',
        summary: '申請を一括で承認する(全部か無しか)',
        description: '1件でも承認できない申請があれば何も承認せず、422(code: bulk_operation_rejected)で対象ごとの理由を返す。業務側の承認は承認イベントを受けるReactorの連鎖で行われる。',
        tags: ['汎用申請'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['workflow_request_ids'], properties: [
            new OA\Property(property: 'workflow_request_ids', type: 'array', maxItems: 100, items: new OA\Items(type: 'string', format: 'uuid')),
        ])),
        responses: [new OA\Response(response: 200, description: '処理した申請の一覧'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: '入力の検証エラー、または処理できない申請がある(bulk_operation_rejected)')],
    )]
    public function bulkApprove(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'workflow_request_ids' => ['required', 'array', 'min:1', 'max:100'],
            'workflow_request_ids.*' => ['required', 'string', 'distinct', 'exists:workflow_requests,id'],
        ]);

        $result = $commandBus->dispatch(new ApproveWorkflowRequests(
            workflowRequestIds: $data['workflow_request_ids'],
            approvedByUserId: $request->user()->id,
        ));

        return $this->bulkResponse($result);
    }

    /**
     * @param  array{processed: list<int|string>, skipped: list<int|string>}  $result
     */
    private function bulkResponse(array $result): JsonResponse
    {
        $data = [];
        foreach ($result['processed'] as $id) {
            $data[] = ['id' => $id, 'result' => 'processed'];
        }
        foreach ($result['skipped'] as $id) {
            $data[] = ['id' => $id, 'result' => 'skipped'];
        }

        return response()->json(['data' => $data]);
    }
}
