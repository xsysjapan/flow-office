<?php

namespace App\Http\Controllers\Api;

use App\Domain\CompensatoryLeave\Commands\CancelCompensatoryLeaveRequest;
use App\Domain\CompensatoryLeave\Commands\RequestCompensatoryLeave;
use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Domain\CompensatoryLeaveAccount\Commands\ApproveCompensatoryLeaveGrantCancellation;
use App\Domain\CompensatoryLeaveAccount\Commands\GrantCompensatoryLeave;
use App\Domain\CompensatoryLeaveAccount\Commands\GrantCompensatoryLeaveToUsers;
use App\Domain\CompensatoryLeaveAccount\Commands\RequestCompensatoryLeaveGrantCancellation;
use App\Domain\CompensatoryLeaveAccount\Commands\RevokeCompensatoryLeaveAccountGrant;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Leave\Support\LeaveRequestDates;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\EventSourcing\ManualGrantId;
use App\Domain\Leave\Support\LeaveHistoryQuery;
use App\Domain\LeaveRequestLink\LeaveRequestWorkflowLinks;
use App\Domain\UserManagement\Services\GroupMemberExpander;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\ReturnWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Http\Controllers\Controller;
use App\Http\Resources\CompensatoryLeaveGrantResource;
use App\Http\Resources\CompensatoryLeaveRequestResource;
use App\Http\Resources\CompensatoryLeaveUsageResource;
use App\Http\Resources\StoredEventResource;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveGrantCancellation;
use App\Models\CompensatoryLeaveGrantStatus;
use App\Models\CompensatoryLeaveRequest;
use App\Models\CompensatoryLeaveRequestStatus;
use App\Models\CompensatoryLeaveUsage;
use App\Models\LeaveRequestWorkflowLink;
use App\Models\PaidLeaveType;
use App\Models\SystemSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * 代休の残数管理・消化申請・承認。付与(Grant)は休日出勤の勤怠実績から自動導出されるため
 * (App\Domain\CompensatoryLeave参照)、このControllerでは付与のCRUDは提供しない。
 * 特別休暇(SpecialLeaveController)と同じ承認要否分岐パターンを踏襲する。
 */
