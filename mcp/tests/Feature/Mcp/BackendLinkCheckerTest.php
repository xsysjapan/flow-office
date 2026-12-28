<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\BackendLinkChecker;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * リフレッシュ時の連携の確認(BackendLinkChecker)が、/access/me の refresh_token_policy を返すこと
 * (docs/changesets/20261227-trusted-destination の決定事項12)。
 */
class BackendLinkCheckerTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    /** @return array{mcp_user_id: int, passport_client_id: string} */
    private function linkedUser(): array
    {
        $user = $this->actingAsLinkedUser(['attendance:self:read']);
        $client = McpUserBackendToken::query()->where('mcp_user_id', $user->getKey())->firstOrFail();

        return ['mcp_user_id' => (int) $user->getKey(), 'passport_client_id' => (string) $client->passport_client_id];
    }

    /** /access/me の応答(refresh_token_policy は $body の値のまま載せる。$body が null なら項目なし)。 */
    private function fakeAccessMe(int $status, ?array $body): void
    {
        $this->fakeBackend(['*/access/me' => Http::response($body ?? ['features' => [], 'permissions' => [], 'token_scopes' => []], $status)], replace: true);
    }

    /** @return array<string, array{?string, ?string}> 応答の refresh_token_policy => 期待する値 */
    public static function policyCases(): array
    {
        return [
            'reuse はそのまま reuse' => ['reuse', 'reuse'],
            'rotate はそのまま rotate' => ['rotate', 'rotate'],
            '不明な文字列は rotate(安全側)' => ['whatever', 'rotate'],
            '大文字の REUSE は reuse ではなく rotate' => ['REUSE', 'rotate'],
            '空文字は rotate(安全側)' => ['', 'rotate'],
            'null は null(確認できない)' => [null, null],
        ];
    }

    #[DataProvider('policyCases')]
    public function test_the_policy_in_access_me_is_returned_and_unknown_values_are_rotate(?string $value, ?string $expected): void
    {
        $link = $this->linkedUser();
        $body = ['features' => [], 'permissions' => [], 'token_scopes' => ['attendance:self:read'], 'refresh_token_policy' => $value];
        $this->fakeAccessMe(200, $body);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertTrue($result['valid']);
        $this->assertSame('ok', $result['reason']);
        $this->assertSame($expected, $result['refresh_token_policy']);
    }

    /** @return array<string, array{string, ?string, ?string}> 停止の理由コード, 本文の refresh_token_policy => 期待する値 */
    public static function stopPolicyCases(): array
    {
        return [
            'ブロック中の reuse は reuse' => ['client_blocked', 'reuse', 'reuse'],
            'ブロック中の rotate は rotate' => ['client_blocked', 'rotate', 'rotate'],
            'ブロック中の項目なし(null)は null' => ['client_blocked', null, null],
            '無効化中の reuse は reuse' => ['integration_disabled', 'reuse', 'reuse'],
            '無効化中の rotate は rotate' => ['integration_disabled', 'rotate', 'rotate'],
            '無効化中の null は null' => ['integration_disabled', null, null],
            '無効化中の不明な値は rotate(安全側)' => ['integration_disabled', 'whatever', 'rotate'],
        ];
    }

    #[DataProvider('stopPolicyCases')]
    public function test_a_stopped_link_403_gives_valid_with_the_policy_in_its_body(string $errorCode, ?string $value, ?string $expected): void
    {
        $link = $this->linkedUser();
        $this->fakeAccessMe(403, ['error_code' => $errorCode, 'message' => 'x', 'refresh_token_policy' => $value]);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertTrue($result['valid']);
        $this->assertSame('ok', $result['reason']);
        $this->assertSame($expected, $result['refresh_token_policy']);
    }

    public function test_the_contract_fixture_shapes_of_the_stopped_links_give_their_policy(): void
    {
        $link = $this->linkedUser();

        $blocked = ContractFixtures::response('access_me__client_blocked');
        $this->fakeAccessMe($blocked['status'], $blocked['body']);
        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);
        $this->assertTrue($result['valid']);
        $this->assertSame('reuse', $result['refresh_token_policy']);

        $disabled = ContractFixtures::response('access_me__integration_disabled');
        $this->fakeAccessMe($disabled['status'], $disabled['body']);
        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);
        $this->assertTrue($result['valid']);
        $this->assertNull($result['refresh_token_policy']);
    }

    public function test_a_non_stop_403_on_access_me_revokes_and_does_not_read_the_policy_from_its_body(): void
    {
        // 停止の理由コードでない/access/meの403は従来どおり失効(valid=false)。本文の policy は読まない。
        $link = $this->linkedUser();
        $this->fakeAccessMe(403, ['error_code' => 'feature_disabled', 'message' => 'x', 'refresh_token_policy' => 'reuse']);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertFalse($result['valid']);
        $this->assertSame('backend_check_failed', $result['reason']);
        $this->assertNull($result['refresh_token_policy']);
    }

    public function test_a_response_without_the_policy_item_gives_null(): void
    {
        $link = $this->linkedUser();
        $this->fakeAccessMe(200, ['features' => [], 'permissions' => [], 'token_scopes' => []]);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertTrue($result['valid']);
        $this->assertNull($result['refresh_token_policy']);
    }

    public function test_a_backend_failure_that_does_not_revoke_gives_valid_with_null_policy(): void
    {
        $link = $this->linkedUser();
        $this->fakeAccessMe(500, ['message' => 'boom']);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertTrue($result['valid']);
        $this->assertNull($result['refresh_token_policy']);
    }

    public function test_a_revoking_failure_gives_invalid_with_null_policy(): void
    {
        $link = $this->linkedUser();
        $this->fakeAccessMe(401, ['message' => 'Unauthenticated.']);

        $result = app(BackendLinkChecker::class)->check($link['mcp_user_id'], $link['passport_client_id']);

        $this->assertFalse($result['valid']);
        $this->assertSame('backend_check_failed', $result['reason']);
        $this->assertNull($result['refresh_token_policy']);
    }

    public function test_a_missing_link_gives_invalid_with_null_policy(): void
    {
        $result = app(BackendLinkChecker::class)->check(999999, 'no-such-client');

        $this->assertFalse($result['valid']);
        $this->assertSame('backend_link_missing', $result['reason']);
        $this->assertNull($result['refresh_token_policy']);
    }
}
