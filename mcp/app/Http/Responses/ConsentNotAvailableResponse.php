<?php

namespace App\Http\Responses;

use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passportの同意画面は使わない(同意は backend のフロントエンドの承認ページが担う)。
 * AuthorizationController が承認ページを通っていないログイン状態を事前に破棄するため通常は到達しないが、
 * 万一到達しても同意画面を出さずに拒否する。
 */
class ConsentNotAvailableResponse implements AuthorizationViewResponse
{
    public function withParameters(array $parameters = []): static
    {
        return $this;
    }

    public function toResponse($request): Response
    {
        return response()->json([
            'error' => 'access_denied',
            'error_description' => 'Authorization must be approved on the flow-office approval page.',
        ], 403);
    }
}
