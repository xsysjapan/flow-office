<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\Attachment\Support\AttachmentFileRules;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\ExpenseClaim\Commands\AddExpenseItem;
use App\Domain\ExpenseClaim\Commands\AddExpenseItems;
use App\Domain\ExpenseClaim\Commands\CancelExpenseClaim;
use App\Domain\ExpenseClaim\Commands\DeleteExpenseClaim;
use App\Domain\ExpenseClaim\Commands\DraftExpenseClaim;
use App\Domain\ExpenseClaim\Commands\RemoveExpenseItem;
use App\Domain\ExpenseClaim\Commands\UpdateExpenseClaimTitle;
use App\Domain\ExpenseClaim\Commands\UpdateExpenseItem;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\ReturnWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExpenseClaimHistoryEntryResource;
use App\Http\Resources\ExpenseClaimResource;
use App\Http\Resources\ExpenseItemResource;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimHistoryEntry;
use App\Models\ExpenseItem;
use App\Models\SystemSetting;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use RuntimeException;
use Throwable;

/**
 * UC-X010〜UC-X012: 経費精算の作成・明細編集・申請・承認・差戻し・取消。
 * 通勤費・業務交通費・その他経費すべてを単一ドメインで扱う(docs/30-usecases-expense.md)。
 */
#[OA\Tag(name: '経費精算', description: '経費精算の作成・明細編集・申請・承認')]
class ExpenseClaimController extends Controller
{
    #[OA\Get(
        path: '/expense-claims/mine',
        operationId: 'expenseClaims.mine',
        summary: '自分の経費精算一覧を取得する',
        tags: ['経費精算'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function indexMine(Request $request): AnonymousResourceCollection
    {
        $claims = ExpenseClaim::query()
            ->with(['employee', 'approver', 'items'])
            ->where('employee_id', $request->user()->id)
            ->latest()
            ->paginate(20);

        return ExpenseClaimResource::collection($claims);
    }

    #[OA\Get(
        path: '/expense-claims/to-approve',
        operationId: 'expenseClaims.toApprove',
        summary: '承認待ちの経費精算一覧を取得する',
        tags: ['経費精算'],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function indexToApprove(Request $request): AnonymousResourceCollection
    {
        $claims = ExpenseClaim::query()
            ->with(['employee', 'approver', 'items'])
            ->where('approver_user_id', $request->user()->id)
            ->where('status', 'in_review')
            ->latest()
            ->paginate(20);

        return ExpenseClaimResource::collection($claims);
    }

    #[OA\Get(
        path: '/expense-claims/{expenseClaim}',
        operationId: 'expenseClaims.show',
        summary: '経費精算詳細を取得する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden')],
    )]
    public function show(Request $request, ExpenseClaim $expenseClaim): ExpenseClaimResource
    {
        $this->authorizeAccess($request, $expenseClaim);

        return new ExpenseClaimResource(
            $expenseClaim->load(['employee', 'approver', 'items.category', 'items.attachments'])
        );
    }

    #[OA\Post(
        path: '/expense-claims',
        operationId: 'expenseClaims.store',
        summary: '経費精算の下書きを作成する(UC-X004: 対象期間は聞かない。空のボディで下書きのみ作成する)',
        tags: ['経費精算'],
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $claim = $commandBus->dispatch(new DraftExpenseClaim(
            employeeId: $request->user()->id,
        ));

        return (new ExpenseClaimResource($claim))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    #[OA\Patch(
        path: '/expense-claims/{expenseClaim}/title',
        operationId: 'expenseClaims.updateTitle',
        summary: '経費精算のタイトルを設定・変更する(任意項目)',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'title', type: 'string', nullable: true)])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function updateTitle(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): ExpenseClaimResource
    {
        $this->authorizeOwnership($request, $expenseClaim);

        $data = $request->validate(['title' => ['nullable', 'string', 'max:255']]);

        $updated = $commandBus->dispatch(new UpdateExpenseClaimTitle(
            claimId: $expenseClaim->id,
            updatedByUserId: $request->user()->id,
            title: $data['title'] ?? null,
        ));

        return new ExpenseClaimResource($updated);
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/items',
        operationId: 'expenseClaims.addItem',
        summary: '経費明細を1件追加する(領収書等の添付を files[] で一緒に送れる。multipartのとき attributes はJSONの文字列)',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['category_id', 'amount'], properties: [new OA\Property(property: 'category_id', type: 'integer'), new OA\Property(property: 'amount', type: 'integer')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function addItem(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): JsonResponse
    {
        $this->authorizeOwnership($request, $expenseClaim);

        $input = $request->all();
        if (isset($input['attributes']) && is_string($input['attributes'])) {
            $decoded = json_decode($input['attributes'], true);
            $input['attributes'] = is_array($decoded) ? $decoded : $input['attributes'];
        }

        $data = validator($input, [
            ...$this->itemRules(),
            'files' => ['nullable', 'array'],
            'files.*' => ['file'],
        ])->validate();

        $files = array_values($request->file('files', []));
        $this->assertAttachmentFilesAcceptable($files, 'files');

        $itemId = (string) Str::uuid();
        $storedPaths = [];

        try {
            $attachments = $this->storeAttachmentFiles($itemId, $files, $request->user()->id, $storedPaths);

            $item = $commandBus->dispatch($this->makeAddCommand($expenseClaim->id, $request->user()->id, $data, $itemId, $attachments));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($storedPaths);

            throw $e;
        }

        return (new ExpenseItemResource($item))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/items/bulk',
        operationId: 'expenseClaims.bulkAddItems',
        summary: '複数の経費明細を一括追加する(表形式入力・移動経路一括入力・テンプレート適用共通。添付は multipart で items をJSONの文字列、ファイルを files[{行の番号}][] で送る)',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['items'], properties: [new OA\Property(property: 'items', type: 'array', items: new OA\Items(type: 'object'))])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function bulkAddItems(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): JsonResponse
    {
        $this->authorizeOwnership($request, $expenseClaim);

        if (is_string($request->input('items'))) {
            $decoded = json_decode($request->input('items'), true);
            $request->merge(['items' => is_array($decoded) ? $decoded : null]);
        }

        $payload = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['array'],
            ...$this->itemRules('items.*.'),
            'files' => ['nullable', 'array'],
            'files.*' => ['array'],
            'files.*.*' => ['file'],
        ]);

        $rows = array_values($payload['items']);
        $filesByRow = $request->file('files', []);

        foreach (array_keys($filesByRow) as $row) {
            if (! ctype_digit((string) $row) || (int) $row >= count($rows)) {
                throw ValidationException::withMessages(['files' => ['添付の行の番号が明細の行数を超えています。']]);
            }
        }

        foreach ($filesByRow as $row => $files) {
            $this->assertAttachmentFilesAcceptable(array_values($files), "files.{$row}");
        }

        $storedPaths = [];

        try {
            foreach ($rows as $row => $input) {
                $rows[$row]['item_id'] = (string) Str::uuid();
                $rows[$row]['attachments'] = $this->storeAttachmentFiles(
                    $rows[$row]['item_id'],
                    array_values($filesByRow[$row] ?? []),
                    $request->user()->id,
                    $storedPaths,
                );
            }

            $items = $commandBus->dispatch(new AddExpenseItems(
                claimId: $expenseClaim->id,
                addedByUserId: $request->user()->id,
                items: $rows,
            ));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($storedPaths);

            throw $e;
        }

        return ExpenseItemResource::collection($items)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    #[OA\Put(
        path: '/expense-claims/{expenseClaim}/items/{item}',
        operationId: 'expenseClaims.updateItem',
        summary: '経費明細を修正する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'item', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['category_id', 'amount'], properties: [new OA\Property(property: 'category_id', type: 'integer'), new OA\Property(property: 'amount', type: 'integer')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function updateItem(Request $request, ExpenseClaim $expenseClaim, ExpenseItem $item, CommandBus $commandBus): ExpenseItemResource
    {
        $this->authorizeOwnership($request, $expenseClaim);

        $data = $this->validatedItem($request);

        $updated = $commandBus->dispatch(new UpdateExpenseItem(
            claimId: $expenseClaim->id,
            itemId: $item->id,
            updatedByUserId: $request->user()->id,
            categoryId: $data['category_id'],
            usageDate: $data['usage_date'] ?? null,
            description: $data['description'] ?? null,
            amount: $data['amount'],
            projectId: $data['project_id'] ?? null,
            evidenceType: $data['evidence_type'] ?? null,
            factReferenceType: $data['fact_reference_type'] ?? null,
            factReferenceId: $data['fact_reference_id'] ?? null,
            commutingDeductionAmount: $data['commuting_deduction_amount'] ?? 0,
            paymentBearer: $data['payment_bearer'] ?? null,
            attributes: $data['attributes'] ?? null,
        ));

        return new ExpenseItemResource($updated);
    }

    #[OA\Delete(
        path: '/expense-claims/{expenseClaim}/items/{item}',
        operationId: 'expenseClaims.removeItem',
        summary: '経費明細を削除する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'item', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 204, description: 'Deleted'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden')],
    )]
    public function removeItem(Request $request, ExpenseClaim $expenseClaim, ExpenseItem $item, CommandBus $commandBus): Response
    {
        $this->authorizeOwnership($request, $expenseClaim);

        $commandBus->dispatch(new RemoveExpenseItem(
            claimId: $expenseClaim->id,
            itemId: $item->id,
            removedByUserId: $request->user()->id,
        ));

        return response()->noContent();
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/submit',
        operationId: 'expenseClaims.submit',
        summary: '経費精算を申請する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['approver_user_id'], properties: [new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid'), new OA\Property(property: 'resubmission_of', type: 'string', format: 'uuid', nullable: true, description: '「申請し直す」の元の(差戻しされた)申請のワークフローID')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function submit(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): ExpenseClaimResource
    {
        $this->authorizeOwnership($request, $expenseClaim);

        // system_settings.expense_claim_requires_approval=falseの場合、承認者指定は任意にする
        // (ルートCLAUDE.md「法務判断が必要な値はマスタ化する」とは別の、承認要否そのものを
        // マスタ化した設定)。
        $requiresApproval = SystemSetting::current()->expense_claim_requires_approval;

        $data = $request->validate([
            'approver_user_id' => [$requiresApproval ? 'required' : 'nullable', 'string', 'exists:users,id'],
            'resubmission_of' => ['nullable', 'string', 'exists:workflow_requests,id'],
        ]);

        // SubmitExpenseClaimHandlerの$autoApprove判定(承認不要設定時はapproverUserIdが
        // 実質使われない)があるため、指定が無い場合は申請者自身のIDをプレースホルダとして使う
        // (ExpenseClaimSubmitOnWorkflowRequestDraftedReactorのnull-approverガードを回避するため)。
        $approverUserId = $data['approver_user_id'] ?? $request->user()->id;

        // 提出はworkflow_requestの下書き作成を起点にする。ExpenseClaim集約への
        // SubmitExpenseClaimはExpenseClaimSubmitOnWorkflowRequestDraftedReactorが発行する
        // (ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
        $commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $request->user()->id,
            title: $expenseClaim->title ?? '経費精算',
            formData: [],
            approverUserId: $approverUserId,
            subjectType: WorkflowRequestNotificationContent::EXPENSE_CLAIM,
            subjectId: $expenseClaim->id,
            resubmissionOf: $data['resubmission_of'] ?? null,
        ));

        return new ExpenseClaimResource($this->freshClaim($expenseClaim->id));
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/approve',
        operationId: 'expenseClaims.approve',
        summary: '経費精算を承認する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function approve(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): ExpenseClaimResource
    {
        $commandBus->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $this->submittedWorkflowRequestId($expenseClaim, '申請中の経費精算のみ承認できます。'),
            approvedByUserId: $request->user()->id,
        ));

        return new ExpenseClaimResource($this->freshClaim($expenseClaim->id));
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/return',
        operationId: 'expenseClaims.return',
        summary: '経費精算を差し戻す',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['comment'], properties: [new OA\Property(property: 'comment', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function return(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): ExpenseClaimResource
    {
        $data = $request->validate(['comment' => ['required', 'string']]);

        $commandBus->dispatch(new ReturnWorkflowRequest(
            workflowRequestId: $this->submittedWorkflowRequestId($expenseClaim, '申請中の経費精算のみ差戻しできます。'),
            returnedByUserId: $request->user()->id,
            comment: $data['comment'],
        ));

        return new ExpenseClaimResource($this->freshClaim($expenseClaim->id));
    }

    #[OA\Post(
        path: '/expense-claims/{expenseClaim}/cancel',
        operationId: 'expenseClaims.cancel',
        summary: '経費精算を取り消す',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['reason'], properties: [new OA\Property(property: 'reason', type: 'string')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function cancel(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): ExpenseClaimResource
    {
        $data = $request->validate(['reason' => ['required', 'string']]);

        $commandBus->dispatch(new CancelExpenseClaim(
            claimId: $expenseClaim->id,
            cancelledByUserId: $request->user()->id,
            reason: $data['reason'],
        ));

        return new ExpenseClaimResource($expenseClaim->refresh()->load(['employee', 'approver']));
    }

    #[OA\Delete(
        path: '/expense-claims/{expenseClaim}',
        operationId: 'expenseClaims.destroy',
        summary: '不要な下書きを削除する(下書き状態のみ)',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 204, description: 'Deleted'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function destroy(Request $request, ExpenseClaim $expenseClaim, CommandBus $commandBus): Response
    {
        $this->authorizeOwnership($request, $expenseClaim);

        $commandBus->dispatch(new DeleteExpenseClaim(
            claimId: $expenseClaim->id,
            deletedByUserId: $request->user()->id,
        ));

        return response()->noContent();
    }

    #[OA\Get(
        path: '/expense-claims/{expenseClaim}/history',
        operationId: 'expenseClaims.history',
        summary: '経費精算の履歴を取得する',
        tags: ['経費精算'],
        parameters: [new OA\Parameter(name: 'expenseClaim', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 403, description: 'Forbidden')],
    )]
    public function history(Request $request, ExpenseClaim $expenseClaim): AnonymousResourceCollection
    {
        $this->authorizeAccess($request, $expenseClaim);

        $entries = ExpenseClaimHistoryEntry::query()
            ->where('expense_claim_id', $expenseClaim->id)
            ->orderBy('occurred_at')
            ->get();

        return ExpenseClaimHistoryEntryResource::collection($entries);
    }

    /**
     * 提出・承認・差戻し後の最新状態を返す。Reactor経由でExpenseClaim側が更新されるため、
     * コントローラが保持しているインスタンスではなく必ず取得し直す。
     */
    private function freshClaim(string $claimId): ExpenseClaim
    {
        return ExpenseClaim::query()->with(['employee', 'approver'])->findOrFail($claimId);
    }

    /**
     * 承認・差戻し対象のworkflow_request(subject_type=expense_claim)を特定する。
     */
    private function submittedWorkflowRequestId(ExpenseClaim $expenseClaim, string $message): string
    {
        $workflowRequest = WorkflowRequest::query()
            ->where('subject_type', WorkflowRequestNotificationContent::EXPENSE_CLAIM)
            ->where('subject_id', $expenseClaim->id)
            ->where('status', WorkflowRequestStatus::SUBMITTED)
            ->latest()
            ->first();

        if ($workflowRequest === null) {
            throw new DomainRuleException($message);
        }

        return $workflowRequest->id;
    }

    private function authorizeOwnership(Request $request, ExpenseClaim $expenseClaim): void
    {
        abort_unless($expenseClaim->employee_id === $request->user()->id, Response::HTTP_FORBIDDEN,
            '自分の経費精算のみ操作できます。');
    }

    private function authorizeAccess(Request $request, ExpenseClaim $expenseClaim): void
    {
        $user = $request->user();

        abort_unless(
            $user->id === $expenseClaim->employee_id
                || $user->id === $expenseClaim->approver_user_id
                || app(EffectiveAccessResolver::class)->hasGlobalPermission($user, 'approval.execute'),
            Response::HTTP_FORBIDDEN,
            'この経費精算を閲覧する権限がありません。'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedItem(Request $request): array
    {
        return $this->validatedItemArray($request->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validatedItemArray(array $input): array
    {
        return validator($input, $this->itemRules())->validate();
    }

    /**
     * @return array<string, list<string>>
     */
    private function itemRules(string $prefix = ''): array
    {
        $rules = [
            'category_id' => ['required', 'exists:expense_categories,id'],
            'usage_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'amount' => ['required', 'integer', 'min:0'],
            'project_id' => ['nullable', 'string', 'max:100'],
            'evidence_type' => ['nullable', 'string', 'in:fact_reference_available,receipt_required,receipt_optional'],
            'fact_reference_type' => ['nullable', 'string', 'max:100'],
            'fact_reference_id' => ['nullable', 'string', 'max:100'],
            'commuting_deduction_amount' => ['nullable', 'integer', 'min:0'],
            'payment_bearer' => ['nullable', 'string', 'in:employee,company,corporate_card,customer,other'],
            'attributes' => ['nullable', 'array'],
        ];

        $prefixed = [];
        foreach ($rules as $key => $rule) {
            $prefixed[$prefix.$key] = $rule;
        }

        return $prefixed;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function makeAddCommand(string $claimId, string $addedByUserId, array $data, ?string $itemId = null, array $attachments = []): AddExpenseItem
    {
        return new AddExpenseItem(
            claimId: $claimId,
            addedByUserId: $addedByUserId,
            categoryId: $data['category_id'],
            usageDate: $data['usage_date'] ?? null,
            description: $data['description'] ?? null,
            amount: $data['amount'],
            projectId: $data['project_id'] ?? null,
            evidenceType: $data['evidence_type'] ?? null,
            factReferenceType: $data['fact_reference_type'] ?? null,
            factReferenceId: $data['fact_reference_id'] ?? null,
            commutingDeductionAmount: $data['commuting_deduction_amount'] ?? 0,
            paymentBearer: $data['payment_bearer'] ?? null,
            attributes: $data['attributes'] ?? null,
            itemId: $itemId,
            attachments: $attachments,
        );
    }

    /**
     * 添付の大きさ・拡張子の規則(添付の文脈の判定クラス)を、ファイルを保存する前に確かめる。
     * 1つでも違反なら422で、何も保存しない。
     *
     * @param  list<UploadedFile>  $files
     */
    private function assertAttachmentFilesAcceptable(array $files, string $keyPrefix): void
    {
        $errors = [];

        foreach ($files as $index => $file) {
            $violation = AttachmentFileRules::expenseItemViolation((int) $file->getSize(), $file->getClientOriginalExtension());
            if ($violation !== null) {
                $errors["{$keyPrefix}.{$index}"] = [$violation];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * ファイルを attachments/expense_items/{明細のID} に保存し、Commandへ渡す添付の参照を返す。
     * 保存したパスは $storedPaths に積む(失敗時に入口が消す)。
     *
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $storedPaths
     * @return list<array{attachmentId: string, storedPath: string, fileName: string, mimeType: string, fileSize: int, uploadedByUserId: string}>
     */
    private function storeAttachmentFiles(string $itemId, array $files, string $userId, array &$storedPaths): array
    {
        $references = [];

        foreach ($files as $file) {
            $storedPath = $file->store('attachments/expense_items/'.$itemId, 'local');
            if ($storedPath === false) {
                throw new RuntimeException('添付ファイルを保存できませんでした。');
            }
            $storedPaths[] = $storedPath;

            $references[] = [
                'attachmentId' => (string) Str::uuid(),
                'storedPath' => $storedPath,
                'fileName' => $file->getClientOriginalName(),
                'mimeType' => $file->getClientMimeType(),
                'fileSize' => (int) $file->getSize(),
                'uploadedByUserId' => $userId,
            ];
        }

        return $references;
    }
}
