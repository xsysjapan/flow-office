<?php

namespace App\Http\Resources;

use App\Support\LocalDateTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendancePunchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'work_date' => $this->work_date?->toDateString(),
            'punch_type' => $this->punch_type,
            'punched_at' => LocalDateTime::formatWithOffsetMinutes($this->punched_at, $this->utc_offset_minutes),
            'source' => $this->source,
            'device_id' => $this->device_id,
            'authentication_key_id' => $this->authentication_key_id,
            'actor_user_id' => $this->actor_user_id,
            'is_offline' => $this->is_offline,
            // 押した時刻(false)か、利用者が指定した時刻(true)か。過去の旧データは null(判別できない)。
            'is_time_specified' => $this->is_time_specified,
            // 端末アプリの更新後に削除する(変更セット 20261123-boolean-column-naming 論点9)。旧名`offline`も返す。
            'offline' => $this->is_offline,
            'note' => $this->note,
            'status' => $this->status,
            'correction_reason' => $this->correction_reason,
            'corrected_by_user_id' => $this->corrected_by_user_id,
            'corrected_at' => $this->corrected_at?->toIso8601String(),
            'superseded_by_punch_id' => $this->superseded_by_punch_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
