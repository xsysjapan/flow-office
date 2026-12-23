<?php

namespace Tests\Feature\AuthenticationKey;

use App\Domain\AuthenticationKey\Commands\DeleteAuthenticationKey;
use App\Domain\AuthenticationKey\Commands\DisableAuthenticationKey;
use App\Domain\AuthenticationKey\Commands\EnableAuthenticationKey;
use App\Domain\AuthenticationKey\Commands\IssueAuthenticationKey;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\AuthenticationKey;
use App\Models\AuthenticationKeyType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 認証キーの状態(active/disabled・deleted_at)は、ReadModelを空にして再生(作り直し)しても同じ内容になること
 * (changeset 20261224-auth-key-disable-enable-delete 決定9・受け入れ条件§5)。
 */
class AuthenticationKeyRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(): array
    {
        return AuthenticationKey::query()->orderBy('id')->get()->map(fn (AuthenticationKey $key) => [
            'id' => (string) $key->id,
            'user_id' => (string) $key->user_id,
            'display_name' => $key->display_name,
            'status' => $key->status,
            'disabled_at' => (string) $key->disabled_at,
            'deleted_at' => (string) $key->deleted_at,
        ])->all();
    }

    public function test_the_status_and_deleted_at_are_the_same_after_a_rebuild(): void
    {
        $bus = app(CommandBus::class);
        $owner = $this->createEventUser('Key Owner');
        $admin = $this->createEventAdmin();

        Carbon::setTestNow('2026-12-01 09:00:00');
        $disabledKey = $bus->dispatch(new IssueAuthenticationKey(
            userId: (string) $owner->id,
            keyType: AuthenticationKeyType::NFC_UID,
            displayName: '無効化後に有効化',
            rawKeyValue: 'REBUILD-ENABLE-001',
            validFrom: null,
            validUntil: null,
            metadata: null,
            registeredByUserId: (string) $owner->id,
        ));
        Carbon::setTestNow('2026-12-02 09:00:00');
        $bus->dispatch(new DisableAuthenticationKey((string) $disabledKey->id, (string) $admin->id));
        Carbon::setTestNow('2026-12-03 09:00:00');
        $bus->dispatch(new EnableAuthenticationKey((string) $disabledKey->id, (string) $owner->id));

        Carbon::setTestNow('2026-12-04 09:00:00');
        $deletedKey = $bus->dispatch(new IssueAuthenticationKey(
            userId: (string) $owner->id,
            keyType: AuthenticationKeyType::NFC_UID,
            displayName: '削除',
            rawKeyValue: 'REBUILD-DELETE-001',
            validFrom: null,
            validUntil: null,
            metadata: null,
            registeredByUserId: (string) $owner->id,
        ));
        Carbon::setTestNow('2026-12-05 09:00:00');
        $bus->dispatch(new DeleteAuthenticationKey((string) $deletedKey->id, (string) $admin->id));
        Carbon::setTestNow();

        $before = $this->snapshot();
        $this->assertCount(2, $before);

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot());

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($before, $this->snapshot(), '繰り返し作り直しても同じ');
    }
}
