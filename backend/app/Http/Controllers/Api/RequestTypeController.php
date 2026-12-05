<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\CreateRequestType;
use App\Domain\Workflow\Commands\UpdateRequestType;
use App\Http\Controllers\Controller;
use App\Http\Resources\RequestTypeResource;
use App\Models\RequestType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenApi\Attributes as OA;

/**
 * UC-W001 / UC-M002: 申請種別を管理する。
 */
#[OA\Tag(name: '申請種別', description: '汎用申請の種別マスタ管理')]
class RequestTypeController extends Controller
{
    /** 入力のキー(snake_case) => イベントの項目名(camelCase)。 */
    private const FIELD_MAP = [
        'name' => 'name',
        'description' => 'description',
        'form_schema' => 'formSchema',
        'requires_attachment' => 'requiresAttachment',
        'attachment_max_size_kb' => 'attachmentMaxSizeKb',
        'attachment_allowed_extensions' => 'attachmentAllowedExtensions',
        'eligible_role_codes' => 'eligibleRoleCodes',
        'requires_backoffice_task' => 'requiresBackofficeTask',
        'backoffice_task_type' => 'backofficeTaskType',
        'backoffice_department' => 'backofficeDepartment',
        'allowed_status_transitions' => 'allowedStatusTransitions',
        'is_active' => 'isActive',
    ];

    #[OA\Get(
        path: '/request-types',
        operationId: 'requestTypes.index',
        summary: '申請種別一覧を取得する',
        tags: ['申請種別'],
        parameters: [new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: '無効なものも含めて取得する(1=はい、0=いいえ)', schema: new OA\Schema(type: 'integer', enum: [0, 1]))],
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated')],
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = RequestType::query()->orderBy('name');

        $validated = $request->validate(['include_inactive' => ['sometimes', 'boolean']]);

        if (! (bool) ($validated['include_inactive'] ?? false)) {
            $query->where('is_active', true);
        }

        return RequestTypeResource::collection($query->get());
    }

    #[OA\Post(
        path: '/request-types',
        operationId: 'requestTypes.store',
        summary: '申請種別を作成する',
        tags: ['申請種別'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['code', 'name', 'form_schema'], properties: [new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'description', type: 'string', nullable: true), new OA\Property(property: 'form_schema', type: 'object'), new OA\Property(property: 'requires_attachment', type: 'boolean'), new OA\Property(property: 'attachment_max_size_kb', type: 'integer', nullable: true), new OA\Property(property: 'attachment_allowed_extensions', type: 'array', nullable: true, items: new OA\Items(type: 'string')), new OA\Property(property: 'eligible_role_codes', type: 'array', nullable: true, items: new OA\Items(type: 'string')), new OA\Property(property: 'requires_backoffice_task', type: 'boolean'), new OA\Property(property: 'backoffice_task_type', type: 'string', nullable: true), new OA\Property(property: 'backoffice_department', type: 'string', nullable: true), new OA\Property(property: 'allowed_status_transitions', type: 'array', nullable: true, items: new OA\Items(type: 'object')), new OA\Property(property: 'is_active', type: 'boolean')])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $this->validated($request);

        $requestType = $commandBus->dispatch(new CreateRequestType(
            code: $data['code'],
            name: $data['name'],
            formSchema: $data['form_schema'],
            description: $data['description'] ?? null,
            requiresAttachment: isset($data['requires_attachment']) ? (bool) $data['requires_attachment'] : null,
            attachmentMaxSizeKb: $data['attachment_max_size_kb'] ?? null,
            attachmentAllowedExtensions: $data['attachment_allowed_extensions'] ?? null,
            eligibleRoleCodes: $data['eligible_role_codes'] ?? null,
            requiresBackofficeTask: isset($data['requires_backoffice_task']) ? (bool) $data['requires_backoffice_task'] : null,
            backofficeTaskType: $data['backoffice_task_type'] ?? null,
            backofficeDepartment: $data['backoffice_department'] ?? null,
            allowedStatusTransitions: $data['allowed_status_transitions'] ?? null,
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : null,
        ));

        return (new RequestTypeResource($requestType))->response()->setStatusCode(201);
    }

    #[OA\Put(
        path: '/request-types/{requestType}',
        operationId: 'requestTypes.update',
        summary: '申請種別を更新する',
        tags: ['申請種別'],
        parameters: [new OA\Parameter(name: 'requestType', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'form_schema'], properties: [new OA\Property(property: 'code', type: 'string', description: '変更できない(省略可。送る場合は現在のコードと同じ値。異なると422)'), new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'description', type: 'string', nullable: true), new OA\Property(property: 'form_schema', type: 'object'), new OA\Property(property: 'requires_attachment', type: 'boolean'), new OA\Property(property: 'attachment_max_size_kb', type: 'integer', nullable: true), new OA\Property(property: 'attachment_allowed_extensions', type: 'array', nullable: true, items: new OA\Items(type: 'string')), new OA\Property(property: 'eligible_role_codes', type: 'array', nullable: true, items: new OA\Items(type: 'string')), new OA\Property(property: 'requires_backoffice_task', type: 'boolean'), new OA\Property(property: 'backoffice_task_type', type: 'string', nullable: true), new OA\Property(property: 'backoffice_department', type: 'string', nullable: true), new OA\Property(property: 'allowed_status_transitions', type: 'array', nullable: true, items: new OA\Items(type: 'object')), new OA\Property(property: 'is_active', type: 'boolean')])),
        responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 401, description: 'Unauthenticated'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function update(Request $request, RequestType $requestType, CommandBus $commandBus): RequestTypeResource
    {
        $data = $this->validated($request, forUpdate: true);

        // 送られた項目だけを変更として渡す(送られなかった項目は集約の現在値が使われる)。`code` は変更できず、Handler側で拒否される。
        $changes = [];
        foreach (self::FIELD_MAP as $key => $field) {
            if (array_key_exists($key, $data)) {
                $changes[$field] = $data[$key];
            }
        }

        $updated = $commandBus->dispatch(new UpdateRequestType(
            requestTypeId: $requestType->id,
            changes: $changes,
            code: $data['code'] ?? null,
        ));

        return new RequestTypeResource($updated);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $forUpdate = false): array
    {
        return $request->validate([
            // 作成では必須。更新では変更できない(送った場合は現在のコードと同じでなければ422)。
            'code' => [$forUpdate ? 'sometimes' : 'required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'form_schema' => ['present', 'array'],
            'requires_attachment' => ['boolean'],
            'attachment_max_size_kb' => ['nullable', 'integer', 'min:1'],
            'attachment_allowed_extensions' => ['nullable', 'array'],
            'attachment_allowed_extensions.*' => ['string', 'max:20'],
            'eligible_role_codes' => ['nullable', 'array'],
            'eligible_role_codes.*' => ['string', 'max:100'],
            'requires_backoffice_task' => ['boolean'],
            'backoffice_task_type' => ['nullable', 'string', 'max:100'],
            'backoffice_department' => ['nullable', 'string', 'max:100'],
            'allowed_status_transitions' => ['nullable', 'array'],
            'is_active' => ['boolean'],
        ]);
    }
}
