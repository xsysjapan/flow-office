<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApplicationIntegrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'owner_type' => $this->owner_type,
            'owner_user_id' => $this->owner_user_id,
            'client_type' => $this->client_type,
            'client_name' => $this->client_name,
            'purpose' => $this->purpose,
            'status' => $this->status,
            // 停止の理由(status='revoked'のときだけ意味がある。旧イベント由来はnull)。
            'revoked_reason' => $this->revoked_reason,
            // 最終利用は、Sanctum認証時に更新される連携トークンの`last_used_at`(Projectionへは書かない)。
            'last_used_at' => ($this->personalAccessToken?->last_used_at ?? $this->last_used_at)?->toIso8601String(),
            'scopes' => $this->whenLoaded('scopes', fn () => $this->scopes->pluck('scope')),
            // 一覧・許可する操作の変更の応答でだけ付ける(IntegrationController::annotateClientState)。
            'allows_write_scopes' => $this->when(
                array_key_exists('allows_write_scopes', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('allows_write_scopes'),
            ),
            // 一覧・許可する操作の変更の応答でだけ付ける。MCP連携のOAuth2クライアントの状態(個人トークンはnull)。
            'oauth_client' => $this->when(
                array_key_exists('oauth_client', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('oauth_client'),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
