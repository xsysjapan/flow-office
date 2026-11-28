<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Leave\Support\LeaveRequestDates;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\EventSourcing\ManualGrantId;
use App\Domain\Leave\Support\LeaveHistoryQuery;
use App\Domain\LeaveRequestLink\LeaveRequestWorkflowLinks;
use App\Domain\PaidLeave\Commands\CancelPaidLeaveRequest;
use App\Domain\PaidLeave\Commands\RequestPaidLeave;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Commands\ChangePaidLeaveGrantAmount;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeaveToUsers;
use App\Domain\PaidLeaveAccount\Commands\RevokePaidLeaveGrant;
use App\Domain\UserManagement\Services\GroupMemberExpander;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\ReturnWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaidLeaveGrantResource;
use App\Http\Resources\PaidLeaveGrantRuleResource;
use App\Http\Resources\PaidLeaveGrantRuleTargetUserResource;
use App\Http\Resources\PaidLeaveRequestResource;
use App\Http\Resources\PaidLeaveUsageResource;
use App\Http\Resources\StoredEventResource;
use App\Jobs\ReapplyPaidLeaveSchedulePolicyJob;
use App\Models\EmployeeCalendarEntry;
use App\Models\LeaveRequestWorkflowLink;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\PaidLeaveGrantStatus;
use App\Models\PaidLeaveProportionalGrantPolicy;
use App\Models\PaidLeaveRequest;
use App\Models\PaidLeaveRequestStatus;
use App\Models\PaidLeaveType;
use App\Models\PaidLeaveUsage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * 有給残数管理・申請・承認 (docs/09-usecases-paid-leave.md UC-P001〜UC-P004, docs/21-mvp-scope.md)。
 * 継続勤務期間・出勤率に基づく自動付与バッチ、消滅警告、年5日取得義務警告は後続フェーズで実装する。
 */
