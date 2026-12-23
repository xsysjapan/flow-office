<?php

namespace App\Mcp\Support;

/**
 * backend/ が連携を無効化中(403・error_code=integration_disabled)として拒否したことを表す。
 * 連携は失効させない(有効化すれば同じトークンで再開できる)。ツールのエラーは専用の文言で返す。
 */
class BackendIntegrationDisabledException extends BackendApiException
{
    public const MESSAGE = 'この連携は無効化されています。flow-officeの『API・MCP連携』で有効化してください。';

    public function __construct(int $status, mixed $body)
    {
        parent::__construct(self::MESSAGE, $status, $body);
    }
}
