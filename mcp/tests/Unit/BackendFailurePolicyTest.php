<?php

namespace Tests\Unit;

use App\Mcp\Support\BackendSession;
use App\Mcp\Support\BackendUnreachableException;
use App\Models\McpAuditLog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * backendの失敗の扱いの判定(失効するか・監査に残すパス・到達不能の文言)。失効の判定は
 * BackendSession::needsRevocation の1箇所だけで行うため、ここで表にして確かめる。
 */
class BackendFailurePolicyTest extends TestCase
{
    /** @return array<string, array{int, string, mixed, bool}> */
    public static function revocationCases(): array
    {
        $inactive = ['error_code' => 'account_inactive', 'message' => 'x'];
        $disabled = ['error_code' => 'integration_disabled', 'message' => 'この連携は無効化されています。'];
        $blocked = ['error_code' => 'client_blocked', 'message' => 'このOAuth2クライアントは管理者によってブロックされています。'];

        return [
            '401は失効' => [401, '/attendance/days', ['message' => 'Unauthenticated.'], true],
            '401は/access/me以外でも失効' => [401, '/attendance/months/2026-12', null, true],
            '403 account_inactiveは失効' => [403, '/attendance/clock-in', $inactive, true],
            '403 integration_disabled(機能ルート)は失効しない' => [403, '/attendance/clock-in', $disabled, false],
            '403 integration_disabled(/access/me)も失効しない' => [403, '/access/me', $disabled, false],
            '403 client_blocked(機能ルート)は失効しない' => [403, '/attendance/clock-in', $blocked, false],
            '403 client_blocked(/access/me)も失効しない' => [403, '/access/me', $blocked, false],
            '403 /access/meは失効(error_codeなし)' => [403, '/access/me', ['message' => 'no'], true],
            '403 /access/me(先頭スラッシュなし)も失効' => [403, 'access/me', null, true],
            '403 /access/me以外(機能停止)は失効しない' => [403, '/attendance/clock-in', ['message' => 'この機能は現在利用できません。'], false],
            '403 /users/search(権限不足)は失効しない' => [403, '/users/search', ['message' => 'Invalid ability provided.'], false],
            '403 error_codeが別の値は失効しない' => [403, '/attendance/clock-in', ['error_code' => 'feature_disabled'], false],
            '500は失効しない' => [500, '/access/me', null, false],
            '503は失効しない' => [503, '/attendance/clock-in', null, false],
            '404は失効しない' => [404, '/attendance/days/1', null, false],
        ];
    }

    #[DataProvider('revocationCases')]
    public function test_only_401_account_inactive_and_access_me_403_require_revocation(int $status, string $path, mixed $body, bool $expected): void
    {
        $this->assertSame($expected, BackendSession::needsRevocation($status, $path, $body));
    }

    public function test_the_contract_fixture_for_account_inactive_requires_revocation(): void
    {
        $fixture = ContractFixtures::response('access_me__account_inactive');

        $this->assertSame(403, $fixture['status']);
        $this->assertTrue(BackendSession::needsRevocation($fixture['status'], '/access/me', $fixture['body']));
    }

    public function test_the_contract_fixture_for_integration_disabled_does_not_require_revocation(): void
    {
        // 契約フィクスチャ(backend/tests/Contracts/mcp)の403 integration_disabled。/access/me でも失効しない。
        $fixture = ContractFixtures::response('access_me__integration_disabled');

        $this->assertSame(403, $fixture['status']);
        $this->assertFalse(BackendSession::needsRevocation($fixture['status'], '/access/me', $fixture['body']));
        $this->assertTrue(BackendSession::isLinkStopped($fixture['status'], $fixture['body']));
        $this->assertSame(BackendSession::STOP_INTEGRATION_DISABLED, BackendSession::linkStopReason($fixture['status'], $fixture['body']));
    }

    public function test_the_contract_fixture_for_client_blocked_does_not_require_revocation(): void
    {
        // 契約フィクスチャ(backend/tests/Contracts/mcp)の403 client_blocked。/access/me でも失効しない。
        $fixture = ContractFixtures::response('access_me__client_blocked');

        $this->assertSame(403, $fixture['status']);
        $this->assertFalse(BackendSession::needsRevocation($fixture['status'], '/access/me', $fixture['body']));
        $this->assertTrue(BackendSession::isLinkStopped($fixture['status'], $fixture['body']));
        $this->assertSame(BackendSession::STOP_CLIENT_BLOCKED, BackendSession::linkStopReason($fixture['status'], $fixture['body']));
    }

    public function test_client_blocked_is_a_link_stop_that_does_not_require_revocation(): void
    {
        $body = ['error_code' => 'client_blocked', 'message' => 'x'];

        $this->assertFalse(BackendSession::needsRevocation(403, '/access/me', $body));
        $this->assertFalse(BackendSession::needsRevocation(403, '/attendance/clock-in', $body));
        $this->assertSame(BackendSession::STOP_CLIENT_BLOCKED, BackendSession::linkStopReason(403, $body));
        $this->assertNull(BackendSession::linkStopReason(401, $body));
        $this->assertNull(BackendSession::linkStopReason(500, $body));
    }

    /** @return array<string, array{string, string}> */
    public static function pathCases(): array
    {
        return [
            'IDは{id}' => ['/attendance/days/123', '/attendance/days/{id}'],
            'UUIDは{id}' => ['/attendance/days/0190a1b2-0000-7000-8000-000000000007', '/attendance/days/{id}'],
            '入れ子のIDも{id}' => ['/attendance/days/12/breaks/3', '/attendance/days/{id}/breaks/{id}'],
            'クエリは除く' => ['/users/search?q=太郎&per_page=20', '/users/search'],
            'フラグメントは除く' => ['/auth/me#x', '/auth/me'],
            '年月は残す' => ['/attendance/months/2026-12', '/attendance/months/2026-12'],
            '日付は残す' => ['/attendance/days/2026-12-22', '/attendance/days/2026-12-22'],
            '先頭スラッシュなし' => ['access/me', '/access/me'],
        ];
    }

    #[DataProvider('pathCases')]
    public function test_backend_path_is_normalized_without_ids_or_query(string $raw, string $expected): void
    {
        $this->assertSame($expected, McpAuditLog::normalizeBackendPath($raw));
    }

    public function test_backend_path_is_cut_to_255_characters(): void
    {
        $long = '/'.str_repeat('a', 400);

        $this->assertSame(255, mb_strlen(McpAuditLog::normalizeBackendPath($long)));
        $this->assertNull(McpAuditLog::normalizeBackendPath(null));
    }

    public function test_unreachable_messages_distinguish_probe_reads_and_writes(): void
    {
        $this->assertSame(
            'flow-officeの応答がありません。操作は実行していません。時間をおいて再試行してください。',
            BackendUnreachableException::messageFor('GET', true),
        );
        $this->assertSame(
            'flow-officeの応答がタイムアウトしました。操作は変更していません。再試行できます。',
            BackendUnreachableException::messageFor('GET', false),
        );
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->assertSame(
                'flow-officeの応答がタイムアウトしました。操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。',
                BackendUnreachableException::messageFor($method, false),
            );
        }
    }
}
