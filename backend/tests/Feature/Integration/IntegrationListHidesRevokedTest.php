<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 停止済みの連携は利用者の連携一覧(GET /users/me/integrations)に出さない(docs/changesets/20261223-hide-revoked-integrations 決定2)。
 * 一覧から消えても、行・`status='revoked'`・`revoked_reason`・イベントは残る(Projectorは削除しない)。
 */
class IntegrationListHidesRevokedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 本人の連携を1つ登録し、そのIDを返す。
     */
    private function registerFor(User $owner, string $name): string
    {
        return $this->actingAs($owner)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => $name,
            'scopes' => [IntegrationScopeType::SCHEDULE_SELF_READ],
        ])->assertCreated()->json('integration.id');
    }

    /**
     * 停止の理由を指定してCommandで停止する(各呼び出し元が記録する理由と同じ経路)。
     */
    private function revokeWithReason(string $integrationId, User $by, string $reason): void
    {
        app(CommandBus::class)->dispatch(new RevokeIntegration(
            integrationId: $integrationId,
            revokedByUserId: $by->id,
            reason: $reason,
        ));
    }

    /**
     * @return array<int, string>
     */
    private function listedIds(User $owner): array
    {
        return collect($this->actingAs($owner)->getJson('/api/users/me/integrations')->assertOk()->json())
            ->pluck('id')
            ->all();
    }

    public function test_a_revoked_integration_is_not_listed_for_any_revocation_reason(): void
    {
        $owner = User::factory()->create();

        foreach (IntegrationRevocationReason::values() as $reason) {
            $id = $this->registerFor($owner, "停止({$reason})");
            $this->revokeWithReason($id, $owner, $reason);

            $this->assertNotContains($id, $this->listedIds($owner), "停止の理由 {$reason} の連携が一覧に出ている");
        }
    }

    public function test_a_revoked_integration_without_a_reason_is_not_listed(): void
    {
        // 理由の項目が無かった時代の停止行(`revoked_reason`がnull)。status='revoked'なので一覧から消える。
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, '旧停止');
        ApplicationIntegration::query()->whereKey($id)->update(['status' => 'revoked', 'revoked_reason' => null]);

        $this->assertNotContains($id, $this->listedIds($owner));
    }

    public function test_an_active_integration_is_listed(): void
    {
        $owner = User::factory()->create();
        $active = $this->registerFor($owner, '有効');

        $this->assertContains($active, $this->listedIds($owner));
    }

    public function test_only_the_owners_rows_are_listed(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ownerActive = $this->registerFor($owner, '本人の有効');
        $ownerRevoked = $this->registerFor($owner, '本人の停止');
        $otherActive = $this->registerFor($other, '他人の有効');
        $otherRevoked = $this->registerFor($other, '他人の停止');
        $this->revokeWithReason($ownerRevoked, $owner, IntegrationRevocationReason::USER);
        $this->revokeWithReason($otherRevoked, $other, IntegrationRevocationReason::USER);

        $this->assertSame([$ownerActive], $this->listedIds($owner));
        $this->assertSame([$otherActive], $this->listedIds($other));
    }

    public function test_the_revoked_row_remains_with_its_status_reason_and_event_after_it_leaves_the_list(): void
    {
        $owner = User::factory()->create();
        $id = $this->registerFor($owner, '停止後も残る');
        $this->revokeWithReason($id, $owner, IntegrationRevocationReason::USER);

        $this->assertNotContains($id, $this->listedIds($owner));

        // Projectorは行を削除しない。status・revoked_reasonは従来どおり記録される。
        $row = ApplicationIntegration::query()->find($id);
        $this->assertNotNull($row);
        $this->assertSame('revoked', $row->status);
        $this->assertSame(IntegrationRevocationReason::USER, $row->revoked_reason);

        // 停止のイベントも残る。
        $events = DB::table('stored_events')
            ->where('event_class', 'application_integration.revoked')
            ->where('aggregate_uuid', $id)
            ->get();
        $this->assertCount(1, $events);
        $this->assertSame(IntegrationRevocationReason::USER, json_decode($events->first()->event_properties, true)['reason']);
    }

    public function test_the_owner_revoking_an_integration_removes_it_from_the_list_at_once(): void
    {
        $owner = User::factory()->create();
        $revoked = $this->registerFor($owner, '本人が停止する');
        $active = $this->registerFor($owner, '残る');
        $this->assertEqualsCanonicalizing([$revoked, $active], $this->listedIds($owner));

        $this->actingAs($owner)->postJson("/api/users/me/integrations/{$revoked}/revoke")
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->assertSame([$active], $this->listedIds($owner));
    }
}
