<?php

namespace App\Http\Middleware;

use App\OAuth\ResourceIndicatorValidator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /oauth/token(authorization_code・refresh_token)の resource を、Passport のコントローラ・グラントに入る前に検査する。
 * 不正な resource で認可コードを消費したり、backendへ確認したり、トークンを失効させたりしないため。
 * 拒否は HTTP 400 `{"error":"invalid_target","error_description":"..."}`(RFC 8707)。
 *
 * 本文は Content-Type で分ける: application/json はJSON本文の resource(文字列・文字列の配列)を検査し、
 * JSONとして解釈できない本文は検査せず通す。それ以外はフォーム本文(getContent())を検査する。
 */
class ValidateTokenResource
{
    public function __construct(private readonly ResourceIndicatorValidator $validator) {}

    public function handle(Request $request, Closure $next): Response
    {
        $error = $request->isJson() ? $this->fromJson($request) : $this->fromForm($request);

        if ($error === null) {
            return $next($request);
        }

        return response()->json(
            ['error' => 'invalid_target', 'error_description' => $error],
            400,
            ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
        );
    }

    private function fromForm(Request $request): ?string
    {
        $grantType = $request->request->get('grant_type');
        if (! in_array($grantType, [ResourceIndicatorValidator::KIND_AUTHORIZATION_CODE, ResourceIndicatorValidator::KIND_REFRESH_TOKEN], true)) {
            return null;
        }

        $clientId = $request->request->get('client_id');

        return $this->validator->check(
            (string) $request->getContent(),
            (string) $grantType,
            is_string($clientId) ? $clientId : null,
        );
    }

    private function fromJson(Request $request): ?string
    {
        $body = json_decode((string) $request->getContent(), true);
        if (! is_array($body)) {
            // 不正なJSONは検査しない(従来どおり通す)。
            return null;
        }

        $grantType = $body['grant_type'] ?? null;
        if (! in_array($grantType, [ResourceIndicatorValidator::KIND_AUTHORIZATION_CODE, ResourceIndicatorValidator::KIND_REFRESH_TOKEN], true)) {
            return null;
        }

        $clientId = $body['client_id'] ?? null;

        return $this->validator->checkJson(
            $body,
            (string) $grantType,
            is_string($clientId) ? $clientId : null,
        );
    }
}
