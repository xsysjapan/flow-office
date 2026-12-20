<?php

namespace Tests\Unit\EventSourcing;

use App\Domain\BackOffice\Aggregates\BackOfficeTaskAggregate;
use App\Support\OperationContext;
use App\Support\OperationContextHolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * stored_eventsのmeta_dataへ文脈を合成するリポジトリ(persistの1か所)。
 */
class OperationContextStoredEventRepositoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $metaData  集約が積む既存のメタ(既存キーは上書きされないことを確かめる)
     * @return array<string, mixed>
     */
    private function persistTask(string $uuid, array $metaData = []): array
    {
        BackOfficeTaskAggregate::retrieve($uuid)
            ->create('source', 'src-1', 'task', 'タイトル', null, null, null, $metaData)
            ->persist();

        $row = DB::table('stored_events')->where('aggregate_uuid', $uuid)->firstOrFail();

        return json_decode((string) $row->meta_data, true);
    }

    public function test_without_a_request_context_events_are_recorded_as_system(): void
    {
        $meta = $this->persistTask((string) Str::uuid());

        $this->assertSame('system', $meta['operation_route']);
        $this->assertArrayNotHasKey('integration_id', $meta);
        $this->assertArrayNotHasKey('device_id', $meta);
    }

    public function test_the_current_context_is_recorded_with_only_its_present_keys(): void
    {
        app(OperationContextHolder::class)->set(OperationContext::integration('int-1', 'mcp_client'));

        $meta = $this->persistTask((string) Str::uuid());

        $this->assertSame('integration', $meta['operation_route']);
        $this->assertSame('int-1', $meta['integration_id']);
        $this->assertSame('mcp_client', $meta['integration_client_type']);
        $this->assertArrayNotHasKey('device_id', $meta);
    }

    public function test_existing_meta_keys_are_not_overwritten_and_spatie_keys_are_kept(): void
    {
        app(OperationContextHolder::class)->set(OperationContext::device('dev-1'));

        $meta = $this->persistTask((string) Str::uuid(), [
            'history-normalization' => 'pre-existing',
            'operation_route' => 'custom',
        ]);

        $this->assertSame('pre-existing', $meta['history-normalization']);
        $this->assertSame('custom', $meta['operation_route']);
        $this->assertSame('dev-1', $meta['device_id'], '既存キーのないキーは文脈から補われる');
        $this->assertArrayHasKey('created-at', $meta);
        $this->assertArrayHasKey('aggregate-root-uuid', $meta);
    }

    public function test_clearing_the_context_returns_to_system(): void
    {
        $holder = app(OperationContextHolder::class);
        $holder->set(OperationContext::web());
        $holder->clear();

        $this->assertSame('system', $this->persistTask((string) Str::uuid())['operation_route']);
    }
}
