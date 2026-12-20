<?php

namespace Tests\Unit\Support;

use App\Support\OperationContext;
use PHPUnit\Framework\TestCase;

class OperationContextTest extends TestCase
{
    public function test_web_context_records_only_the_route(): void
    {
        $this->assertSame(['operation_route' => 'web'], OperationContext::web()->toMetaData());
    }

    public function test_system_context_records_only_the_route(): void
    {
        $this->assertSame(['operation_route' => 'system'], OperationContext::system()->toMetaData());
    }

    public function test_integration_context_records_id_and_client_type_when_present(): void
    {
        $this->assertSame(
            ['operation_route' => 'integration', 'integration_id' => 'int-1', 'integration_client_type' => 'mcp_client'],
            OperationContext::integration('int-1', 'mcp_client')->toMetaData(),
        );
    }

    public function test_integration_context_without_a_row_omits_the_missing_keys(): void
    {
        $this->assertSame(['operation_route' => 'integration'], OperationContext::integration(null, null)->toMetaData());
    }

    public function test_device_context_records_the_device_id(): void
    {
        $this->assertSame(
            ['operation_route' => 'device', 'device_id' => 'dev-1'],
            OperationContext::device('dev-1')->toMetaData(),
        );
    }
}
