<?php

namespace Tests\Unit\EventSourcing;

use App\Domain\EventSourcing\SensitiveKeyPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SensitiveKeyPolicy の判定規則(docs/03-architecture.md 3.12)。
 * 秘密を示す語・除外(ID・件数・真偽値)・表記の揺れ(camelCase・snake_case・kebab-case)を確かめる。
 */
class SensitiveKeyPolicyTest extends TestCase
{
    public static function sensitiveNames(): array
    {
        return [
            'password' => ['password'],
            'passwordHash' => ['passwordHash'],
            'secret' => ['clientSecret'],
            'token' => ['apiToken'],
            'token snake' => ['access_token'],
            'tokens (list of token values)' => ['revokedTokens'],
            'apiKey' => ['apiKey'],
            'api_key' => ['api_key'],
            'API acronym' => ['APIKey'],
            'privateKey' => ['privateKey'],
            'private_key' => ['private_key'],
            'credential' => ['credential'],
            'otp' => ['otp'],
            'passcode' => ['passcode'],
            'keyHash' => ['keyHash'],
            'key_hash' => ['key_hash'],
            'registeredKeyHash' => ['registeredKeyHash'],
            'qrToken' => ['qrToken'],
            'qr_token' => ['qr_token'],
            'kebab-case' => ['api-key'],
        ];
    }

    #[DataProvider('sensitiveNames')]
    public function test_names_that_reveal_a_secret_are_sensitive(string $name): void
    {
        $this->assertTrue(SensitiveKeyPolicy::isSensitive($name));
    }

    public static function nonSensitiveNames(): array
    {
        return [
            'personalAccessTokenId' => ['personalAccessTokenId'],
            'token_id' => ['token_id'],
            'tokenCount' => ['tokenCount'],
            'token_count' => ['token_count'],
            'isTokenRevoked (boolean)' => ['isTokenRevoked'],
            'hasPassword (boolean)' => ['hasPassword'],
            'authenticationKeyId' => ['authenticationKeyId'],
            'keyType' => ['keyType'],
            'punchedAt' => ['punchedAt'],
            'userId' => ['userId'],
            'correctedPunchId' => ['correctedPunchId'],
            'isTimeSpecified' => ['isTimeSpecified'],
            // 設定の種別(値は rotate・reuse 等。トークンの値ではない)。末尾の単語 policy で秘密を示さない。
            'refreshTokenPolicy (setting)' => ['refreshTokenPolicy'],
            'refresh_token_policy (setting)' => ['refresh_token_policy'],
            'passwordPolicy (setting)' => ['passwordPolicy'],
        ];
    }

    #[DataProvider('nonSensitiveNames')]
    public function test_ids_counts_and_flags_are_not_sensitive(string $name): void
    {
        $this->assertFalse(SensitiveKeyPolicy::isSensitive($name));
    }

    public function test_the_allowlist_is_keyed_by_event_short_name_and_field(): void
    {
        $this->assertTrue(SensitiveKeyPolicy::isAllowed('AuthenticationKeyIssued', 'keyHash'));
        $this->assertTrue(SensitiveKeyPolicy::isAllowed('DeviceAdminSessionStarted', 'registeredKeyHash'));
        $this->assertTrue(SensitiveKeyPolicy::isAllowed('AssetRegistered', 'qrToken'));
        $this->assertTrue(SensitiveKeyPolicy::isAllowed('AssetQrCodeReissued', 'qrToken'));
        $this->assertFalse(SensitiveKeyPolicy::isAllowed('AssetRegistered', 'keyHash'));
        $this->assertFalse(SensitiveKeyPolicy::isAllowed('UnknownEvent', 'qrToken'));
    }
}
