<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 監査ログ(UC-M003)の1件。操作経路(operation_route・integration_client_type)を含む。
 * 他の履歴APIはStoredEventResourceを使い、応答形状を変えない。
 */
class AuditLogEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'aggregate_type' => $this->aggregate_type,
            'aggregate_id' => $this->aggregate_id,
            'version' => $this->version,
            'event_type' => $this->event_type,
            'operation_route' => $this->operation_route,
            'integration_client_type' => $this->integration_client_type,
            'payload' => $this->payload,
            'occurred_at' => $this->occurred_at?->toIso8601String(),
        ];
    }
}
