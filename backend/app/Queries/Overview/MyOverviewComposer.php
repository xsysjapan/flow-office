<?php

namespace App\Queries\Overview;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\Attendance\Queries\MyMonthlyApprovalPendingQuery;
use App\Domain\Attendance\Queries\MyMonthSummaryQuery;
use App\Domain\Attendance\Queries\MyTodayQuery;
use App\Domain\BackOffice\Queries\MyBackOfficeTasksQuery;
use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Domain\Leave\Support\LeaveGrantExpiry;
use App\Domain\Notification\Queries\MyNotificationsQuery;
use App\Domain\Workflow\Queries\MyWorkflowRequestsQuery;
use App\Http\Resources\LeaveBalancePayload;
use App\Models\IntegrationScopeType;
use App\Models\User;
use App\Queries\Leave\MyLeaveBalanceComposer;
use Illuminate\Http\Request;

/**
 * 「自分の情報の総合」(GET /me/overview)の合成。各文脈の読み取りQueryを呼んで1つにまとめる。
 *
 * - ブロックの選択(許可の判定)はここで行う。トークンのability(`*`=フルアクセス)と、
 *   `McpLinkScopePolicy::accessViolations`(Feature・Permission。`allow_unconfigured_catalog`の互換モードも同じ)を使う。
 *   許可の無いブロックはキーごと省略し、`blocks_unavailable` に名前を入れる(理由は区別しない)。
 * - 日付の基準は全て `LeaveGrantExpiry::today()`(利用者のタイムゾーン、無ければ既定)から導く。
 * - 業務の計算は各文脈のQuery・Calculatorに任せ、ここでは合計・件数の組み合わせ(二重計上の除外)だけを行う。
 * - 他の文脈のモデル・テーブルを直接読まない。副作用なし(通知を既読にしない)。
 */
final class MyOverviewComposer
{
    /** ブロック名(`include` の許可値。応答のキーと同じ)。 */
    public const BLOCKS = ['profile', 'today', 'month', 'leave', 'notifications', 'tasks'];

    public function __construct(
        private EffectiveAccessResolver $resolver,
        private McpLinkScopePolicy $scopePolicy,
        private MyTodayQuery $todayQuery,
        private MyMonthSummaryQuery $monthQuery,
        private MyMonthlyApprovalPendingQuery $monthApprovalQuery,
        private MyLeaveBalanceComposer $leaveComposer,
        private MyNotificationsQuery $notificationsQuery,
        private MyWorkflowRequestsQuery $workflowQuery,
        private MyBackOfficeTasksQuery $backOfficeQuery,
    ) {}

    /**
     * @param  list<string>|null  $tokenAbilities  トークンのability。null=フルアクセス(通常のログイン)
     * @param  list<string>|null  $include  取り出すブロック。null=許可のある全ブロック
     * @return array<string, mixed> ブロックのキー(許可のあるもの)と `blocks_unavailable`
     */
    public function compose(User $user, Request $request, ?array $tokenAbilities, ?array $include): array
    {
        $today = LeaveGrantExpiry::today($user);
        $available = array_values(array_filter(
            self::BLOCKS,
            fn (string $block) => $this->isAvailable($user, $block, $tokenAbilities),
        ));
        $requested = $include === null ? self::BLOCKS : array_values(array_intersect(self::BLOCKS, $include));

        $data = [];
        $unavailable = [];
        foreach ($requested as $block) {
            if (! in_array($block, $available, true)) {
                $unavailable[] = $block;

                continue;
            }
            $data[$block] = $this->block($block, $user, $request, $today);
        }
        $data['blocks_unavailable'] = $unavailable;

        return $data;
    }

    /**
     * ブロックごとの必要なスコープ・追加のFeatureで許可を決める(McpLinkScopePolicy と同じ判定)。
     *
     * @param  list<string>|null  $tokenAbilities
     */
    private function isAvailable(User $user, string $block, ?array $tokenAbilities): bool
    {
        [$scope, $extraFeature] = match ($block) {
            'profile' => [IntegrationScopeType::PROFILE_SELF_READ, null],
            'today' => [IntegrationScopeType::ATTENDANCE_SELF_READ, null],
            // 月次の詳細API(/attendance/months)は attendance.timesheet のFeatureも要る(EnsureRouteFeatureAccess)。
            'month' => [IntegrationScopeType::ATTENDANCE_SELF_READ, 'attendance.timesheet'],
            'leave' => [IntegrationScopeType::LEAVE_SELF_READ, null],
            'notifications' => [IntegrationScopeType::NOTIFICATIONS_SELF_READ, null],
            'tasks' => [IntegrationScopeType::TASKS_SELF_READ, null],
        };

        if (! $this->hasAbility($tokenAbilities, $scope)) {
            return false;
        }
        if ($this->scopePolicy->accessViolations($user, [$scope]) !== []) {
            return false;
        }

        return $extraFeature === null || $this->hasFeature($user, $extraFeature);
    }

    /**
     * @param  list<string>|null  $tokenAbilities
     */
    private function hasAbility(?array $tokenAbilities, string $scope): bool
    {
        return $tokenAbilities === null || in_array('*', $tokenAbilities, true) || in_array($scope, $tokenAbilities, true);
    }

    /**
     * Featureの判定。互換モード(allow_unconfigured_catalog)では判定しない(McpLinkScopePolicy・API側と同じ)。
     */
    private function hasFeature(User $user, string $feature): bool
    {
        return config('access_control.allow_unconfigured_catalog', false) || $this->resolver->hasFeature($user, $feature);
    }

    private function block(string $block, User $user, Request $request, string $today): array
    {
        return match ($block) {
            'profile' => [
                'id' => $user->id,
                'name' => $user->name,
                'department' => $user->department,
            ],
            'today' => $this->todayQuery->summary($user, $today)->toArray(),
            'month' => $this->monthQuery->summary($user->id, substr($today, 0, 7))->toArray(),
            'leave' => LeaveBalancePayload::fromComposed($this->leaveComposer->compose($user), $request),
            'notifications' => $this->notificationsQuery->latest($user),
            'tasks' => $this->tasks($user),
        };
    }

    /**
     * 申請・タスクの件数。承認待ちは申請(Workflow)と勤怠の月次承認を合算するが、月次の提出は
     * 同じ月の申請(subject_type=attendance_month)も作るため、同じ月は1回だけ数える。
     * 期限超過は数えない。
     *
     * @return array<string, mixed>
     */
    private function tasks(User $user): array
    {
        $tasks = ['my_requests' => $this->workflowQuery->myRequestCounts($user)];

        if ($this->resolver->hasPermission($user, 'approval.execute')) {
            $workflowPending = $this->workflowQuery->pendingApprovals($user);
            $monthIds = $this->monthApprovalQuery->pendingMonthIds($user);
            $alsoInWorkflow = count(array_intersect($monthIds, $workflowPending['attendance_month_subject_ids']));

            $tasks['approvals_pending_count'] = $workflowPending['count'] + count($monthIds) - $alsoInWorkflow;
        }

        if ($this->hasFeature($user, 'backoffice.tasks') && $this->resolver->permissions($user)->contains('backoffice_task.execute')) {
            $tasks['backoffice_tasks_count'] = $this->backOfficeQuery->openAssignedCount($user);
        }

        return $tasks;
    }
}
