<?php

namespace App\Mcp\Support;

use App\Models\McpUserBackendToken;
use Throwable;

/**
 * リフレッシュ時の確認: そのユーザー×クライアントのbackend連携が今も有効か。
 * backendが401/403を返したら失効して false。保存行が無い場合も false(再接続が必要)。
 * 5xx・タイムアウトなど判断できないときは true(次のツール呼び出し時に再確認される)。
 */
class BackendLinkChecker
{
    public function __construct(private readonly TokenRevoker $revoker) {}

    public function stillValid(int $mcpUserId, string $passportClientId): bool
    {
        $link = McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->first();

        if ($link === null) {
            return false;
        }

        try {
            (new BackendApiClient($link->getPlainToken()))->get('/access/me');
        } catch (BackendApiException $e) {
            if (in_array($e->status, [401, 403], true)) {
                $this->revoker->revoke($mcpUserId, $passportClientId);

                return false;
            }
        } catch (Throwable) {
            // 接続失敗・タイムアウト等は失効させない。
        }

        return true;
    }
}