#[OA\Tag(name: '代休', description: '代休の残数・消化申請・承認')]
class CompensatoryLeaveController extends Controller
{
    #[OA\Get(
        path: '/compensatory-leave/grants/mine',
        operationId: 'compensatoryLeave.grants.mine',
        summary: '自分の代休残数を取得する(取り消した付与・残りの無い付与は含めない)',
        description: '本人の残りのある(残日数または残分数が0より大きい)代休付与を返す。取消(status=cancelled)された付与は含めない。仮(draft)と確定(confirmed)の付与は返す。取消の記録は代休履歴で確認する。',
        tags: ['代休'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function myGrants(Request $request): AnonymousResourceCollection
    {
        $grants = CompensatoryLeaveGrant::query()
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', CompensatoryLeaveGrantStatus::CANCELLED)
            ->where(fn ($query) => $query->where('remaining_days', '>', 0)->orWhere('remaining_minutes', '>', 0))
            ->orderByRaw('expires_on is null')
            ->orderBy('expires_on')
            ->get();

        return CompensatoryLeaveGrantResource::collection($grants);
    }

    #[OA\Get(
        path: '/compensatory-leave/grants/user/{userId}',
        operationId: 'compensatoryLeave.grants.forUser',
        summary: '社員の代休残数を取得する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function grantsForUser(string $userId): AnonymousResourceCollection
    {
        $grants = CompensatoryLeaveGrant::query()
            ->where('user_id', $userId)
            ->orderByRaw('expires_on is null')
            ->orderBy('expires_on')
            ->get();

        return CompensatoryLeaveGrantResource::collection($grants);
    }

    /**
     * 管理者が、休日出勤の対象日(workDate)を指定して代休を手動付与する
     * (App\Domain\CompensatoryLeave\Handlers\GrantCompensatoryLeaveHandler参照。
     * 付与日数は勤怠実績からの自動導出と同じルールで算出され、承認不要でstatus=confirmedの
     * まま作成される)。
     */
    #[OA\Post(
        path: '/compensatory-leave/grants',
        operationId: 'compensatoryLeave.grants.store',
        summary: '代休を手動付与する',
        tags: ['代休'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['user_id', 'work_date'], properties: [new OA\Property(property: 'user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'work_date', type: 'string', format: 'date', description: '実際に休日出勤した日'), new OA\Property(property: 'expires_on', type: 'string', format: 'date', nullable: true), new OA\Property(property: 'grant_reason', type: 'string', nullable: true), new OA\Property(property: 'request_id', type: 'string', format: 'uuid', nullable: true, description: '再送を二重付与にしないための識別子(付与IDを request_id と user_id から決める)')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function grant(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'exists:users,id'],
            'work_date' => ['required', 'date'],
            'expires_on' => ['nullable', 'date', 'after:work_date'],
            'grant_reason' => ['nullable', 'string'],
            'request_id' => ['nullable', 'uuid'],
        ]);

        // request_idがあれば付与IDを request_id と利用者IDから決め、同じ request_id の再送は何もせず成功にする(無ければ採番)。
        $requestId = $data['request_id'] ?? null;
        $grantId = $requestId !== null
            ? ManualGrantId::for('compensatory_leave', $requestId, $data['user_id'])
            : (string) Str::uuid();

        $commandBus->dispatch(new GrantCompensatoryLeave(
            userId: $data['user_id'],
            workDate: $data['work_date'],
            grantId: $grantId,
            expiresOn: $data['expires_on'] ?? null,
            grantReason: $data['grant_reason'] ?? null,
            idempotent: $requestId !== null,
        ));

        return (new CompensatoryLeaveGrantResource(CompensatoryLeaveGrant::query()->findOrFail($grantId)))->response()->setStatusCode(201);
    }

    /**
     * 代休を複数の利用者へ手動付与する(1つのCommand。全部か無しか: 1人でも付与できなければ何も記録せず、
     * 422(code: bulk_operation_rejected)で失敗した利用者と理由を返す)。対象は個人の指定(`user_ids`)だけ
     * (休日出勤の実績が利用者ごとに要るため、グループの指定は無い)。同じ`request_id`の再送は二重にならず成功する。
     */
    #[OA\Post(
        path: '/compensatory-leave/grants/bulk',
        operationId: 'compensatoryLeave.grants.bulkStore',
        summary: '代休を複数の利用者へ手動付与する(全部か無しか)',
        tags: ['代休'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request_id', 'user_ids', 'work_date'], properties: [new OA\Property(property: 'request_id', type: 'string', format: 'uuid'), new OA\Property(property: 'user_ids', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')), new OA\Property(property: 'work_date', type: 'string', format: 'date', description: '実際に休日出勤した日'), new OA\Property(property: 'expires_on', type: 'string', format: 'date', nullable: true), new OA\Property(property: 'grant_reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response(全員に付与)'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error/付与できない利用者がいる(何も記録しない。code: bulk_operation_rejected)')],
    )]
    public function bulkGrant(Request $request, CommandBus $commandBus, GroupMemberExpander $groupMembers): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'user_ids' => ['required', 'array', 'min:1', 'max:500'],
            'user_ids.*' => ['string', 'distinct', 'exists:users,id'],
            'work_date' => ['required', 'date'],
            'expires_on' => ['nullable', 'date', 'after:work_date'],
            'grant_reason' => ['nullable', 'string'],
        ]);

        $labels = $groupMembers->resolveTargets($request->user(), null, $data['user_ids'], 500);

        $commandBus->dispatch(new GrantCompensatoryLeaveToUsers(
            requestId: $data['request_id'],
            userIds: array_keys($labels),
            workDate: $data['work_date'],
            expiresOn: $data['expires_on'] ?? null,
            grantReason: $data['grant_reason'] ?? null,
            userLabels: $labels,
        ));

        return response()->json([
            'data' => array_map(fn (string $userId) => ['user_id' => $userId, 'user_name' => $labels[$userId]], array_keys($labels)),
        ]);
    }

    /**
     * 管理者が代休Grantを直接取り消す(承認フローを経由しない)。source(attendance/manual)を
     * 問わず利用できる。既存のrequest-cancellation→approve(社員起点の申請→承認)フローは
     * そのまま残し、こちらは管理者起点の別経路として提供する。既存の
     * CancelCompensatoryLeaveGrantHandlerがused_days>0の場合にDomainRuleExceptionを投げる。
     */
    #[OA\Post(
        path: '/compensatory-leave/grants/{grant}/revoke',
        operationId: 'compensatoryLeave.grants.revoke',
        summary: '代休付与を直接取り消す(承認不要)',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'grant', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function revoke(Request $request, CompensatoryLeaveGrant $grant, CommandBus $commandBus): CompensatoryLeaveGrantResource
    {
        $data = $request->validate(['reason' => ['nullable', 'string']]);

        $commandBus->dispatch(new RevokeCompensatoryLeaveAccountGrant(
            userId: $grant->user_id,
            grantId: $grant->id,
            cancelledByUserId: $request->user()->id,
            reason: $data['reason'] ?? null,
        ));

        return new CompensatoryLeaveGrantResource($grant->refresh());
    }

    /**
     * 代休を消化申請する(承認不要の申請)。`RequestCompensatoryLeave`を1つdispatchするだけで、承認の要否は読まない。
     * 承認が必要な設定ではHandlerが422で拒否する(承認が必要な申請は POST /compensatory-leave/requests/workflow)。
     */
    #[OA\Post(
        path: '/compensatory-leave/requests',
        operationId: 'compensatoryLeave.requests.store',
        summary: '代休を消化申請する(承認不要の設定)',
        description: '承認不要の設定(公開設定のcompensatory_leave_requires_approval=false)のときに使う。承認が必要な設定では422(承認が必要です)になるため、POST /compensatory-leave/requests/workflow を使う。',
        tags: ['代休'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['leave_type'], properties: [new OA\Property(property: 'dates', type: 'array', items: new OA\Items(type: 'string', format: 'date'), description: '申請する日(Y-m-d、1日以上。2日以上は全日のみ。勤務予定日でない日・重複した日は422。1つでも拒否されると全体が申請されない)'), new OA\Property(property: 'target_date', type: 'string', format: 'date', description: '互換用(1日)。datesがあればdatesを使う'), new OA\Property(property: 'leave_type', type: 'string'), new OA\Property(property: 'hours', type: 'number', nullable: true), new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'reason', type: 'string', nullable: true), new OA\Property(property: 'request_group_id', type: 'string', format: 'uuid', nullable: true, description: '無視される(互換のために受け付ける。期間・複数日はdatesで1つの申請にする)')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeRequest(Request $request, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $this->validateStoreRequest($request, approverRequired: false);

        $requestId = (string) Str::uuid();

        $commandBus->dispatch(new RequestCompensatoryLeave(
            userId: $request->user()->id,
            dates: LeaveRequestDates::fromInput($data),
            leaveType: $data['leave_type'],
            hours: $data['hours'] ?? null,
            approverUserId: $data['approver_user_id'] ?? null,
            reason: $data['reason'] ?? null,
            workflowRequestId: null,
            requestId: $requestId,
        ));

        $compensatoryLeaveRequest = CompensatoryLeaveRequest::query()->findOrFail($requestId);
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return (new CompensatoryLeaveRequestResource($compensatoryLeaveRequest->load('user', 'approver')))->response()->setStatusCode(201);
    }

    /**
     * 代休を消化申請する(承認が必要な申請)。`DraftWorkflowRequest`を1つdispatchするだけで、承認の要否は読まない。
     * 承認不要の設定ではワークフローの下書きのHandlerが422で拒否する(POST /compensatory-leave/requests を使う)。
     */
    #[OA\Post(
        path: '/compensatory-leave/requests/workflow',
        operationId: 'compensatoryLeave.requests.storeWorkflow',
        summary: '代休を消化申請する(承認が必要な設定。承認者を指定してワークフローを作る)',
        description: '承認が必要な設定(公開設定のcompensatory_leave_requires_approval=true)のときに使う。承認不要の設定では422(承認が不要です)になるため、POST /compensatory-leave/requests を使う。',
        tags: ['代休'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['leave_type', 'approver_user_id'], properties: [new OA\Property(property: 'dates', type: 'array', items: new OA\Items(type: 'string', format: 'date'), description: '申請する日(Y-m-d、1日以上。2日以上は全日のみ。勤務予定日でない日・重複した日は422。1つでも拒否されると全体が申請されない)'), new OA\Property(property: 'target_date', type: 'string', format: 'date', description: '互換用(1日)。datesがあればdatesを使う'), new OA\Property(property: 'leave_type', type: 'string'), new OA\Property(property: 'hours', type: 'number', nullable: true), new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'reason', type: 'string', nullable: true), new OA\Property(property: 'request_group_id', type: 'string', format: 'uuid', nullable: true, description: '無視される(互換のために受け付ける。期間・複数日はdatesで1つの申請にする)'), new OA\Property(property: 'resubmission_of', type: 'string', format: 'uuid', nullable: true, description: '「申請し直す」の元の(差戻しされた)申請のワークフローID')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeWorkflowRequest(Request $request, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $this->validateStoreRequest($request, approverRequired: true);

        // UC-P004相当: 代休申請はworkflow_requestの下書き作成を起点にする。
        // CompensatoryLeaveRequest集約へのRequestCompensatoryLeaveは
        // CompensatoryLeaveRequestOnWorkflowRequestReactorが発行する
        // (ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
        $requestId = (string) Str::uuid();
        $dates = LeaveRequestDates::fromInput($data);
        sort($dates);

        $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $request->user()->id,
            title: LeaveRequestDates::label($dates).' の代休申請',
            formData: [
                'dates' => $dates,
                'target_date' => $dates[0],
                'leave_type' => $data['leave_type'],
                'hours' => $data['hours'] ?? null,
                'reason' => $data['reason'] ?? null,
            ],
            approverUserId: $data['approver_user_id'],
            subjectType: WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_REQUEST,
            subjectId: $requestId,
            resubmissionOf: $data['resubmission_of'] ?? null,
        ));

        $compensatoryLeaveRequest = CompensatoryLeaveRequest::query()->findOrFail($requestId);
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return (new CompensatoryLeaveRequestResource($compensatoryLeaveRequest->load('user', 'approver')))->response()->setStatusCode(201);
    }

    /**
     * 代休申請の入力の検証(形式のみ)。承認者の指定は、承認が必要な入口でだけ必須にする(承認の要否は読まない)。
     *
     * @return array<string, mixed>
     */
    private function validateStoreRequest(Request $request, bool $approverRequired): array
    {
        return $request->validate([
            // 申請する日(1日以上)。互換のため`target_date`(1日)も受け、datesが無ければ[target_date]として扱う。
            'dates' => ['required_without:target_date', 'array', 'min:1'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['required_without:dates', 'date'],
            'leave_type' => ['required', Rule::in(PaidLeaveType::values())],
            'hours' => ['nullable', 'numeric', 'min:0.5'],
            'approver_user_id' => [$approverRequired ? 'required' : 'nullable', 'string', 'exists:users,id'],
            'reason' => ['nullable', 'string'],
            // 無視する(互換のために受け付ける)。期間・複数日はdatesで1つの申請にし、兄弟の申請は作らない。
            'request_group_id' => ['nullable', 'string', 'uuid'],
            // 「申請し直す」の元(差戻しされたワークフローID)。承認が必要な入口(ワークフローを作る経路)だけが使う。
            'resubmission_of' => ['nullable', 'string', 'exists:workflow_requests,id'],
        ]);
    }

    #[OA\Get(
        path: '/compensatory-leave/requests/mine',
        operationId: 'compensatoryLeave.requests.mine',
        summary: '自分の代休申請一覧を取得する(対象日の降順・20件ずつ)',
        description: '本人の代休申請を対象日(target_date。日の一覧の最初の日)の降順、同じ日はidの降順で20件ずつ返す。応答は{ data, links, meta }のページング形式。target_dateを指定するとその日を含む申請だけを返す。',
        tags: ['代休'],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'ページ番号(1以上、既定1)', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'target_date', in: 'query', required: false, description: '対象日(Y-m-d)。指定するとその日を含む申請だけを返す', schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function myRequests(Request $request, LeaveRequestWorkflowLinks $links): AnonymousResourceCollection
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'target_date' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $requests = CompensatoryLeaveRequest::query()
            ->with('user', 'approver', 'days')
            ->where('user_id', $request->user()->id)
            ->when(isset($data['target_date']), fn ($query) => $query->whereHas('days', fn ($days) => $days->whereDate('work_date', $data['target_date'])))
            ->orderByDesc('target_date')
            ->orderByDesc('id')
            ->paginate(20);
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, $requests);

        return CompensatoryLeaveRequestResource::collection($requests);
    }

    #[OA\Get(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}',
        operationId: 'compensatoryLeave.requests.show',
        summary: '自分の代休申請を1件取得する',
        description: '本人の代休申請だけを返す。他人の申請・存在しないIDは404(存在を知らせない)。取消の申請がある場合は応答の cancellation に含む。承認者の閲覧は GET /workflow-requests/{id} を使う。',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 404, description: 'Not found(他人の申請を含む)')],
    )]
    public function showRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, LeaveRequestWorkflowLinks $links): CompensatoryLeaveRequestResource
    {
        // 本人の申請だけを返す(他人の申請は存在を知らせないため404)。
        abort_unless($compensatoryLeaveRequest->user_id === $request->user()->id, 404);

        $compensatoryLeaveRequest->load('user', 'approver', 'days');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return new CompensatoryLeaveRequestResource($compensatoryLeaveRequest);
    }

    #[OA\Get(
        path: '/compensatory-leave/requests/to-approve',
        operationId: 'compensatoryLeave.requests.toApprove',
        summary: '承認待ち代休申請一覧を取得する',
        tags: ['代休'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function requestsToApprove(Request $request, LeaveRequestWorkflowLinks $links): AnonymousResourceCollection
    {
        $requests = CompensatoryLeaveRequest::query()
            ->with('user', 'approver', 'days')
            ->where('approver_user_id', $request->user()->id)
            ->where('status', CompensatoryLeaveRequestStatus::SUBMITTED)
            ->orderBy('target_date')
            ->get();
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, $requests);

        return CompensatoryLeaveRequestResource::collection($requests);
    }

    #[OA\Post(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}/approve',
        operationId: 'compensatoryLeave.requests.approve',
        summary: '代休申請を承認する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function approveRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): CompensatoryLeaveRequestResource
    {
        // UC-P004相当: 承認はworkflow_requestを経由する。対応するworkflow_requestを対応表から見つけ、
        // ApproveWorkflowRequestを発行する。
        $commandBus->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $this->linkedWorkflowRequestId(
                $links,
                $compensatoryLeaveRequest,
                '対応する申請が見つからないため承認できません。',
            ),
            approvedByUserId: $request->user()->id,
        ));

        $compensatoryLeaveRequest = $compensatoryLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return new CompensatoryLeaveRequestResource($compensatoryLeaveRequest);
    }

    #[OA\Post(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}/return',
        operationId: 'compensatoryLeave.requests.return',
        summary: '代休申請を差し戻す',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['comment'], properties: [new OA\Property(property: 'comment', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function returnRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): CompensatoryLeaveRequestResource
    {
        $data = $request->validate(['comment' => ['required', 'string']]);

        // UC-P004相当 手順2: 差戻しはworkflow_requestを経由する。対応するworkflow_requestを対応表から見つけ、
        // ReturnWorkflowRequestを発行する。
        $commandBus->dispatch(new ReturnWorkflowRequest(
            workflowRequestId: $this->linkedWorkflowRequestId(
                $links,
                $compensatoryLeaveRequest,
                '対応する申請が見つからないため差し戻せません。',
            ),
            returnedByUserId: $request->user()->id,
            comment: $data['comment'],
        ));

        $compensatoryLeaveRequest = $compensatoryLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return new CompensatoryLeaveRequestResource($compensatoryLeaveRequest);
    }

    #[OA\Post(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}/cancel',
        operationId: 'compensatoryLeave.requests.cancel',
        summary: '代休申請を取り消す',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function cancelRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): CompensatoryLeaveRequestResource
    {
        $commandBus->dispatch(new CancelCompensatoryLeaveRequest($compensatoryLeaveRequest->id, $request->user()->id));

        $compensatoryLeaveRequest = $compensatoryLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return new CompensatoryLeaveRequestResource($compensatoryLeaveRequest);
    }

    /**
     * 承認済みの代休の取消を申請する(承認が必要な設定)。`DraftWorkflowRequest`を1つdispatchするだけで、承認の要否は読まない
     * (取消の申請のワークフローの下書きを代休の文脈のReactorが受けて取消の申請を開始し、提出する)。
     * 承認不要の設定では下書きのHandlerが422で拒否する(直接の取消 POST /compensatory-leave/requests/{id}/cancel を使う)。
     * 承認済みでない・他人の・取消の申請中・締められた日を含む代休申請は422。
     */
    #[OA\Post(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}/cancellation-requests',
        operationId: 'compensatoryLeave.requests.cancellationRequests.store',
        summary: '承認済みの代休の取消を申請する(承認が必要な設定。承認者を指定する)',
        description: '承認が必要な設定のときに使う。承認不要の設定では422(承認が不要な休暇は直接取り消せます)になるため、POST /compensatory-leave/requests/{id}/cancel を使う。取消は申請の単位(期間全体)。承認で代休が取り消され、差戻し・取下げ(POST /workflow-requests/{id}/cancel)では承認済みのまま。応答の cancellation に取消の申請のワークフローIDと状態を含む。',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['approver_user_id'], properties: [new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeCancellationRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $request->validate([
            'approver_user_id' => ['required', 'string', 'exists:users,id'],
            'reason' => ['nullable', 'string'],
        ]);

        // 取消の申請は取消の申請のワークフロー(subject_type=compensatory_leave_cancellation。subject_idは元の代休申請のID)の下書きを起点にする。
        // 代休申請の集約への取消の申請の開始は代休の文脈のReactorが発行する(原則9・15・17)。
        $dates = $compensatoryLeaveRequest->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all();

        $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $request->user()->id,
            title: LeaveRequestDates::label($dates).' の代休の取消',
            formData: [
                'dates' => $dates,
                'leave_type' => $compensatoryLeaveRequest->leave_type,
                'requested_days' => (float) $compensatoryLeaveRequest->requested_days,
                'reason' => $data['reason'] ?? null,
            ],
            approverUserId: $data['approver_user_id'],
            subjectType: WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_CANCELLATION,
            subjectId: $compensatoryLeaveRequest->id,
        ));

        $compensatoryLeaveRequest = $compensatoryLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return (new CompensatoryLeaveRequestResource($compensatoryLeaveRequest))->response()->setStatusCode(201);
    }

    /**
     * 管理者が対象社員の代休申請を取り消す(自分の申請のみ取消可能な`cancelRequest`とは別に、
     * 管理者は他者の承認済み申請も取り消せる。cancelledByUserIdは申請者本人ではなく操作者
     * (管理者)のIDを渡す)。
     */
    #[OA\Post(
        path: '/compensatory-leave/requests/{compensatoryLeaveRequest}/admin-cancel',
        operationId: 'compensatoryLeave.requests.adminCancel',
        summary: '管理者が社員の代休申請を取り消す',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'compensatoryLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function adminCancelRequest(Request $request, CompensatoryLeaveRequest $compensatoryLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): CompensatoryLeaveRequestResource
    {
        $commandBus->dispatch(new CancelCompensatoryLeaveRequest($compensatoryLeaveRequest->id, $request->user()->id, isAdminAction: true));

        $compensatoryLeaveRequest = $compensatoryLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_COMPENSATORY, [$compensatoryLeaveRequest]);

        return new CompensatoryLeaveRequestResource($compensatoryLeaveRequest);
    }

    /**
     * 管理者が対象社員の代休消化明細(compensatory_leave_usages)を確認する。取消は明細単位
     * ではできず、明細に紐づく申請を`adminCancelRequest`で取り消すことで反映される。
     */
    #[OA\Get(
        path: '/compensatory-leave/usages/user/{userId}',
        operationId: 'compensatoryLeave.usages.forUser',
        summary: '社員の代休消化明細を取得する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function usagesForUser(string $userId): AnonymousResourceCollection
    {
        $usages = CompensatoryLeaveUsage::query()
            ->with('request')
            ->where('user_id', $userId)
            ->orderByDesc('used_on')
            ->get();

        return CompensatoryLeaveUsageResource::collection($usages);
    }

    #[OA\Post(
        path: '/compensatory-leave/grants/{grant}/request-cancellation',
        operationId: 'compensatoryLeave.grants.requestCancellation',
        summary: '未使用の確定済み代休の取消を申請する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'grant', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function requestGrantCancellation(Request $request, CompensatoryLeaveGrant $grant, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string']]);

        $commandBus->dispatch(new RequestCompensatoryLeaveGrantCancellation(
            userId: $grant->user_id,
            grantId: $grant->id,
            requestedByUserId: $request->user()->id,
            reason: $data['reason'] ?? null,
        ));

        // 承認不要設定時はその場で付与が取消確定される(口座集約)。承認要の場合は
        // compensatory_leave_grant_cancellationsの申請行(pending)を返す。
        if (! SystemSetting::current()->compensatory_leave_requires_approval) {
            return (new CompensatoryLeaveGrantResource($grant->refresh()))->response();
        }

        $result = CompensatoryLeaveGrantCancellation::query()
            ->where('grant_id', $grant->id)
            ->where('requested_by_user_id', $request->user()->id)
            ->latest('id')
            ->firstOrFail();

        return response()->json([
            'id' => $result->id,
            'grant_id' => $result->grant_id,
            'status' => $result->status,
            'reason' => $result->reason,
        ]);
    }

    #[OA\Post(
        path: '/compensatory-leave/grant-cancellations/{cancellationId}/approve',
        operationId: 'compensatoryLeave.grantCancellations.approve',
        summary: '代休の取消申請を承認する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'cancellationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function approveGrantCancellation(Request $request, int $cancellationId, CommandBus $commandBus): JsonResponse
    {
        $pending = CompensatoryLeaveGrantCancellation::query()->findOrFail($cancellationId);
        $grant = CompensatoryLeaveGrant::query()->findOrFail($pending->grant_id);

        $commandBus->dispatch(new ApproveCompensatoryLeaveGrantCancellation(
            userId: $grant->user_id,
            cancellationId: $cancellationId,
            approvedByUserId: $request->user()->id,
        ));

        $cancellation = $pending->refresh();

        return response()->json([
            'id' => $cancellation->id,
            'grant_id' => $cancellation->grant_id,
            'status' => $cancellation->status,
            'approved_at' => $cancellation->approved_at?->toIso8601String(),
        ]);
    }

    /**
     * 自分の代休履歴を確認する。EventStore(stored_events)を正の記録として直接検索する
     * (付与・申請・承認・差戻し・取消のすべてを時系列で表示するため、現残高スナップショット
     * のみを返す`myGrants`とは別に用意する。paid-leave/special-leaveと同じ考え方)。
     */
    #[OA\Get(
        path: '/compensatory-leave/history/mine',
        operationId: 'compensatoryLeave.history.mine',
        summary: '自分の代休履歴を取得する',
        tags: ['代休'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function myHistory(Request $request): AnonymousResourceCollection
    {
        return $this->historyResponse($request->user()->id);
    }

    /**
     * 管理者・人事担当者が対象社員の代休履歴を確認する。他の管理者向けエンドポイント
     * (`grantsForUser`等)と同様、認可はルート側のPermissionで行う。
     */
    #[OA\Get(
        path: '/compensatory-leave/history/user/{userId}',
        operationId: 'compensatoryLeave.history.forUser',
        summary: '社員の代休履歴を取得する',
        tags: ['代休'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function historyForUser(string $userId): AnonymousResourceCollection
    {
        return $this->historyResponse($userId);
    }

    /**
     * 承認・差戻し対象のワークフローIDを対応表(leave_request_workflow_links)から特定する。
     * workflow_requestsは読まない(原則15。休暇申請文脈の対応表だけで申請を特定する)。
     * 見つからない場合に黙って何もしないと、状態が変わらないまま200を返してしまうため
     * DomainRuleExceptionを投げる。
     */
    private function linkedWorkflowRequestId(LeaveRequestWorkflowLinks $links, CompensatoryLeaveRequest $compensatoryLeaveRequest, string $message): string
    {
        $workflowRequestId = $links->workflowRequestIdFor(LeaveRequestWorkflowLink::KIND_COMPENSATORY, $compensatoryLeaveRequest->id);

        if ($workflowRequestId === null) {
            throw new DomainRuleException($message);
        }

        return $workflowRequestId;
    }

    /**
     * `compensatory_leave_grant`/`compensatory_leave_request`それぞれの集約に属するイベントを
     * 時系列で返す(LeaveHistoryQuery参照。有給・特別休暇で共通の読み取り専用Query)。
     */
    private function historyResponse(string $userId): AnonymousResourceCollection
    {
        $events = LeaveHistoryQuery::eventsForUser(
            userId: $userId,
            grantModelClass: CompensatoryLeaveGrant::class,
            requestModelClass: CompensatoryLeaveRequest::class,
            // 付与・消化記録は利用者単位の代休口座の集約のイベント(集約IDは利用者から派生)に記録される。
            additionalAggregateIds: [CompensatoryLeaveAccountAggregate::streamIdFor($userId)],
        );

        return StoredEventResource::collection($events);
    }
}
