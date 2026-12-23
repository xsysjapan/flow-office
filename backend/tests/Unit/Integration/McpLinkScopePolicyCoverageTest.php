<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * McpLinkScopePolicyの網羅テスト。スコープを追加したのに LABELS・REQUIRED_* の登録を忘れると、
 * 許可画面のラベルが欠けたり、Feature・Permissionの検証が素通りしたりする。ここで全スコープの登録を固定する。
 * 根拠: docs/changesets/20261221-my-overview-and-leave-coverage/spec.md §4.2(段階2)。
 */
class McpLinkScopePolicyCoverageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Feature・Permissionを要求しないスコープ(意図的に REQUIRED_* へ載せない)。
     * 新しいスコープを足したときは、要求の有無を決めてここか REQUIRED_* のどちらかに登録する。
     *
     * @return array<int, string>
     */
    private function scopesWithoutRequirement(): array
    {
        return [
            IntegrationScopeType::PROFILE_SELF_READ,
            IntegrationScopeType::SCHEDULE_SELF_READ,
            IntegrationScopeType::APPROVER_SEARCH,
            // 段階2で追加。全員が許可できる(通知)。項目ごとの判定は段階3のブロック側。
            IntegrationScopeType::NOTIFICATIONS_SELF_READ,
            // 段階2で追加。スコープ自体は要求しない(申請・タスクの項目ごとに判定する)。
            IntegrationScopeType::TASKS_SELF_READ,
        ];
    }

    /** @return array<string, string> */
    private function constant(string $name): array
    {
        return (new ReflectionClassConstant(McpLinkScopePolicy::class, $name))->getValue();
    }

    public function test_every_catalog_scope_has_a_label(): void
    {
        $labels = $this->constant('LABELS');

        foreach (IntegrationScopeType::values() as $scope) {
            $this->assertArrayHasKey($scope, $labels, "{$scope} にラベルが無い");
        }
    }

    public function test_every_catalog_scope_is_either_required_or_explicitly_unrequired(): void
    {
        $required = array_unique([...array_keys($this->constant('REQUIRED_FEATURES')), ...array_keys($this->constant('REQUIRED_PERMISSIONS'))]);
        $unrequired = $this->scopesWithoutRequirement();

        foreach (IntegrationScopeType::values() as $scope) {
            $this->assertTrue(
                in_array($scope, $required, true) || in_array($scope, $unrequired, true),
                "{$scope} が REQUIRED_* にも要求なしの一覧にも無い(登録漏れ)",
            );
        }
        // 要求なしの一覧に、REQUIRED_* に載っているものが混ざっていない(二重登録の矛盾を防ぐ)。
        $this->assertSame([], array_values(array_intersect($unrequired, $required)));
    }

    public function test_the_new_read_scopes_have_the_agreed_labels_and_are_not_write_scopes(): void
    {
        $labels = $this->constant('LABELS');

        $this->assertSame('自分の通知を閲覧する', $labels[IntegrationScopeType::NOTIFICATIONS_SELF_READ]);
        $this->assertSame('自分の申請・タスクを閲覧する', $labels[IntegrationScopeType::TASKS_SELF_READ]);
        $this->assertFalse(McpLinkScopePolicy::isWrite(IntegrationScopeType::NOTIFICATIONS_SELF_READ));
        $this->assertFalse(McpLinkScopePolicy::isWrite(IntegrationScopeType::TASKS_SELF_READ));
    }

    public function test_the_new_read_scopes_are_described_with_their_labels_and_read_only(): void
    {
        $policy = app(McpLinkScopePolicy::class);

        $items = collect($policy->describe([IntegrationScopeType::NOTIFICATIONS_SELF_READ, IntegrationScopeType::TASKS_SELF_READ]))->keyBy('key');

        $this->assertSame('自分の通知を閲覧する', $items[IntegrationScopeType::NOTIFICATIONS_SELF_READ]['label']);
        $this->assertSame('自分の申請・タスクを閲覧する', $items[IntegrationScopeType::TASKS_SELF_READ]['label']);
        $this->assertFalse($items[IntegrationScopeType::NOTIFICATIONS_SELF_READ]['required']);
        $this->assertFalse($items[IntegrationScopeType::TASKS_SELF_READ]['write']);
    }

    public function test_a_user_without_any_feature_or_permission_is_not_refused_for_the_new_read_scopes(): void
    {
        // 役割の無い利用者(Feature・Permissionを持たない)でも、新スコープの検証は違反にならない(要求なし)。
        $user = User::factory()->create();

        $this->assertSame([], app(McpLinkScopePolicy::class)->accessViolations($user, [
            IntegrationScopeType::NOTIFICATIONS_SELF_READ,
            IntegrationScopeType::TASKS_SELF_READ,
        ]));
    }
}
