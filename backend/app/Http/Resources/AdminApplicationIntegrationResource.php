<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * 管理者の全社員の連携一覧(`GET /integrations`)用。ApplicationIntegrationResourceの項目に所有者(`owner`)を足す。
 * 本人用の応答(ApplicationIntegrationResource)には`owner`を出さない(既存の応答の形を変えないため、継承で分けている)。
 * 所有者が社員でない連携(組織の連携など)は`owner`をnullにする。
 */
class AdminApplicationIntegrationResource extends ApplicationIntegrationResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'owner' => $this->owner === null ? null : [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'employee_number' => $this->owner->employee_number,
            ],
        ]);
    }
}
