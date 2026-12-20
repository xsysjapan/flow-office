<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Support\PunchInputSource;
use App\Support\OperationContext;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * 打刻の入力元(source・integration_id)の決定。文脈から決まり、申告値を使わないことの業務ルールの単体テスト。
 */
class PunchInputSourceTest extends TestCase
{
    public function test_web_context_is_recorded_as_web_without_integration(): void
    {
        $source = PunchInputSource::from(OperationContext::web(), null);

        $this->assertSame('web', $source->source);
        $this->assertNull($source->integrationId);
    }

    public function test_integration_context_is_recorded_with_its_client_type_and_id(): void
    {
        $source = PunchInputSource::from(OperationContext::integration('int-1', 'mcp_client'), null);

        $this->assertSame('integration:mcp_client', $source->source);
        $this->assertSame('int-1', $source->integrationId);
    }

    public function test_api_client_integration_is_recorded_with_api_client(): void
    {
        $source = PunchInputSource::from(OperationContext::integration('int-2', 'api_client'), null);

        $this->assertSame('integration:api_client', $source->source);
        $this->assertSame('int-2', $source->integrationId);
    }

    public function test_integration_without_client_type_is_recorded_as_integration(): void
    {
        $source = PunchInputSource::from(OperationContext::integration('int-3', null), null);

        $this->assertSame('integration', $source->source);
        $this->assertSame('int-3', $source->integrationId);
    }

    public function test_limited_token_without_integration_row_is_recorded_as_integration_without_id(): void
    {
        $source = PunchInputSource::from(OperationContext::integration(null, null), null);

        $this->assertSame('integration', $source->source);
        $this->assertNull($source->integrationId);
    }

    public function test_device_context_is_recorded_with_the_device_type(): void
    {
        $source = PunchInputSource::from(OperationContext::device('dev-1'), 'android');

        $this->assertSame('device:android', $source->source);
        $this->assertNull($source->integrationId);
    }

    public function test_device_context_without_a_device_type_is_rejected(): void
    {
        $this->expectException(LogicException::class);

        PunchInputSource::from(OperationContext::device('dev-1'), null);
    }

    public function test_system_context_is_recorded_as_system_without_integration(): void
    {
        $source = PunchInputSource::from(OperationContext::system(), null);

        $this->assertSame('system', $source->source);
        $this->assertNull($source->integrationId);
    }
}
