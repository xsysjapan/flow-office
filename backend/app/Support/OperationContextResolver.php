<?php

namespace App\Support;

use App\Models\ApplicationIntegration;
use App\Models\Device;
use Illuminate\Http\Request;

/**
 * 認証情報から操作の文脈(入力元)を決める。申告値(リクエストの項目など)は使わない。
 *
 * - 認証前・未認証・ability`*`のトークン・セッション: web
 * - 端末(`$request->user()`がDevice): device
 * - それ以外のトークン(連携): integration。personal_access_token_idで連携行を引き、
 *   引けない限定トークンはintegration(client_typeなし)とし、webにはフォールバックしない。
 */
final class OperationContextResolver
{
    public function resolve(Request $request): OperationContext
    {
        $user = $request->user();

        if ($user === null) {
            return OperationContext::web();
        }

        if ($user instanceof Device) {
            return OperationContext::device((string) $user->getKey());
        }

        if (TokenAccess::hasFullAccess($request)) {
            return OperationContext::web();
        }

        $tokenId = $user->currentAccessToken()?->getKey();
        $integration = $tokenId === null
            ? null
            : ApplicationIntegration::query()->where('personal_access_token_id', $tokenId)->first();

        return OperationContext::integration($integration?->id, $integration?->client_type);
    }
}
