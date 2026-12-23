<?php

namespace Tests\Feature\AuthenticationKey;

use App\Domain\AuthenticationKey\Services\AuthenticationKeyResolver;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 認証キーの無効化・有効化・削除のシナリオ(docs/changesets/20261224-auth-key-disable-enable-delete 決定2〜7・受け入れ条件§5)。
 * 操作はAPI(HTTP)で行い、身元解決(AuthenticationKeyResolver)と一覧・行・イベントまでを確かめる。
 */
class AuthenticationKeyEnableDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function registerFor(User $owner, string $rawKeyValue): string
    {
        return $this->actingAs($owner)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => "カード({$rawKeyValue})",
            'raw_key_value' => $rawKeyValue,
        ])->assertCreated()->json('id');
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));

        return $admin;
    }

    private function disableBy(string $keyId, User $by): void
    {
        $this->actingAs($by)->postJson("/api/authentication-keys/{$keyId}/disable")->assertSuccessful();
    }

    private function enableBy(string $keyId, User $by): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($by)->postJson("/api/authentication-keys/{$keyId}/enable");
    }

    private function deleteBy(string $keyId, User $by): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($by)->deleteJson("/api/authentication-keys/{$keyId}");
    }

    /**
     * 打刻時の身元解決が通るか(通れば true、DomainRuleException で拒否されれば false)。
     */
    private function canIdentify(string $rawKeyValue): bool
    {
        try {
            app(AuthenticationKeyResolver::class)->resolve($rawKeyValue, null);

            return true;
        } catch (DomainRuleException) {
            return false;
        }
    }

    private function countEvents(string $eventClass, string $keyId): int
    {
        return DB::table('stored_events')
            ->where('event_class', $eventClass)
            ->where('aggregate_uuid', $keyId)
            ->count();
    }

    public function test_a_disabled_key_cannot_identify_and_can_be_enabled_to_identify_again(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'ENABLE-001');
        $this->assertTrue($this->canIdentify('ENABLE-001'));

        $this->disableBy($id, $owner);
        $this->assertFalse($this->canIdentify('ENABLE-001'), '無効化中は使えない');

        $this->enableBy($id, $owner)
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('disabled_at', null);

        $this->assertTrue($this->canIdentify('ENABLE-001'), '有効化すると再び使える');
        $this->assertSame('active', AuthenticationKey::query()->find($id)->status);
        $this->assertSame(1, $this->countEvents('authentication_key.enabled', $id));
    }

    public function test_enabling_or_disabling_again_in_the_same_state_records_no_event(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'IDEMPOTENT-001');

        // 既に有効な行を有効化しても、イベントを重ねない(冪等)。
        $this->enableBy($id, $owner)->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame(0, $this->countEvents('authentication_key.enabled', $id));

        $this->disableBy($id, $owner);
        $this->disableBy($id, $owner);
        $this->assertSame(1, $this->countEvents('authentication_key.disabled', $id));

        $this->enableBy($id, $owner)->assertOk();
        $this->enableBy($id, $owner)->assertOk();
        $this->assertSame(1, $this->countEvents('authentication_key.enabled', $id));
    }

    public function test_enabling_is_rejected_while_another_row_with_the_same_value_is_active(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $firstId = $this->registerFor($first, 'SAME-VALUE-001');
        $this->disableBy($firstId, $first);
        // 1人目が無効化されているので、同じ値を2人目が登録できる。
        $secondId = $this->registerFor($second, 'SAME-VALUE-001');

        $this->enableBy($firstId, $first)
            ->assertUnprocessable()
            ->assertJsonPath('message', '同じ認証キーが既に有効です。');

        $this->assertSame('disabled', AuthenticationKey::query()->find($firstId)->status);
        $this->assertSame('active', AuthenticationKey::query()->find($secondId)->status);
        $this->assertTrue($this->canIdentify('SAME-VALUE-001'), '有効な2人目の行は使える');
    }

    public function test_the_same_owner_can_identify_with_the_re_registered_active_row_after_disabling_the_old_one(): void
    {
        $owner = User::factory()->create();
        $old = $this->registerFor($owner, 'SAME-OWNER-REREGISTER-001');
        $this->disableBy($old, $owner);
        $this->assertFalse($this->canIdentify('SAME-OWNER-REREGISTER-001'));

        $new = $this->registerFor($owner, 'SAME-OWNER-REREGISTER-001');

        $this->assertTrue($this->canIdentify('SAME-OWNER-REREGISTER-001'), '有効な再登録の行で身元解決できる');
        $this->assertSame('disabled', AuthenticationKey::query()->find($old)->status);
        $this->assertSame('active', AuthenticationKey::query()->find($new)->status);
    }

    public function test_a_deleted_key_leaves_the_lists_cannot_identify_and_keeps_its_row_and_events(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'DELETE-001');

        $this->deleteBy($id, $owner)->assertNoContent();

        $row = AuthenticationKey::query()->find($id);
        $this->assertNotNull($row, '行は残る');
        $this->assertNotNull($row->deleted_at);
        $this->assertSame(1, $this->countEvents('authentication_key.deleted', $id));
        $this->assertFalse($this->canIdentify('DELETE-001'), '削除後は身元解決に使えない');
        $this->assertNotContains($id, collect($this->actingAs($owner)->getJson('/api/users/me/authentication-keys')->json())->pluck('id')->all());
    }

    public function test_operations_on_a_deleted_key_are_rejected_with_422(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'DELETED-OPS-001');
        $this->deleteBy($id, $owner)->assertNoContent();

        $this->enableBy($id, $owner)->assertUnprocessable();
        $this->actingAs($owner)->postJson("/api/authentication-keys/{$id}/disable")->assertUnprocessable();
        $this->deleteBy($id, $owner)->assertUnprocessable();

        $this->assertSame(0, $this->countEvents('authentication_key.enabled', $id));
        $this->assertSame(0, $this->countEvents('authentication_key.disabled', $id));
        $this->assertSame(1, $this->countEvents('authentication_key.deleted', $id));
    }

    public function test_a_disabled_key_can_be_deleted_and_then_cannot_be_enabled(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'DISABLED-THEN-DELETE-001');
        $this->disableBy($id, $owner);

        $this->deleteBy($id, $owner)->assertNoContent();
        $this->enableBy($id, $owner)->assertUnprocessable();
    }

    public function test_a_deleted_value_can_be_registered_again_and_identifies(): void
    {
        $owner = User::factory()->create();
        $old = $this->registerFor($owner, 'REUSE-001');
        $this->deleteBy($old, $owner)->assertNoContent();

        $new = $this->registerFor($owner, 'REUSE-001');

        $this->assertNotSame($old, $new);
        $this->assertTrue($this->canIdentify('REUSE-001'));
    }

    public function test_the_owner_and_an_administrator_can_operate_but_another_user_cannot(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'PERMISSION-001');

        $this->actingAs($other)->postJson("/api/authentication-keys/{$id}/disable")->assertForbidden();
        $this->actingAs($other)->deleteJson("/api/authentication-keys/{$id}")->assertForbidden();
        $this->assertSame('active', AuthenticationKey::query()->find($id)->status);

        $this->disableBy($id, $owner);
        $this->enableBy($id, $other)->assertForbidden();
        $this->enableBy($id, $admin)->assertOk()->assertJsonPath('status', 'active');
        $this->deleteBy($id, $admin)->assertNoContent();
        $this->assertSame(1, $this->countEvents('authentication_key.deleted', $id));
    }

    public function test_a_legacy_suspended_key_cannot_identify_and_can_be_disabled_without_error(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'LEGACY-USE-001');
        AuthenticationKey::query()->whereKey($id)->update(['status' => 'suspended']);

        $this->assertFalse($this->canIdentify('LEGACY-USE-001'));
        $this->disableBy($id, $owner);
        $this->assertSame('disabled', AuthenticationKey::query()->find($id)->status);
    }
}
