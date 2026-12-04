<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 端末の疎通確認の状態(docs/23-usecases-devices.md「最終通信確認」)。端末1台につき1行で、POST /devices/heartbeat が
 * 直接書く稼働状況の観測値。イベントを経ず、ReadModel(Projector)でもないので、作り直しの対象外
 * (docs/changesets/20261204-release-migration-rehearsal-fixes 論点2)。
 */
#[Fillable(['device_id', 'last_seen_at', 'app_version'])]
class DeviceHeartbeat extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'device_id';

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
