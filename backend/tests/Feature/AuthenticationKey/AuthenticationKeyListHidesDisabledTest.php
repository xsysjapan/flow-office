<?php

namespace Tests\Feature\AuthenticationKey;

use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 無効化済み(status='disabled')の認証キーは、本人の一覧(GET /users/me/authentication-keys)と
 * 管理者の一覧(GET /users/{user}/authentication-keys)に出さない(docs/changesets/20261224-hide-disabled-authentication-keys 決定1)。
 * 一覧から消えても、行・`status='disabled'`・`disabled_at`・イベントは残る(Projectorは削除しない)。
 * `suspended`は従来どおり出す(決定2)。
 */
class AuthenticationKeyListHidesDisabledTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人として認証キーを1つ登録し、そのIDを返す。
     */
    private function registerFor(User $owner, string $rawKeyValue): string
    {
        return $this->actingAs($owner)->postJson('/api/users/me/authentication-keys', [
            'key_type' => AuthenticationKeyType::NFC_UID,
            'display_name' => "カード({$rawKeyValue})",
            'raw_key_value' => $rawKeyValue,
        ])->assertCreated()->json('id');
    }

    private function disableBy(string $keyId, User $by): void
    {
        $this->actingAs($by)->postJson("/api/authentication-keys/{$keyId}/disable")->assertSuccessful();
    }

    /**
     * @return array<int, string>
     */
    private function listedIdsMine(User $owner): array
    {
        return collect($this->actingAs($owner)->getJson('/api/users/me/authentication-keys')->assertOk()->json())
            ->pluck('id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function listedIdsForUser(User $admin, User $target): array
    {
        return collect($this->actingAs($admin)->getJson("/api/users/{$target->id}/authentication-keys")->assertOk()->json())
            ->pluck('id')
            ->all();
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));

        return $admin;
    }

    public function test_a_disabled_key_is_not_listed_for_the_owner_or_for_an_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'DISABLED-MINE-001');
        $this->assertContains($id, $this->listedIdsMine($owner));

        $this->disableBy($id, $owner);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));
    }

    public function test_a_key_disabled_by_an_administrator_is_not_listed_for_the_owner_or_the_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'DISABLED-BY-ADMIN-001');

        $this->disableBy($id, $admin);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));
    }

    public function test_active_and_suspended_keys_are_listed_and_disabled_ones_are_not(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $active = $this->registerFor($owner, 'ACTIVE-001');
        $suspended = $this->registerFor($owner, 'SUSPENDED-001');
        $disabled = $this->registerFor($owner, 'DISABLED-001');
        // 一時停止(suspended)は再開しうるため一覧に残す(変更セット決定2)。再開のCommandは無いので直接状態を置く。
        AuthenticationKey::query()->whereKey($suspended)->update(['status' => 'suspended']);
        $this->disableBy($disabled, $owner);

        $this->assertEqualsCanonicalizing([$active, $suspended], $this->listedIdsMine($owner));
        $this->assertEqualsCanonicalizing([$active, $suspended], $this->listedIdsForUser($admin, $owner));
    }

    public function test_only_the_owners_rows_are_listed(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = $this->makeAdmin();
        $ownerActive = $this->registerFor($owner, 'OWNER-ACTIVE-001');
        $ownerDisabled = $this->registerFor($owner, 'OWNER-DISABLED-001');
        $otherActive = $this->registerFor($other, 'OTHER-ACTIVE-001');
        $otherDisabled = $this->registerFor($other, 'OTHER-DISABLED-001');
        $this->disableBy($ownerDisabled, $owner);
        $this->disableBy($otherDisabled, $other);

        $this->assertSame([$ownerActive], $this->listedIdsMine($owner));
        $this->assertSame([$otherActive], $this->listedIdsMine($other));
        $this->assertSame([$ownerActive], $this->listedIdsForUser($admin, $owner));
        $this->assertSame([$otherActive], $this->listedIdsForUser($admin, $other));
    }

    public function test_the_disabled_row_remains_with_its_status_disabled_at_and_event_after_it_leaves_the_list(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'REMAINS-001');
        $this->disableBy($id, $owner);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));

        // Projectorは行を削除しない。status・disabled_atは従来どおり記録される。
        $row = AuthenticationKey::query()->find($id);
        $this->assertNotNull($row);
        $this->assertSame('disabled', $row->status);
        $this->assertNotNull($row->disabled_at);

        // 無効化のイベントも残る。
        $events = DB::table('stored_events')
            ->where('event_class', 'authentication_key.disabled')
            ->where('aggregate_uuid', $id)
            ->get();
        $this->assertCount(1, $events);
    }

    public function test_a_disabled_key_leaves_the_list_at_once_and_the_others_remain(): void
    {
        $owner = User::factory()->create();
        $disabled = $this->registerFor($owner, 'AT-ONCE-DISABLED-001');
        $active = $this->registerFor($owner, 'AT-ONCE-ACTIVE-001');
        $this->assertEqualsCanonicalizing([$disabled, $active], $this->listedIdsMine($owner));

        $this->disableBy($disabled, $owner);

        $this->assertSame([$active], $this->listedIdsMine($owner));
    }

    public function test_the_same_key_value_can_be_registered_again_by_the_same_owner_after_disabling(): void
    {
        $owner = User::factory()->create();
        $old = $this->registerFor($owner, 'REREGISTER-SAME-OWNER-001');
        $this->disableBy($old, $owner);

        $new = $this->registerFor($owner, 'REREGISTER-SAME-OWNER-001');

        $this->assertNotSame($old, $new);
        $this->assertSame([$new], $this->listedIdsMine($owner));
    }
}
