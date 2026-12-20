<?php

namespace Tests\Unit\Support;

use App\Support\OperationContext;
use App\Support\OperationContextHolder;
use PHPUnit\Framework\TestCase;

class OperationContextHolderTest extends TestCase
{
    public function test_unset_holder_is_system(): void
    {
        $this->assertSame('system', (new OperationContextHolder)->current()->operationRoute);
    }

    public function test_set_replaces_and_clear_returns_to_system(): void
    {
        $holder = new OperationContextHolder;
        $holder->set(OperationContext::web());
        $this->assertSame('web', $holder->current()->operationRoute);

        $holder->set(OperationContext::device('dev-1'));
        $this->assertSame('dev-1', $holder->current()->deviceId);

        $holder->clear();
        $this->assertSame('system', $holder->current()->operationRoute);
    }
}
