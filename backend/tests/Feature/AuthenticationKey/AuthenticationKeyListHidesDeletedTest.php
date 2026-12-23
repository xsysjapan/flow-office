<?php

namespace Tests\Feature\AuthenticationKey;

use App\Domain\AuthenticationKey\Commands\DeleteAuthenticationKey;
use App\Domain\AuthenticationKey\Commands\DisableAuthenticationKey;
use App\Domain\EventSourcing\CommandBus;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 認証キーの一覧(本人: GET /users/me/authentication-keys、管理者: GET /users/{user}/authentication-keys)は、
 * 削除済み(deleted_at)を返さず、無効化済み(status=disabled)は返す(有効化できるため)
 * (docs/changesets/20261224-auth-key-disable-enable-delete 決定5)。
 * 一覧から消えても、行・`deleted_at`・イベントは残る(Projectorは削除しない)。
 */
class AuthenticationKeyListHidesDeletedTest extends TestCase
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

    private function deleteBy(string $keyId, User $by): void
    {
        $this->actingAs($by)->deleteJson("/api/authentication-keys/{$keyId}")->assertNoContent();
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

    public function test_a_disabled_key_is_still_listed_for_the_owner_and_the_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'DISABLED-LISTED-001');

        $this->disableBy($id, $owner);

        $this->assertContains($id, $this->listedIdsMine($owner));
        $this->assertContains($id, $this->listedIdsForUser($admin, $owner));
        $disabled = collect($this->actingAs($owner)->getJson('/api/users/me/authentication-keys')->json())->firstWhere('id', $id);
        $this->assertSame('disabled', $disabled['status']);
    }

    public function test_a_deleted_key_is_not_listed_for_the_owner_or_for_an_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'DELETED-MINE-001');
        $this->assertContains($id, $this->listedIdsMine($owner));

        $this->deleteBy($id, $owner);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));
    }

    public function test_a_key_deleted_by_an_administrator_is_not_listed_for_the_owner_or_the_administrator(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'DELETED-BY-ADMIN-001');

        $this->deleteBy($id, $admin);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));
    }

    public function test_active_and_disabled_keys_are_listed_and_deleted_ones_are_not(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $active = $this->registerFor($owner, 'ACTIVE-001');
        $disabled = $this->registerFor($owner, 'DISABLED-001');
        $deleted = $this->registerFor($owner, 'DELETED-001');
        $this->disableBy($disabled, $owner);
        $this->deleteBy($deleted, $owner);

        $this->assertEqualsCanonicalizing([$active, $disabled], $this->listedIdsMine($owner));
        $this->assertEqualsCanonicalizing([$active, $disabled], $this->listedIdsForUser($admin, $owner));
    }

    public function test_only_the_owners_rows_are_listed(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = $this->makeAdmin();
        $ownerActive = $this->registerFor($owner, 'OWNER-ACTIVE-001');
        $ownerDeleted = $this->registerFor($owner, 'OWNER-DELETED-001');
        $otherActive = $this->registerFor($other, 'OTHER-ACTIVE-001');
        $otherDeleted = $this->registerFor($other, 'OTHER-DELETED-001');
        $this->deleteBy($ownerDeleted, $owner);
        $this->deleteBy($otherDeleted, $other);

        $this->assertSame([$ownerActive], $this->listedIdsMine($owner));
        $this->assertSame([$otherActive], $this->listedIdsMine($other));
        $this->assertSame([$ownerActive], $this->listedIdsForUser($admin, $owner));
        $this->assertSame([$otherActive], $this->listedIdsForUser($admin, $other));
    }

    public function test_the_deleted_row_remains_with_deleted_at_and_its_events_after_it_leaves_the_list(): void
    {
        $owner = User::factory()->create();
        $admin = $this->makeAdmin();
        $id = $this->registerFor($owner, 'REMAINS-001');
        $this->disableBy($id, $owner);
        $this->deleteBy($id, $owner);

        $this->assertNotContains($id, $this->listedIdsMine($owner));
        $this->assertNotContains($id, $this->listedIdsForUser($admin, $owner));

        // Projectorは行を削除しない。deleted_atが記録され、無効化・削除のイベントも残る。
        $row = AuthenticationKey::query()->find($id);
        $this->assertNotNull($row);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame('disabled', $row->status);
        $this->assertNotNull($row->disabled_at);

        foreach (['authentication_key.disabled', 'authentication_key.deleted'] as $eventClass) {
            $this->assertCount(1, DB::table('stored_events')
                ->where('event_class', $eventClass)
                ->where('aggregate_uuid', $id)
                ->get());
        }
    }

    public function test_a_deleted_key_leaves_the_list_at_once_and_the_others_remain(): void
    {
        $owner = User::factory()->create();
        $deleted = $this->registerFor($owner, 'AT-ONCE-DELETED-001');
        $active = $this->registerFor($owner, 'AT-ONCE-ACTIVE-001');
        $this->assertEqualsCanonicalizing([$deleted, $active], $this->listedIdsMine($owner));

        $this->deleteBy($deleted, $owner);

        $this->assertSame([$active], $this->listedIdsMine($owner));
    }

    public function test_the_same_key_value_can_be_registered_again_after_deleting_the_old_one(): void
    {
        $owner = User::factory()->create();
        $old = $this->registerFor($owner, 'REREGISTER-AFTER-DELETE-001');
        $this->deleteBy($old, $owner);

        $new = $this->registerFor($owner, 'REREGISTER-AFTER-DELETE-001');

        $this->assertNotSame($old, $new);
        $this->assertSame([$new], $this->listedIdsMine($owner));
    }

    public function test_a_legacy_suspended_row_is_listed_as_disabled(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, 'LEGACY-SUSPENDED-001');
        // 廃止済みの'suspended'が残っている旧データ(決定8)。無効(disabled)として一覧に返す。
        AuthenticationKey::query()->whereKey($id)->update(['status' => 'suspended']);

        $this->assertContains($id, $this->listedIdsMine($owner));
        $row = collect($this->actingAs($owner)->getJson('/api/users/me/authentication-keys')->json())->firstWhere('id', $id);
        $this->assertSame('disabled', $row['status']);
    }
}
