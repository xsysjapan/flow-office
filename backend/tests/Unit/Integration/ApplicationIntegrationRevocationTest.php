<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * 連携の停止(Aggregate)の業務ルール: 冪等(二重の停止を記録しない)・理由の保持・旧イベント(理由なし)の読み戻し
 * (changesets/20261223-integration-revocation-sync 決定6・1''・7')。
 */
class ApplicationIntegrationRevocationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 有効な連携を1つ登録して、そのIDを返す。
     */
    private function registeredIntegration(User $owner): string
    {
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal',
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::API_CLIENT,
            clientName: 'API',
            purpose: null,
            personalAccessTokenId: $owner->createToken('連携')->accessToken->id,
            scopes: [],
            registeredByUserId: $owner->id,
        )->persist();

        return $uuid;
    }

    public function test_revoking_records_the_reason_and_applies_it(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);

        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::ACCOUNT_INACTIVE)->persist();

        $restored = ApplicationIntegrationAggregate::retrieve($uuid);
        $this->assertSame('revoked', $restored->status());
        $this->assertSame(IntegrationRevocationReason::ACCOUNT_INACTIVE, $restored->revokedReason());

        $row = DB::table('stored_events')->where('event_class', 'application_integration.revoked')->firstOrFail();
        $this->assertSame(IntegrationRevocationReason::ACCOUNT_INACTIVE, json_decode($row->event_properties, true)['reason']);
    }

    public function test_revoking_an_already_revoked_integration_records_nothing(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::USER)->persist();

        $again = ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::ACCOUNT_INACTIVE);

        $this->assertSame([], $again->getRecordedEvents());
        $again->persist();
        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
        // 最初の理由が残る(後から別の理由で上書きしない)。
        $this->assertSame(IntegrationRevocationReason::USER, ApplicationIntegrationAggregate::retrieve($uuid)->revokedReason());
    }

    public function test_an_unknown_reason_is_rejected_without_recording(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);

        $this->expectException(InvalidArgumentException::class);
        try {
            ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, 'free text');
        } finally {
            $this->assertSame(0, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
        }
    }

    public function test_an_old_revoked_event_without_a_reason_restores_as_null(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::USER)->persist();

        // 理由の項目が無かった時代のイベントに書き換える(実ストアのJSONから`reason`を除く)。
        $row = DB::table('stored_events')->where('event_class', 'application_integration.revoked')->first();
        $payload = json_decode($row->event_properties, true);
        unset($payload['reason']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        $restored = ApplicationIntegrationAggregate::retrieve($uuid);

        $this->assertSame('revoked', $restored->status());
        $this->assertNull($restored->revokedReason());
    }

    public function test_every_defined_reason_is_accepted(): void
    {
        $owner = User::factory()->create();

        foreach (IntegrationRevocationReason::values() as $reason) {
            $uuid = $this->registeredIntegration($owner);
            ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, $reason)->persist();

            $this->assertSame($reason, ApplicationIntegrationAggregate::retrieve($uuid)->revokedReason());
        }
    }
}
