<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Laravel\Mcp\Server\Registrar;

/**
 * `/.well-known/oauth-protected-resource/{path}`(RFC 9728)。laravel/mcp 標準と同じ内容を返すが、
 * ホスト直下のパス付き形式(例: /.well-known/oauth-protected-resource/flow-office/mcp)で
 * 問い合わせられたとき、APP_URLのサブパス(/flow-office/mcp)を剥がしてからresourceを組み立てる。
 * 標準のままだと resource が .../flow-office/mcp/flow-office/mcp と二重になり、MCPのURLと一致しない。
 * (サブパスを含まないパス、例: /.well-known/oauth-protected-resource/mcp は標準と同じ結果。)
 */
class ProtectedResourceMetadataController extends Controller
{
    public function __invoke(string $path = ''): JsonResponse
    {
        $mount = trim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/');
        $path = trim($path, '/');

        if ($mount !== '' && ($path === $mount || str_starts_with($path, $mount.'/'))) {
            $path = ltrim(substr($path, strlen($mount)), '/');
        }

        return response()->json([
            'resource' => url('/'.$path),
            'authorization_servers' => [config('mcp.authorization_server') ?? url('/')],
            'scopes_supported' => [Registrar::OAUTH_SCOPE],
        ]);
    }
}
