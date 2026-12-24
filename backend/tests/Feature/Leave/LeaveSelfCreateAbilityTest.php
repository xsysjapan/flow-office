<?php

namespace Tests\Feature\Leave;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 限定トークンの休暇の書き込み(申請・取消)は`leave:self:create`で通り、`leave:self:read`だけでは403のままであること
 * (変更セット 20261224-mcp-leave-requests 決定5)。本文は空にして、認可の通過は422(検証)で確かめる。
 */
class LeaveSelfCreateAbilityTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private static function createPaths(): array
    {
        return [
            '/api/special-leave/requests',
            '/api/special-leave/requests/workflow',
            '/api/compensatory-leave/requests',
            '/api/compensatory-leave/requests/workflow',
            '/api/shift-swap/requests',
            '/api/shift-swap/requests/workflow',
        ];
    }

    public function test_leave_creation_is_forbidden_with_only_leave_self_read(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['leave:self:read', 'profile:self:read']);

        foreach (self::createPaths() as $path) {
            $this->postJson($path, [])->assertForbidden();
        }
    }

    public function test_leave_creation_passes_the_ability_with_leave_self_create(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['leave:self:create', 'profile:self:read']);

        foreach (self::createPaths() as $path) {
            // 認可は通り、本文の検証で422になる(403ではない)。
            $this->postJson($path, [])->assertUnprocessable();
        }
    }
}