#[OA\Tag(name: '有給休暇', description: '有給付与・申請・承認')]
class PaidLeaveController extends Controller
{
    #[OA\Get(
        path: '/paid-leave/grant-rules',
        operationId: 'paidLeave.grantRules.index',
        summary: '有給付与ルール一覧を取得する',
        tags: ['有給休暇'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function indexRules(): AnonymousResourceCollection
    {
        return PaidLeaveGrantRuleResource::collection(
            PaidLeaveGrantRule::query()->with('steps')->orderBy('name')->get()
        );
    }

    #[OA\Post(
        path: '/paid-leave/grant-rules',
        operationId: 'paidLeave.grantRules.store',
        summary: '有給付与ルールを作成する',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'work_style_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'min_attendance_rate', type: 'integer'), new OA\Property(property: 'first_grant_after_months', type: 'integer'), new OA\Property(property: 'grant_cycle_months', type: 'integer'), new OA\Property(property: 'grant_cycle_type', type: 'string', enum: ['mass_grant_month', 'anniversary'], description: '付与方式。省略時(作成)は年度はじめに一斉付与(mass_grant_month)'), new OA\Property(property: 'is_active', type: 'boolean'), new OA\Property(property: 'steps', type: 'array', description: '付与日数の表。grant_category(normal/proportional_4〜1。省略時normal)ごとに継続勤務月数→付与日数', items: new OA\Items(type: 'object'))])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'work_style_id' => ['nullable', 'string', 'exists:work_styles,id'],
            'min_attendance_rate' => ['integer', 'between:0,100'],
            'first_grant_after_months' => ['integer', 'min:0'],
            'grant_cycle_months' => ['integer', 'min:1'],
            'grant_cycle_type' => ['string', 'in:anniversary,mass_grant_month'],
            'is_active' => ['boolean'],
            'steps' => ['array'],
            'steps.*.grant_category' => ['nullable', 'string', Rule::in(PaidLeaveGrantRuleStep::CATEGORIES)],
            'steps.*.continuous_service_months' => ['required', 'integer', 'min:0'],
            'steps.*.grant_days' => ['required', 'integer', 'min:0'],
        ]);

        $data['steps'] = $this->normalizeSteps($data['steps'] ?? []);

        // 付与方式の初期値は「年度はじめに一斉付与」(一斉付与日は既定の会社カレンダーの年度開始日)。
        $data['grant_cycle_type'] = $data['grant_cycle_type'] ?? PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH;

        $this->validateStepsAgainstStatutoryMinimum($data['steps']);

        $rule = PaidLeaveGrantRule::query()->create(Arr::except($data, ['steps']));

        foreach ($data['steps'] as $step) {
            $rule->steps()->create($step);
        }

        ReapplyPaidLeaveSchedulePolicyJob::dispatch("付与ルール「{$rule->name}」の作成");

        return (new PaidLeaveGrantRuleResource($rule->load('steps')))->response()->setStatusCode(201);
    }

    /**
     * 有給付与ルールの内容を編集する(spec.md 論点15-1「編集」。`is_active`単独の
     * 切替=「無効化」とは意味的に区別するが、本エンドポイントでも`is_active`の変更は
     * 受け付ける。ステップの法定最低日数チェックは`storeRule`と同じ)。
     */
    #[OA\Put(
        path: '/paid-leave/grant-rules/{rule}',
        operationId: 'paidLeave.grantRules.update',
        summary: '有給付与ルールを編集する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'work_style_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'min_attendance_rate', type: 'integer'), new OA\Property(property: 'first_grant_after_months', type: 'integer'), new OA\Property(property: 'grant_cycle_months', type: 'integer'), new OA\Property(property: 'grant_cycle_type', type: 'string', enum: ['mass_grant_month', 'anniversary'], description: '付与方式。省略時(作成)は年度はじめに一斉付与(mass_grant_month)'), new OA\Property(property: 'is_active', type: 'boolean'), new OA\Property(property: 'steps', type: 'array', description: '付与日数の表。grant_category(normal/proportional_4〜1。省略時normal)ごとに継続勤務月数→付与日数', items: new OA\Items(type: 'object'))])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function updateRule(Request $request, PaidLeaveGrantRule $rule): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'work_style_id' => ['nullable', 'string', 'exists:work_styles,id'],
            'min_attendance_rate' => ['integer', 'between:0,100'],
            'first_grant_after_months' => ['integer', 'min:0'],
            'grant_cycle_months' => ['integer', 'min:1'],
            'grant_cycle_type' => ['string', 'in:anniversary,mass_grant_month'],
            'is_active' => ['boolean'],
            'steps' => ['array'],
            'steps.*.grant_category' => ['nullable', 'string', Rule::in(PaidLeaveGrantRuleStep::CATEGORIES)],
            'steps.*.continuous_service_months' => ['required', 'integer', 'min:0'],
            'steps.*.grant_days' => ['required', 'integer', 'min:0'],
        ]);

        $data['steps'] = $this->normalizeSteps($data['steps'] ?? []);

        // grant_cycle_typeはリクエストに含まれている場合のみ更新する(未送信時は既存値を保持するpartial update)。
        $this->validateStepsAgainstStatutoryMinimum($data['steps']);

        $rule->update(Arr::except($data, ['steps']));

        // stepsは全置換とする(1つ1つの継続勤務月数ステップに独立したIDを持たせて
        // 部分更新するUIは想定しておらず、ルール編集フォーム全体を都度送信する前提のため)。
        $rule->steps()->delete();
        foreach ($data['steps'] as $step) {
            $rule->steps()->create($step);
        }

        ReapplyPaidLeaveSchedulePolicyJob::dispatch("付与ルール「{$rule->name}」の編集");

        return response()->json((new PaidLeaveGrantRuleResource($rule->load('steps')))->toArray($request));
    }

    /**
     * spec.md 論点15-1「削除」。同条は「無効化(is_active=false)ではなく削除」を
     * 明示的に別導線として要求しつつ、CLAUDE.md原則2(Projectionは再生成可能な派生データ)・
     * 監査可能性への配慮から、物理削除は既に無効化済み(is_active=false)のルールに限って
     * 許可する(実装時の判断。詳細はPhase D実装結果として変更セットに追記する)。
     * 稼働中(is_active=true)のルールをいきなり物理削除すると、そのルールを参照して
     * 生成済みのScheduleエントリ・Grantの説明責任(なぜその日数だったか)を辿る手掛かりが
     * 急に失われるため、「無効化してから削除」の2段階操作を強制する。
     */
    #[OA\Delete(
        path: '/paid-leave/grant-rules/{rule}',
        operationId: 'paidLeave.grantRules.destroy',
        summary: '無効化済みの有給付与ルールを削除する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 204, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function destroyRule(PaidLeaveGrantRule $rule): JsonResponse
    {
        if ($rule->is_active) {
            throw new DomainRuleException('有効な付与ルールは削除できません。先に無効化してください。');
        }

        $rule->steps()->delete();
        $rule->delete();

        return response()->json(null, 204);
    }

    /**
     * frontend/PaidLeavePolicyPage向け: 法定通常付与表・比例付与表を読み取り専用マトリクスとして
     * 返す(spec.md 論点14(3)・15-2「比例付与のトグルは置かず、法定Policyの自動適用を
     * 参考情報として表示する」)。各表の最新有効versionのみを返す(過去versionは
     * 既存Schedule/Assessmentの根拠としてDB上に残るが、画面表示は最新版で十分)。
     */
    #[OA\Get(
        path: '/paid-leave/grant-policies',
        operationId: 'paidLeave.grantPolicies.index',
        summary: '法定通常付与表・比例付与表(最新version)を取得する',
        tags: ['有給休暇'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden')],
    )]
    public function indexGrantPolicies(): JsonResponse
    {
        $normalVersion = PaidLeaveGrantPolicy::latestVersion() ?? 'v1';
        $proportionalVersion = PaidLeaveProportionalGrantPolicy::latestVersion() ?? 'v1';

        $normal = PaidLeaveGrantPolicy::query()
            ->where('version', $normalVersion)
            ->where('is_active', true)
            ->orderBy('continuous_service_months')
            ->get(['continuous_service_months', 'grant_days']);

        $proportional = PaidLeaveProportionalGrantPolicy::query()
            ->where('version', $proportionalVersion)
            ->where('is_active', true)
            ->orderBy('weekly_scheduled_days_category')
            ->orderBy('continuous_service_months')
            ->get(['weekly_scheduled_days_category', 'continuous_service_months', 'grant_days']);

        return response()->json([
            'data' => [
                'version' => $normalVersion,
                'normal' => $normal,
                'proportional_version' => $proportionalVersion,
                'proportional' => $proportional,
            ],
        ]);
    }

    /**
     * `version`列(文字列)の次バージョンを採番する。既存versionが`v<数値>`形式であれば
     * その最大値+1を、そうでなければ現在のversion数+1を採用する(spec.md Feature 5。
     * `latestVersion()`同様、単純な数値インクリメント列を持たないためここで解決する)。
     */
    private function nextGrantPolicyVersion(string $modelClass): string
    {
        $versions = $modelClass::query()->distinct()->pluck('version');

        $maxNumber = 0;
        foreach ($versions as $version) {
            if (preg_match('/^v(\d+)$/', (string) $version, $matches) === 1) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        if ($maxNumber > 0) {
            return 'v'.($maxNumber + 1);
        }

        return 'v'.($versions->count() + 1);
    }

    /**
     * 法定通常付与表(`paid_leave_grant_policies`)の新バージョンを作成する
     * (docs/changesets/20260914-port-to-pr112/spec.md Feature 5)。法務判断が必要な値
     * (CLAUDE.md原則8)のため、既存versionは一切変更せず新versionとして追記する。
     */
    #[OA\Post(
        path: '/paid-leave/grant-policies',
        operationId: 'paidLeave.grantPolicies.store',
        summary: '法定通常付与表の新バージョンを作成する',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['rows'], properties: [new OA\Property(property: 'rows', type: 'array', items: new OA\Items(type: 'object'))])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeGrantPolicy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.continuous_service_months' => ['required', 'integer', 'min:0'],
            'rows.*.grant_days' => ['required', 'numeric', 'min:0'],
        ]);

        $months = array_map(fn (array $row) => $row['continuous_service_months'], $data['rows']);
        if (count($months) !== count(array_unique($months))) {
            throw ValidationException::withMessages([
                'rows' => ['continuous_service_monthsは重複できません。'],
            ]);
        }

        $version = DB::transaction(function () use ($data) {
            $version = $this->nextGrantPolicyVersion(PaidLeaveGrantPolicy::class);

            foreach ($data['rows'] as $row) {
                PaidLeaveGrantPolicy::query()->create([
                    'version' => $version,
                    'continuous_service_months' => $row['continuous_service_months'],
                    'grant_days' => $row['grant_days'],
                    'effective_from' => now()->toDateString(),
                    'is_active' => true,
                ]);
            }

            return $version;
        });

        ReapplyPaidLeaveSchedulePolicyJob::dispatch("法定通常付与表({$version})の作成");

        $rows = PaidLeaveGrantPolicy::query()
            ->where('version', $version)
            ->orderBy('continuous_service_months')
            ->get(['continuous_service_months', 'grant_days']);

        return response()->json(['data' => ['version' => $version, 'normal' => $rows]], 201);
    }

    /**
     * 法定比例付与表(`paid_leave_proportional_grant_policies`)の新バージョンを作成する。
     * `weekly_scheduled_days_category`はこの表が実際に管理する区分キー('1'〜'4'週日数)
     * であり、既存モデル・GETレスポンスと同じ形式で受け取る。
     */
    #[OA\Post(
        path: '/paid-leave/proportional-grant-policies',
        operationId: 'paidLeave.proportionalGrantPolicies.store',
        summary: '法定比例付与表の新バージョンを作成する',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['rows'], properties: [new OA\Property(property: 'rows', type: 'array', items: new OA\Items(type: 'object'))])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeProportionalGrantPolicy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.weekly_scheduled_days_category' => ['required', 'string', 'in:1,2,3,4'],
            'rows.*.continuous_service_months' => ['required', 'integer', 'min:0'],
            'rows.*.grant_days' => ['required', 'numeric', 'min:0'],
        ]);

        $keys = array_map(
            fn (array $row) => $row['weekly_scheduled_days_category'].'-'.$row['continuous_service_months'],
            $data['rows'],
        );
        if (count($keys) !== count(array_unique($keys))) {
            throw ValidationException::withMessages([
                'rows' => ['weekly_scheduled_days_categoryとcontinuous_service_monthsの組み合わせは重複できません。'],
            ]);
        }

        $version = DB::transaction(function () use ($data) {
            $version = $this->nextGrantPolicyVersion(PaidLeaveProportionalGrantPolicy::class);

            foreach ($data['rows'] as $row) {
                PaidLeaveProportionalGrantPolicy::query()->create([
                    'version' => $version,
                    'weekly_scheduled_days_category' => $row['weekly_scheduled_days_category'],
                    'continuous_service_months' => $row['continuous_service_months'],
                    'grant_days' => $row['grant_days'],
                    'effective_from' => now()->toDateString(),
                    'is_active' => true,
                ]);
            }

            return $version;
        });

        ReapplyPaidLeaveSchedulePolicyJob::dispatch("法定比例付与表({$version})の作成");

        $rows = PaidLeaveProportionalGrantPolicy::query()
            ->where('version', $version)
            ->orderBy('weekly_scheduled_days_category')
            ->orderBy('continuous_service_months')
            ->get(['weekly_scheduled_days_category', 'continuous_service_months', 'grant_days']);

        return response()->json(['data' => ['version' => $version, 'proportional' => $rows]], 201);
    }

    /**
     * ある有給付与ルールが現在対象としている社員の一覧(対象社員ごとの自動付与ON/OFF状態付き)を
     * 取得する。付与済み日数等の計算は行わない一覧表示専用の軽量エンドポイント
     * (docs/changesets/20260904-paid-leave-auto-grant-per-user-toggle/spec.md 論点4・5)。
     * 対象条件(work_style_id一致・hire_date設定済み)は
     * 有給付与ルールが対象とする社員の判定と同じ考え方だが、
     * タイムゾーン・利用開始日の到来判定は行わない(日次バッチの適格性判定ではなく、
     * 「このルールが現在どの社員を対象にしているか」の静的な一覧のため)。
     */
    #[OA\Get(
        path: '/paid-leave/grant-rules/{rule}/target-users',
        operationId: 'paidLeave.grantRules.targetUsers',
        summary: '有給付与ルールの対象社員一覧を取得する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function targetUsers(Request $request, PaidLeaveGrantRule $rule): JsonResponse
    {
        $query = User::query()->whereNotNull('hire_date');

        if ($rule->work_style_id !== null) {
            $userIds = EmployeeCalendarEntry::query()
                ->where('work_style_id', $rule->work_style_id)
                ->whereDate('work_date', Carbon::now()->toDateString())
                ->pluck('user_id');
            $query->whereIn('id', $userIds);
        }

        $workStyleName = $rule->work_style_id !== null ? $rule->workStyle?->name : null;

        // AppServiceProviderでJsonResource::withoutWrapping()しているため、他のエンドポイント
        // と同じくトップレベルを"data"でラップしない。1件ずつPaidLeaveGrantRuleTargetUserResource
        // で整形した配列をそのままトップレベルとして返す。
        $data = $query->orderBy('name')->get()
            ->map(fn (User $user) => (new PaidLeaveGrantRuleTargetUserResource($user, $workStyleName))->resolve($request))
            ->all();

        return response()->json($data);
    }

    /**
     * 有給残数を確認する (UC-A007 有給残数表示の元データ)。
     */
    #[OA\Get(
        path: '/paid-leave/grants/mine',
        operationId: 'paidLeave.grants.mine',
        summary: '自分の有給残数を取得する(取り消した付与・残りの無い付与は含めない)',
        description: '本人の有効な(status=active)で残日数のある有給付与を返す。管理者により取り消された付与(status=revoked)は含めない。取消の記録は有給履歴で確認する。',
        tags: ['有給休暇'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function myGrants(Request $request): AnonymousResourceCollection
    {
        $grants = PaidLeaveGrant::query()
            ->where('user_id', $request->user()->id)
            ->where('status', PaidLeaveGrantStatus::ACTIVE)
            ->where('remaining_days', '>', 0)
            ->orderBy('expires_on')
            ->get();

        return PaidLeaveGrantResource::collection($grants);
    }

    #[OA\Get(
        path: '/paid-leave/grants/user/{userId}',
        operationId: 'paidLeave.grants.forUser',
        summary: '社員の有給残数を取得する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function grantsForUser(string $userId): AnonymousResourceCollection
    {
        $grants = PaidLeaveGrant::query()
            ->where('user_id', $userId)
            ->orderBy('expires_on')
            ->get();

        // 画面の「最新の付与」(変更・取消できる付与)は集約の判定と同じにする(付与日が同じ付与でも1件だけ)。
        $latestGrantId = PaidLeaveAccountAggregate::retrieve(PaidLeaveAccountAggregate::streamIdFor($userId))->latestActiveGrantId();
        foreach ($grants as $grant) {
            $grant->setAttribute('is_latest', $latestGrantId !== null && (string) $grant->id === $latestGrantId);
        }

        return PaidLeaveGrantResource::collection($grants);
    }

    /**
     * UC-P002: 有給を付与する(人事担当者による手動実行)。
     */
    #[OA\Post(
        path: '/paid-leave/grants',
        operationId: 'paidLeave.grants.store',
        summary: '有給を手動付与する',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['user_id', 'granted_on', 'expires_on', 'granted_days'], properties: [new OA\Property(property: 'user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'granted_on', type: 'string', format: 'date'), new OA\Property(property: 'expires_on', type: 'string', format: 'date'), new OA\Property(property: 'granted_days', type: 'number'), new OA\Property(property: 'grant_reason', type: 'string', nullable: true), new OA\Property(property: 'request_id', type: 'string', format: 'uuid', nullable: true, description: '再送を二重付与にしないための識別子(付与IDを request_id と user_id から決める)')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function grant(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'exists:users,id'],
            'granted_on' => ['required', 'date'],
            'expires_on' => ['required', 'date', 'after:granted_on'],
            'granted_days' => ['required', 'numeric', 'min:0.5'],
            'grant_reason' => ['nullable', 'string'],
            'request_id' => ['nullable', 'uuid'],
        ]);

        // request_idがあれば付与IDを request_id と利用者IDから決め、同じ request_id の再送は何もせず成功にする。
        $requestId = $data['request_id'] ?? null;

        $grantId = $commandBus->dispatch(new GrantPaidLeave(
            userId: $data['user_id'],
            grantedOn: $data['granted_on'],
            expiresOn: $data['expires_on'],
            grantedDays: (float) $data['granted_days'],
            grantReason: $data['grant_reason'] ?? null,
            grantId: $requestId !== null ? ManualGrantId::for('paid_leave', $requestId, $data['user_id']) : null,
            idempotent: $requestId !== null,
        ));

        $grant = PaidLeaveGrant::query()->findOrFail($grantId);

        return (new PaidLeaveGrantResource($grant))->response()->setStatusCode(201);
    }

    /**
     * 有給を複数の利用者へ手動付与する(1つのCommand。全部か無しか: 1人でも付与できなければ何も記録せず、
     * 422(code: bulk_operation_rejected)で失敗した利用者と理由を返す)。対象は`user_ids`か`group_id`(実行した時点の
     * 直接の所属のメンバー。退職者を除く。`group.view`を要する)。同じ`request_id`の再送は二重にならず成功する。
     */
    #[OA\Post(
        path: '/paid-leave/grants/bulk',
        operationId: 'paidLeave.grants.bulkStore',
        summary: '有給を複数の利用者へ手動付与する(全部か無しか)',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request_id', 'granted_on', 'expires_on', 'granted_days'], properties: [new OA\Property(property: 'request_id', type: 'string', format: 'uuid'), new OA\Property(property: 'user_ids', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')), new OA\Property(property: 'group_id', type: 'string', format: 'uuid'), new OA\Property(property: 'granted_on', type: 'string', format: 'date'), new OA\Property(property: 'expires_on', type: 'string', format: 'date'), new OA\Property(property: 'granted_days', type: 'number'), new OA\Property(property: 'grant_reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response(全員に付与)'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error/付与できない利用者がいる(何も記録しない。code: bulk_operation_rejected)')],
    )]
    public function bulkGrant(Request $request, CommandBus $commandBus, GroupMemberExpander $groupMembers): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'user_ids' => ['required_without:group_id', 'prohibits:group_id', 'array', 'min:1', 'max:500'],
            'user_ids.*' => ['string', 'distinct', 'exists:users,id'],
            'group_id' => ['required_without:user_ids', 'string', 'exists:groups,id'],
            'granted_on' => ['required', 'date'],
            'expires_on' => ['required', 'date', 'after:granted_on'],
            'granted_days' => ['required', 'numeric', 'min:0.5'],
            'grant_reason' => ['nullable', 'string'],
        ]);

        $labels = $groupMembers->resolveTargets($request->user(), $data['group_id'] ?? null, $data['user_ids'] ?? null, 500);

        $commandBus->dispatch(new GrantPaidLeaveToUsers(
            requestId: $data['request_id'],
            userIds: array_keys($labels),
            grantedOn: $data['granted_on'],
            expiresOn: $data['expires_on'],
            grantedDays: (float) $data['granted_days'],
            grantReason: $data['grant_reason'] ?? null,
            userLabels: $labels,
        ));

        return response()->json([
            'data' => array_map(fn (string $userId) => ['user_id' => $userId, 'user_name' => $labels[$userId]], array_keys($labels)),
        ]);
    }

    /**
     * 管理者が有給付与の付与日数を変更する。最新の非取消付与のみ変更でき、充当済みの日数を下回る減額はできない
     * (どちらも集約がDomainRuleExceptionを投げて422)。増やすと未充当の消化が充当される。日数が同じならイベントを記録しない。
     */
    #[OA\Put(
        path: '/paid-leave/grants/{grant}/granted-days',
        operationId: 'paidLeave.grants.changeGrantedDays',
        summary: '有給付与の付与日数を変更する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'grant', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['granted_days'], properties: [new OA\Property(property: 'granted_days', type: 'number'), new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function changeGrantedDays(Request $request, PaidLeaveGrant $grant, CommandBus $commandBus): PaidLeaveGrantResource
    {
        $data = $request->validate([
            'granted_days' => ['required', 'numeric', 'min:0.5'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $commandBus->dispatch(new ChangePaidLeaveGrantAmount(
            userId: (string) $grant->user_id,
            grantId: (string) $grant->id,
            newGrantedDays: (float) $data['granted_days'],
            reason: $data['reason'] ?? null,
            changedByUserId: $request->user()->id,
        ));

        return new PaidLeaveGrantResource($grant->refresh());
    }

    /**
     * 管理者が発行済みの有給付与を取り消す。最新の非取消付与のみ取り消せる(それ以外はDomainRuleExceptionで422)。
     * 消化済みの分は充当を解除して他の付与へ付け替え、足りない分は未充当になる。
     */
    #[OA\Post(
        path: '/paid-leave/grants/{grant}/revoke',
        operationId: 'paidLeave.grants.revoke',
        summary: '有給付与を取り消す',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'grant', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function revoke(Request $request, PaidLeaveGrant $grant, CommandBus $commandBus): PaidLeaveGrantResource
    {
        $data = $request->validate(['reason' => ['nullable', 'string']]);

        $commandBus->dispatch(new RevokePaidLeaveGrant(
            userId: $grant->user_id,
            grantId: $grant->id,
            revokedByUserId: $request->user()->id,
            reason: $data['reason'] ?? null,
        ));

        return new PaidLeaveGrantResource($grant->refresh());
    }

    /**
     * UC-P003: 有給を申請する(承認不要の申請)。`Request{X}`を1つdispatchするだけで、承認の要否は読まない。
     * 承認が必要な設定ではHandlerが422で拒否する(承認が必要な申請は POST /paid-leave/requests/workflow)。
     * 承認不要の設定では、Handlerが申請と承認(承認者なし)を記録して消化まで確定させる。
     */
    #[OA\Post(
        path: '/paid-leave/requests',
        operationId: 'paidLeave.requests.store',
        summary: '有給を申請する(承認不要の設定)',
        description: '承認不要の設定(公開設定のpaid_leave_requires_approval=false)のときに使う。承認が必要な設定では422(承認が必要です)になるため、POST /paid-leave/requests/workflow を使う。',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['leave_type'], properties: [new OA\Property(property: 'dates', type: 'array', items: new OA\Items(type: 'string', format: 'date'), description: '申請する日(Y-m-d、1日以上。2日以上は全日のみ。勤務予定日でない日・重複した日は422。1つでも拒否されると全体が申請されない)'), new OA\Property(property: 'target_date', type: 'string', format: 'date', description: '互換用(1日)。datesがあればdatesを使う'), new OA\Property(property: 'leave_type', type: 'string'), new OA\Property(property: 'hours', type: 'number', nullable: true), new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'reason', type: 'string', nullable: true), new OA\Property(property: 'request_group_id', type: 'string', format: 'uuid', nullable: true, description: '無視される(互換のために受け付ける。期間・複数日はdatesで1つの申請にする)')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeRequest(Request $request, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $this->validateStoreRequest($request, approverRequired: false);

        $paidLeaveRequest = $commandBus->dispatch(new RequestPaidLeave(
            userId: $request->user()->id,
            dates: LeaveRequestDates::fromInput($data),
            leaveType: $data['leave_type'],
            hours: $data['hours'] ?? null,
            approverUserId: $data['approver_user_id'] ?? null,
            reason: $data['reason'] ?? null,
            workflowRequestId: null,
            requestId: (string) Str::uuid(),
        ));

        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return (new PaidLeaveRequestResource($paidLeaveRequest->load('user', 'approver')))->response()->setStatusCode(201);
    }

    /**
     * UC-P003: 有給を申請する(承認が必要な申請)。`DraftWorkflowRequest`を1つdispatchするだけで、承認の要否は読まない。
     * 承認不要の設定ではワークフローの下書きのHandlerが422で拒否する(POST /paid-leave/requests を使う)。
     */
    #[OA\Post(
        path: '/paid-leave/requests/workflow',
        operationId: 'paidLeave.requests.storeWorkflow',
        summary: '有給を申請する(承認が必要な設定。承認者を指定してワークフローを作る)',
        description: '承認が必要な設定(公開設定のpaid_leave_requires_approval=true)のときに使う。承認不要の設定では422(承認が不要です)になるため、POST /paid-leave/requests を使う。',
        tags: ['有給休暇'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['leave_type', 'approver_user_id'], properties: [new OA\Property(property: 'dates', type: 'array', items: new OA\Items(type: 'string', format: 'date'), description: '申請する日(Y-m-d、1日以上。2日以上は全日のみ。勤務予定日でない日・重複した日は422。1つでも拒否されると全体が申請されない)'), new OA\Property(property: 'target_date', type: 'string', format: 'date', description: '互換用(1日)。datesがあればdatesを使う'), new OA\Property(property: 'leave_type', type: 'string'), new OA\Property(property: 'hours', type: 'number', nullable: true), new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'reason', type: 'string', nullable: true), new OA\Property(property: 'request_group_id', type: 'string', format: 'uuid', nullable: true, description: '無視される(互換のために受け付ける。期間・複数日はdatesで1つの申請にする)'), new OA\Property(property: 'resubmission_of', type: 'string', format: 'uuid', nullable: true, description: '「申請し直す」の元の(差戻しされた)申請のワークフローID')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeWorkflowRequest(Request $request, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $this->validateStoreRequest($request, approverRequired: true);

        // UC-P003: 有給申請はworkflow_requestの下書き作成を起点にする。PaidLeaveRequest集約への
        // RequestPaidLeaveはPaidLeaveRequestOnWorkflowRequestReactorが発行する
        // (ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
        // PaidLeaveRequestのIDはここで採番してsubjectIdとして渡す。Handler側から
        // workflow_requests.subject_idを直接書き換えるとProjectionの再生成で失われるため
        // (ルートCLAUDE.md「Projectionは再生成可能な派生データ」)。
        $requestId = (string) Str::uuid();
        $dates = LeaveRequestDates::fromInput($data);
        sort($dates);

        $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $request->user()->id,
            title: LeaveRequestDates::label($dates).' の有給申請',
            formData: [
                'dates' => $dates,
                'target_date' => $dates[0],
                'leave_type' => $data['leave_type'],
                'hours' => $data['hours'] ?? null,
                'reason' => $data['reason'] ?? null,
            ],
            approverUserId: $data['approver_user_id'],
            subjectType: WorkflowRequestNotificationContent::PAID_LEAVE_REQUEST,
            subjectId: $requestId,
            resubmissionOf: $data['resubmission_of'] ?? null,
        ));

        $paidLeaveRequest = PaidLeaveRequest::query()->findOrFail($requestId);
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return (new PaidLeaveRequestResource($paidLeaveRequest->load('user', 'approver')))->response()->setStatusCode(201);
    }

    /**
     * 有給申請の入力の検証(形式のみ)。承認者の指定は、承認が必要な入口でだけ必須にする(承認の要否は読まない)。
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
        path: '/paid-leave/requests/mine',
        operationId: 'paidLeave.requests.mine',
        summary: '自分の有給申請一覧を取得する(対象日の降順・20件ずつ)',
        description: '本人の有給申請を対象日(target_date。日の一覧の最初の日)の降順、同じ日はidの降順で20件ずつ返す。応答は{ data, links, meta }のページング形式。target_dateを指定するとその日を含む申請だけを返す。',
        tags: ['有給休暇'],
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

        $requests = PaidLeaveRequest::query()
            ->with('user', 'approver', 'days')
            ->where('user_id', $request->user()->id)
            ->when(isset($data['target_date']), fn ($query) => $query->whereHas('days', fn ($days) => $days->whereDate('work_date', $data['target_date'])))
            ->orderByDesc('target_date')
            ->orderByDesc('id')
            ->paginate(20);
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, $requests);

        return PaidLeaveRequestResource::collection($requests);
    }

    #[OA\Get(
        path: '/paid-leave/requests/to-approve',
        operationId: 'paidLeave.requests.toApprove',
        summary: '承認待ち有給申請一覧を取得する',
        tags: ['有給休暇'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function requestsToApprove(Request $request, LeaveRequestWorkflowLinks $links): AnonymousResourceCollection
    {
        $requests = PaidLeaveRequest::query()
            ->with('user', 'approver', 'days')
            ->where('approver_user_id', $request->user()->id)
            ->where('status', PaidLeaveRequestStatus::SUBMITTED)
            ->orderBy('target_date')
            ->get();
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, $requests);

        return PaidLeaveRequestResource::collection($requests);
    }

    /**
     * UC-P004: 有給を承認する。
     */
    #[OA\Post(
        path: '/paid-leave/requests/{paidLeaveRequest}/approve',
        operationId: 'paidLeave.requests.approve',
        summary: '有給申請を承認する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'paidLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function approveRequest(Request $request, PaidLeaveRequest $paidLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): PaidLeaveRequestResource
    {
        // UC-P004: 承認はworkflow_requestを経由する。対応するworkflow_requestを対応表から見つけ、
        // ApproveWorkflowRequestを発行する(承認後の有給申請の承認はReactorが行う)。
        $commandBus->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $this->linkedWorkflowRequestId(
                $links,
                $paidLeaveRequest,
                '対応する申請が見つからないため承認できません。',
            ),
            approvedByUserId: $request->user()->id,
        ));

        $paidLeaveRequest = $paidLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return new PaidLeaveRequestResource($paidLeaveRequest);
    }

    #[OA\Post(
        path: '/paid-leave/requests/{paidLeaveRequest}/return',
        operationId: 'paidLeave.requests.return',
        summary: '有給申請を差し戻す',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'paidLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['comment'], properties: [new OA\Property(property: 'comment', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function returnRequest(Request $request, PaidLeaveRequest $paidLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): PaidLeaveRequestResource
    {
        $data = $request->validate(['comment' => ['required', 'string']]);

        // UC-P004 手順2: 差戻しはworkflow_requestを経由する。対応するworkflow_requestを対応表から見つけ、
        // ReturnWorkflowRequestを発行する(有給申請の差戻しはReactorが行う)。
        $commandBus->dispatch(new ReturnWorkflowRequest(
            workflowRequestId: $this->linkedWorkflowRequestId(
                $links,
                $paidLeaveRequest,
                '対応する申請が見つからないため差し戻せません。',
            ),
            returnedByUserId: $request->user()->id,
            comment: $data['comment'],
        ));

        $paidLeaveRequest = $paidLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return new PaidLeaveRequestResource($paidLeaveRequest);
    }

    #[OA\Post(
        path: '/paid-leave/requests/{paidLeaveRequest}/cancel',
        operationId: 'paidLeave.requests.cancel',
        summary: '有給申請を取り消す',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'paidLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function cancelRequest(Request $request, PaidLeaveRequest $paidLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): PaidLeaveRequestResource
    {
        $commandBus->dispatch(new CancelPaidLeaveRequest($paidLeaveRequest->id, $request->user()->id));

        $paidLeaveRequest = $paidLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return new PaidLeaveRequestResource($paidLeaveRequest);
    }

    /**
     * 承認済みの有給の取消を申請する(承認が必要な設定)。`DraftWorkflowRequest`を1つdispatchするだけで、承認の要否は読まない
     * (取消の申請のワークフローの下書きを有給の文脈のReactorが受けて取消の申請を開始し、提出する)。
     * 承認不要の設定では下書きのHandlerが422で拒否する(直接の取消 POST /paid-leave/requests/{id}/cancel を使う)。
     * 承認済みでない・他人の・取消の申請中・締められた日を含む有給申請は422。
     */
    #[OA\Post(
        path: '/paid-leave/requests/{paidLeaveRequest}/cancellation-requests',
        operationId: 'paidLeave.requests.cancellationRequests.store',
        summary: '承認済みの有給の取消を申請する(承認が必要な設定。承認者を指定する)',
        description: '承認が必要な設定のときに使う。承認不要の設定では422(承認が不要な休暇は直接取り消せます)になるため、POST /paid-leave/requests/{id}/cancel を使う。取消は申請の単位(期間全体)。承認で有給が取り消され、差戻し・取下げ(POST /workflow-requests/{id}/cancel)では承認済みのまま。応答の cancellation に取消の申請のワークフローIDと状態を含む。',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'paidLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['approver_user_id'], properties: [new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'reason', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function storeCancellationRequest(Request $request, PaidLeaveRequest $paidLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): JsonResponse
    {
        $data = $request->validate([
            'approver_user_id' => ['required', 'string', 'exists:users,id'],
            'reason' => ['nullable', 'string'],
        ]);

        // 取消の申請は取消の申請のワークフロー(subject_type=paid_leave_cancellation。subject_idは元の有給申請のID)の下書きを起点にする。
        // 有給申請の集約への取消の申請の開始は有給の文脈のReactorが発行する(原則9・15・17)。
        $dates = $paidLeaveRequest->days->map(fn ($day): string => substr((string) $day->work_date, 0, 10))->values()->all();

        $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $request->user()->id,
            title: LeaveRequestDates::label($dates).' の有給の取消',
            formData: [
                'dates' => $dates,
                'leave_type' => $paidLeaveRequest->leave_type,
                'requested_days' => (float) $paidLeaveRequest->requested_days,
                'reason' => $data['reason'] ?? null,
            ],
            approverUserId: $data['approver_user_id'],
            subjectType: WorkflowRequestNotificationContent::PAID_LEAVE_CANCELLATION,
            subjectId: $paidLeaveRequest->id,
        ));

        $paidLeaveRequest = $paidLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return (new PaidLeaveRequestResource($paidLeaveRequest))->response()->setStatusCode(201);
    }

    /**
     * 管理者が対象社員の有給申請を取り消す(自分の申請のみ取消可能な`cancelRequest`とは別に、
     * 管理者は他者の承認済み申請も取り消せる。実際に取消操作をしたのは管理者自身のため、
     * cancelledByUserIdは申請者本人ではなく操作者(管理者)のIDを渡す)。
     */
    #[OA\Post(
        path: '/paid-leave/requests/{paidLeaveRequest}/admin-cancel',
        operationId: 'paidLeave.requests.adminCancel',
        summary: '管理者が社員の有給申請を取り消す',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'paidLeaveRequest', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function adminCancelRequest(Request $request, PaidLeaveRequest $paidLeaveRequest, CommandBus $commandBus, LeaveRequestWorkflowLinks $links): PaidLeaveRequestResource
    {
        $commandBus->dispatch(new CancelPaidLeaveRequest($paidLeaveRequest->id, $request->user()->id, isAdminAction: true));

        $paidLeaveRequest = $paidLeaveRequest->refresh()->load('user', 'approver');
        $links->attachWorkflowRequestIds(LeaveRequestWorkflowLink::KIND_PAID, [$paidLeaveRequest]);

        return new PaidLeaveRequestResource($paidLeaveRequest);
    }

    /**
     * 管理者が対象社員の有給消化明細(paid_leave_usages)を確認する。取消は明細単位では
     * できず、明細に紐づく申請(`paid_leave_request_id`)を`adminCancelRequest`で取り消すことで
     * 反映される。フロント側で取消可否を判定できるよう、関連する申請の現在ステータス
     * (`request_status`)も併せて返す。
     */
    #[OA\Get(
        path: '/paid-leave/usages/user/{userId}',
        operationId: 'paidLeave.usages.forUser',
        summary: '社員の有給消化明細を取得する(申請中を含む・取消済みを除く)',
        description: 'used_onの新しい順。申請中(未承認)の明細も含め、関連する申請の現在の状態を request_status(例: submitted・approved)で返す。取り消した明細(is_cancelled=true)は返さない。',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function usagesForUser(string $userId): AnonymousResourceCollection
    {
        $usages = PaidLeaveUsage::query()
            ->with('request')
            ->where('user_id', $userId)
            ->where('is_cancelled', false)
            ->orderByDesc('used_on')
            ->get();

        return PaidLeaveUsageResource::collection($usages);
    }

    /**
     * UC-P007: 自分の有給履歴を確認する。EventStore(stored_events)を正の記録として
     * 直接検索する(付与・申請・承認・差戻し・取消・消化・警告のすべてを時系列で表示するため、
     * 現残高スナップショットのみを返す `myGrants` とは別に用意する)。
     */
    #[OA\Get(
        path: '/paid-leave/history/mine',
        operationId: 'paidLeave.history.mine',
        summary: '自分の有給履歴を取得する',
        tags: ['有給休暇'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function myHistory(Request $request): AnonymousResourceCollection
    {
        return $this->historyResponse($request->user()->id);
    }

    /**
     * UC-P007: 管理者・人事担当者が対象社員の有給履歴を確認する。他の管理者向け
     * エンドポイント(`grantsForUser`等)と同様、認可はルート側のFeature・Permission
     * で行う。
     */
    #[OA\Get(
        path: '/paid-leave/history/user/{userId}',
        operationId: 'paidLeave.history.forUser',
        summary: '社員の有給履歴を取得する',
        tags: ['有給休暇'],
        parameters: [new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function historyForUser(string $userId): AnonymousResourceCollection
    {
        return $this->historyResponse($userId);
    }

    /**
     * 承認・差戻し対象のworkflow_request(subject_type=paid_leave_request)を特定する。
     * 見つからない場合に黙って何もしないと、状態が変わらないまま200を返してしまうため
     * DomainRuleExceptionを投げる。
     */
    private function linkedWorkflowRequestId(LeaveRequestWorkflowLinks $links, PaidLeaveRequest $paidLeaveRequest, string $message): string
    {
        $workflowRequestId = $links->workflowRequestIdFor(LeaveRequestWorkflowLink::KIND_PAID, $paidLeaveRequest->id);

        if ($workflowRequestId === null) {
            throw new DomainRuleException($message);
        }

        return $workflowRequestId;
    }

    /**
     * `paid_leave_grant`/`paid_leave_request` それぞれの集約に属するイベントを時系列で返す
     * (LeaveHistoryQuery参照。有給・特別休暇で共通の読み取り専用Query)。
     */
    private function historyResponse(string $userId): AnonymousResourceCollection
    {
        $events = LeaveHistoryQuery::eventsForUser(
            userId: $userId,
            grantModelClass: PaidLeaveGrant::class,
            requestModelClass: PaidLeaveRequest::class,
            // 有給口座の集約は社員単位(grant/request単位ではない)で、集約IDは社員IDから派生する。
            // grantIds/requestIdsでは拾えないので、有給口座の集約IDを追加で読む。
            additionalAggregateIds: [PaidLeaveAccountAggregate::streamIdFor($userId)],
        );

        return StoredEventResource::collection($events);
    }

    /**
     * stepsの`grant_category`を補い(省略時は`normal`)、同じ区分・継続勤務月数の重複を422にする。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, array{grant_category: string, continuous_service_months: int, grant_days: int}>
     */
    private function normalizeSteps(array $steps): array
    {
        $normalized = [];
        $seen = [];

        // validate()の返す配列はキーの順序が入力どおりとは限らないので、行の順に並べてから見る。
        ksort($steps);

        foreach ($steps as $index => $step) {
            $category = $step['grant_category'] ?? PaidLeaveGrantRuleStep::CATEGORY_NORMAL;
            $months = (int) $step['continuous_service_months'];
            $key = $category.'|'.$months;

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "steps.{$index}.continuous_service_months" => ['同じ区分の付与日数の表に、継続勤務月数が重複しています。'],
                ]);
            }

            $seen[$key] = true;
            $normalized[] = [
                'grant_category' => $category,
                'continuous_service_months' => $months,
                'grant_days' => (int) $step['grant_days'],
            ];
        }

        return $normalized;
    }

    /**
     * spec.md 論点5/16: `paid_leave_grant_rules`のstepsが、対応する法定Policyの最低日数を
     * 下回る場合はField Errorとして拒否する(上回る内容は無制限に許可する)。
     * 法定との照合は、行の`grant_category`に対応する法定表で行う(normal=通常付与表、
     * proportional_N=比例付与表の週N日。docs/changesets/20261021-paid-leave-fiscal-mass-grant-and-auto-assessment/spec.md 論点2)。
     *
     * @param  array<int, array{grant_category: string, continuous_service_months: int, grant_days: int|float}>  $steps
     */
    private function validateStepsAgainstStatutoryMinimum(array $steps): void
    {
        $errors = [];

        foreach ($steps as $index => $step) {
            $minimum = $this->statutoryMinimumGrantDays($step['grant_category'], (int) $step['continuous_service_months']);

            if ($minimum !== null && (float) $step['grant_days'] < $minimum) {
                $errors["steps.{$index}.grant_days"] = ["{$this->grantCategoryLabel($step['grant_category'])}の継続勤務{$step['continuous_service_months']}か月時点の法定最低付与日数({$minimum}日)を下回っています。"];
            }
        }

        if ($errors !== []) {
            $validator = Validator::make([], []);
            foreach ($errors as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
            throw new ValidationException($validator);
        }
    }

    private function grantCategoryLabel(string $grantCategory): string
    {
        return $grantCategory === PaidLeaveGrantRuleStep::CATEGORY_NORMAL
            ? '通常'
            : '週'.substr($grantCategory, strlen('proportional_')).'日';
    }

    /**
     * 区分・継続勤務月数に対する法定最低付与日数(最新有効versionの法定表)。表に該当が無ければnull。
     */
    private function statutoryMinimumGrantDays(string $grantCategory, int $continuousServiceMonths): ?float
    {
        if ($grantCategory === PaidLeaveGrantRuleStep::CATEGORY_NORMAL) {
            return PaidLeaveGrantPolicy::grantDaysFor(
                $continuousServiceMonths,
                PaidLeaveGrantPolicy::latestVersion() ?? 'v1',
            );
        }

        return PaidLeaveProportionalGrantPolicy::grantDaysFor(
            substr($grantCategory, strlen('proportional_')),
            $continuousServiceMonths,
            PaidLeaveProportionalGrantPolicy::latestVersion() ?? 'v1',
        );
    }
}
