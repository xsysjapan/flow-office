<?php

namespace App\Domain\Integration\Exceptions;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;

/**
 * ブロック中のOAuth2クライアントの新しい許可の拒否(422)。APIでは既存の`message`に加えて`error_code`(`client_blocked`)を返す(bootstrap/app.php)。
 * 既存連携の呼び出しの403(`client_blocked`。EnsureIntegrationEnabled)と同じ理由コード。
 */
class OAuthClientBlockedException extends DomainRuleException
{
    public const ERROR_CODE = 'client_blocked';

    public const MESSAGE = 'このOAuth2クライアントはブロックされているため、許可できません。管理者に確認してください。';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
