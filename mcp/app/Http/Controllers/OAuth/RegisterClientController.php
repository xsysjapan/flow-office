<?php

namespace App\Http\Controllers\OAuth;

use App\Models\McpAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Throwable;

/**
 * DCR(POST /oauth/register, RFC 7591)。laravel/mcp の標準コントローラに、拒否した登録
 * (許可リスト外のredirect URI等)の記録だけを加える。Museなど新しいクライアントの実際の
 * redirect hostを把握するため。DCRで作られたクライアントは McpClient の creating フックで「未検証」になる。
 */
class RegisterClientController extends OAuthRegisterController
{
    public function __invoke(Request $request): JsonResponse
    {
        $response = parent::__invoke($request);

        if ($response->getStatusCode() === 400) {
            $this->recordRejection($request);
        }

        return $response;
    }

    private function recordRejection(Request $request): void
    {
        try {
            $name = $request->input('client_name', $request->input('name'));
            $uris = $request->input('redirect_uris');
            $firstUri = is_array($uris) ? ($uris[0] ?? null) : null;
            $host = is_string($firstUri) ? parse_url($firstUri, PHP_URL_HOST) : null;

            McpAuditLog::query()->create([
                'tool_name' => 'dcr_register',
                'result' => McpAuditLog::RESULT_FORBIDDEN,
                'client_name' => is_string($name) ? mb_substr($name, 0, 255) : null,
                'redirect_host' => is_string($host) ? mb_substr($host, 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
