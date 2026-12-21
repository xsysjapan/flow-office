<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 追加項目(clientId・isClientVerified・claimScopes)を持たない旧イベントを、実際のストアから読み戻せること
 * (changesets/20261220-integration-scope-edit 決定8)。
 */
class ApplicationIntegrationLegacyEventTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_old_registered_event_without_the_new_fields_restores_as_null(): void
    {
        $owner = User::factory()->create();
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal',
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Claude',
            purpose: null,
            personalAccessTokenId: $owner->createToken("連携")->accessToken->id,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ],
            registeredByUserId: $owner->id,
            operationRoute: 'mcp',
            clientId: 'client-1',
            isClientVerified: true,
            claimScopes: [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ],
        )->persist();

        // 追加項目が無かった時代のイベントに書き換える(実ストアのJSONから3項目を除く)。
        $row = DB::table('stored_events')->where('event_class', 'application_integration.registered')->first();
        $payload = json_decode($row->event_properties, true);
        unset($payload['clientId'], $payload['isClientVerified'], $payload['claimScopes']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        $restored = ApplicationIntegrationAggregate::retrieve($uuid);

        $this->assertNull($restored->clientId());
        $this->assertNull($restored->isClientVerified());
        $this->assertNull($restored->claimScopes());
        $this->assertSame(IntegrationClientType::MCP_CLIENT, $restored->clientType());
        $this->assertSame($owner->id, $restored->ownerUserId());
        $this->assertSame([IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ], $restored->scopes());
    }
}
