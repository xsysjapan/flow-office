<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\OAuth\ResourceIndicator;
use Illuminate\Http\JsonResponse;
use Laravel\Mcp\Server\Registrar;

/**
 * `/.well-known/oauth-protected-resource/{path}`(RFC 9728)。laravel/mcp 標準と同じ内容を返すが、
 * resource は共有の正規リソースURI(ResourceIndicator::resourceUri = mcp.path と APP_URL から導出)を返す。
 * ホスト直下のパス付き形式(例: /.well-known/oauth-protected-resource/flow-office/mcp)で問い合わせられても、
 * 標準のように .../flow-office/mcp/flow-office/mcp と二重にならず、認可・トークンの resource 検査と同じ値になる。
 */
class ProtectedResourceMetadataController extends Controller
{
    public function __invoke(string $path = ''): JsonResponse
    {
        return response()->json([
            'resource' => ResourceIndicator::resourceUri(),
            'authorization_servers' => [config('mcp.authorization_server') ?? url('/')],
            'scopes_supported' => [Registrar::OAUTH_SCOPE],
        ]);
    }
}
