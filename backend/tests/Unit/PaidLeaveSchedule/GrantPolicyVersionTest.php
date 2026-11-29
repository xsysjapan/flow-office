<?php

namespace Tests\Unit\PaidLeaveSchedule;

use App\Domain\PaidLeaveSchedule\Support\GrantPolicyVersion;
use PHPUnit\Framework\TestCase;

/**
 * 法定付与表の版の採番(最大+1。`v<数値>`が無ければ版の数+1)。業務ルールなので単体で直接呼ぶ。
 */
class GrantPolicyVersionTest extends TestCase
{
    public function test_the_first_version_is_v1(): void
    {
        $this->assertSame('v1', GrantPolicyVersion::next([]));
    }

    public function test_the_next_version_is_the_maximum_number_plus_one(): void
    {
        $this->assertSame('v2', GrantPolicyVersion::next(['v1']));
        $this->assertSame('v4', GrantPolicyVersion::next(['v1', 'v3', 'v2']));
    }

    public function test_duplicated_versions_are_counted_once(): void
    {
        $this->assertSame('v3', GrantPolicyVersion::next(['v1', 'v1', 'v2', 'v2']));
    }

    public function test_versions_without_a_number_fall_back_to_the_count_plus_one(): void
    {
        $this->assertSame('v3', GrantPolicyVersion::next(['legacy', 'other']));
    }
}
