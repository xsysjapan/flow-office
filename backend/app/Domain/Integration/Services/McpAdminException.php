<?php

namespace App\Domain\Integration\Services;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;

/**
 * mcpの内部管理APIを呼べなかった・拒否された、の例外(422)。
 *
 * メッセージは固定文言だけ(ヘッダ・シークレット・mcpの応答本文を含めない)。`errorCode`は呼び出し側が
 * 分岐するためのmcpの`error_code`(`client_not_found`・`client_not_editable`等。無ければnull)。
 */
class McpAdminException extends DomainRuleException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
