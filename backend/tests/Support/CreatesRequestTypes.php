<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\CreateRequestType;
use App\Domain\Workflow\Commands\UpdateRequestType;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 申請種別の前提データを、CreateRequestType(Command)で作る(テスト用。行を直接書かない)。
 * 種別のIDは code から決まる(RequestTypeIds::uuid)ため、同じ code なら同じIDになる。
 * 同じ code を2回 createRequestType すると拒否される(DomainRuleException)。「あれば何もしない」は createRequestTypeIfMissing。
 */
trait CreatesRequestTypes
{
    /**
     * 属性のキーは request_types の列名(snake_case)。code と name は必須(name は省略すると code と同じ)。
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createRequestType(array $attributes): RequestType
    {
        return app(CommandBus::class)->dispatch(new CreateRequestType(
            code: (string) $attributes['code'],
            name: (string) ($attributes['name'] ?? $attributes['code']),
            formSchema: $attributes['form_schema'] ?? [],
            description: $attributes['description'] ?? null,
            requiresAttachment: isset($attributes['requires_attachment']) ? (bool) $attributes['requires_attachment'] : null,
            attachmentMaxSizeKb: $attributes['attachment_max_size_kb'] ?? null,
            attachmentAllowedExtensions: $attributes['attachment_allowed_extensions'] ?? null,
            eligibleRoleCodes: $attributes['eligible_role_codes'] ?? null,
            requiresBackofficeTask: isset($attributes['requires_backoffice_task']) ? (bool) $attributes['requires_backoffice_task'] : null,
            backofficeTaskType: $attributes['backoffice_task_type'] ?? null,
            backofficeDepartment: $attributes['backoffice_department'] ?? null,
            allowedStatusTransitions: $attributes['allowed_status_transitions'] ?? null,
            isActive: isset($attributes['is_active']) ? (bool) $attributes['is_active'] : null,
        ));
    }

    /**
     * 申請種別を UpdateRequestType(Command)で更新する(旧 `$requestType->update([...])` の置き換え。無効化 `is_active` を含む)。
     * 属性のキーは request_types の列名(snake_case。code は変更できない)。送った項目だけを変更する。
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function updateRequestType(RequestType $requestType, array $attributes): RequestType
    {
        $changes = [];
        foreach ($attributes as $column => $value) {
            $changes[Str::camel($column)] = $value;
        }

        return app(CommandBus::class)->dispatch(new UpdateRequestType((string) $requestType->id, $changes));
    }

    /**
     * その code の申請種別が既にあればそれを返し、無ければ作る(旧 firstOrCreate の置き換え)。
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createRequestTypeIfMissing(array $attributes): RequestType
    {
        $existing = RequestType::query()->whereKey(RequestTypeIds::uuid((string) $attributes['code']))->first();

        return $existing ?? $this->createRequestType($attributes);
    }

    /**
     * 移行前の旧形式(連番の整数ID・作成イベントなし)の申請種別の行を直接書く。events:migrate-request-types を確かめる
     * テストだけで使う(通常のテストは createRequestType を使う)。
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function insertLegacyRequestTypeRow(array $attributes, string $legacyId): string
    {
        DB::table('request_types')->insert([
            'id' => $legacyId,
            'code' => (string) $attributes['code'],
            'name' => (string) ($attributes['name'] ?? $attributes['code']),
            'description' => $attributes['description'] ?? null,
            'form_schema' => json_encode($attributes['form_schema'] ?? [], JSON_UNESCAPED_UNICODE),
            'requires_attachment' => $attributes['requires_attachment'] ?? false,
            'attachment_max_size_kb' => $attributes['attachment_max_size_kb'] ?? null,
            'attachment_allowed_extensions' => isset($attributes['attachment_allowed_extensions']) ? json_encode($attributes['attachment_allowed_extensions']) : null,
            'eligible_role_codes' => isset($attributes['eligible_role_codes']) ? json_encode($attributes['eligible_role_codes']) : null,
            'requires_backoffice_task' => $attributes['requires_backoffice_task'] ?? false,
            'backoffice_task_type' => $attributes['backoffice_task_type'] ?? null,
            'backoffice_department' => $attributes['backoffice_department'] ?? null,
            'allowed_status_transitions' => isset($attributes['allowed_status_transitions']) ? json_encode($attributes['allowed_status_transitions']) : null,
            'is_active' => $attributes['is_active'] ?? true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $legacyId;
    }
}
