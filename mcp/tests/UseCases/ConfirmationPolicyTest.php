<?php

namespace Tests\UseCases;

use App\UseCases\Policy\ConfirmationPolicy;
use InvalidArgumentException;
use Tests\TestCase;

class ConfirmationPolicyTest extends TestCase
{
    private const OPERATION = 'submit_monthly_attendance';

    public function test_defaults_to_draft_confirm_when_the_setting_is_absent(): void
    {
        config(['mcp.confirmation' => []]);

        $this->assertTrue((new ConfirmationPolicy)->requiresConfirmedAiFields(self::OPERATION));
    }

    public function test_draft_confirm_requires_confirmed_ai_fields(): void
    {
        config(['mcp.confirmation.submit_monthly_attendance' => 'draft_confirm']);

        $this->assertTrue((new ConfirmationPolicy)->requiresConfirmedAiFields(self::OPERATION));
    }

    public function test_direct_does_not_require_confirmed_ai_fields(): void
    {
        config(['mcp.confirmation.submit_monthly_attendance' => 'direct']);

        $this->assertFalse((new ConfirmationPolicy)->requiresConfirmedAiFields(self::OPERATION));
    }

    public function test_an_unknown_value_is_rejected_instead_of_falling_back(): void
    {
        foreach (['auto', '', 'DIRECT', 'draft-confirm', '1'] as $value) {
            config(['mcp.confirmation.submit_monthly_attendance' => $value]);

            try {
                (new ConfirmationPolicy)->requiresConfirmedAiFields(self::OPERATION);
                $this->fail("不正な値 '{$value}' が受け入れられた");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('mcp.confirmation.submit_monthly_attendance', $e->getMessage());
            }
        }
    }
}
