<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

/**
 * 内部管理API(/internal/*)のエラー応答の形。全て {message, error_code} で返す(422 は errors を加える)。
 * error_code: admin_api_disabled(404)・unauthorized(401)・client_not_found(404)・client_not_editable(422)・
 * validation_failed(422)・temporarily_unavailable(503)。
 */
final class InternalApiError
{
    public static function response(string $message, string $errorCode, int $status): JsonResponse
    {
        return response()->json(['message' => $message, 'error_code' => $errorCode], $status);
    }

    /**
     * @param  array<string, string[]>  $errors  項目名(redirect_uris.0 等)=>メッセージの配列
     */
    public static function validationFailed(array $errors): JsonResponse
    {
        return response()->json([
            'message' => 'The given data was invalid.',
            'error_code' => 'validation_failed',
            'errors' => $errors,
        ], 422);
    }
}
