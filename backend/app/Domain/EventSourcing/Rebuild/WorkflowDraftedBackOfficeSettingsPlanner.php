<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\Workflow\Support\BackOfficeTaskSettingsSnapshot;
use App\Models\RequestType;
use RuntimeException;

/**
 * 旧い Drafted の本体に、バックオフィスの設定(移行の時点の申請種別マスタの値)を足す計画(読み取りのみ。何も書かない)。
 *
 * - 対象: 申請種別マスタを持つ(requestTypeId が null でない)Drafted のうち、backofficeTaskSettings が無いもの
 *   (承認済み・終了済み・下書きを含む)。
 * - 値: 移行の時点の request_types の行から、起票の入口と同じ規則(BackOfficeTaskSettingsSnapshot)で作る。
 *   過去の起票時点の値は決められない(過去のマスタの履歴が無い)ため、移行の時点の値を使う(data-correction 判断手順4)。
 * - 申請種別の行が無い(対応が付かない)ものは、どの値を入れるか決められないため計画を作らず止める。
 */
class WorkflowDraftedBackOfficeSettingsPlanner
{
    /**
     * @return array{events: list<array{id: int, aggregate_uuid: string, aggregate_version: ?int, raw: string, before: array<string, mixed>, after: array<string, mixed>, request_type_id: int, request_type: string, requires_task: bool, task_type: string}>}
     */
    public function plan(): array
    {
        $events = [];
        foreach ((new LegacyWorkflowDraftedDetector)->legacyRows() as $row) {
            $raw = (string) $row->event_properties;
            $payload = json_decode($raw, true) ?? [];
            $requestTypeId = (int) $payload['requestTypeId'];

            $requestType = RequestType::query()->find($requestTypeId);
            if ($requestType === null) {
                throw new RuntimeException("stored_events.id={$row->id} の申請種別(id={$requestTypeId})の行が無いため、申請時点の設定を決められません。");
            }

            $settings = BackOfficeTaskSettingsSnapshot::fromRequestType($requestType);
            $after = $payload;
            $after['backofficeTaskSettings'] = $settings;

            $events[] = [
                'id' => (int) $row->id,
                'aggregate_uuid' => (string) $row->aggregate_uuid,
                'aggregate_version' => $row->aggregate_version !== null ? (int) $row->aggregate_version : null,
                'raw' => $raw,
                'before' => $payload,
                'after' => $after,
                'request_type_id' => $requestTypeId,
                'request_type' => (string) $requestType->name,
                'requires_task' => $settings['requiresTask'],
                'task_type' => $settings['taskType'],
            ];
        }

        return ['events' => $events];
    }
}
