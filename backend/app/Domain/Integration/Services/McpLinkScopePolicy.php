<?php

namespace App\Domain\Integration\Services;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\Integration\Support\ApplicationClientState;
use App\Models\IntegrationScopeType;
use App\Models\User;

/**
 * MCP連携(承認ページ)で許可するスコープの判定。許可画面の項目(日本語ラベル・必須・更新系)と、
 * 許可できるスコープの検証(claimsの範囲・必須・信頼していないOAuth2クライアントの更新系・本人のPermissionの範囲)を持つ。
 * ラベルは`mcp/`の`config/mcp.php`と同じ文言にする(インターフェース契約)。
 */
class McpLinkScopePolicy
{
    /** 参照系以外(更新系)のスコープ。 */
    public const WRITE_SCOPES = [
        IntegrationScopeType::ATTENDANCE_SELF_CLOCK,
        IntegrationScopeType::ATTENDANCE_SELF_DRAFT,
        IntegrationScopeType::ATTENDANCE_SELF_UPDATE,
        IntegrationScopeType::ATTENDANCE_SELF_VALIDATE,
        IntegrationScopeType::ATTENDANCE_SELF_SUBMIT,
        IntegrationScopeType::ATTENDANCE_SELF_PUNCH_CORRECT,
        IntegrationScopeType::LEAVE_SELF_CREATE,
        IntegrationScopeType::REPORT_SELF_IMPORT,
        IntegrationScopeType::APPROVALS_SELF_DECIDE,
    ];

    /** スコープ→(必要なPermission。本人の範囲)。無いスコープはAPI側にPermission判定が無い。 */
    private const REQUIRED_PERMISSIONS = [
        IntegrationScopeType::ATTENDANCE_SELF_READ => 'attendance.read',
        IntegrationScopeType::REPORT_SELF_IMPORT => 'attendance.read',
        IntegrationScopeType::ATTENDANCE_SELF_CLOCK => 'attendance.update',
        IntegrationScopeType::ATTENDANCE_SELF_DRAFT => 'attendance.update',
        IntegrationScopeType::ATTENDANCE_SELF_UPDATE => 'attendance.update',
        IntegrationScopeType::ATTENDANCE_SELF_VALIDATE => 'attendance.update',
        IntegrationScopeType::ATTENDANCE_SELF_SUBMIT => 'attendance.update',
        IntegrationScopeType::ATTENDANCE_SELF_PUNCH_CORRECT => 'attendance.update',
        IntegrationScopeType::APPROVALS_SELF_READ => 'approval.execute',
        IntegrationScopeType::APPROVALS_SELF_DECIDE => 'approval.execute',
    ];

    /*
     * NOTIFICATIONS_SELF_READ・TASKS_SELF_READ は意図的に REQUIRED_PERMISSIONS・REQUIRED_FEATURES に載せない
     * (スコープ自体は全員が許可できる。項目ごとの判定はブロック側で行う)。`McpLinkScopePolicyCoverageTest` で固定する。
     */

    /** スコープ→必要なFeature(各APIの`feature.route`の対応。EnsureRouteFeatureAccessと同じ)。 */
    private const REQUIRED_FEATURES = [
        IntegrationScopeType::ATTENDANCE_SELF_READ => 'attendance.entry',
        IntegrationScopeType::REPORT_SELF_IMPORT => 'attendance.entry',
        IntegrationScopeType::ATTENDANCE_SELF_CLOCK => 'attendance.clock',
        IntegrationScopeType::ATTENDANCE_SELF_DRAFT => 'attendance.entry',
        IntegrationScopeType::ATTENDANCE_SELF_UPDATE => 'attendance.entry',
        IntegrationScopeType::ATTENDANCE_SELF_VALIDATE => 'attendance.entry',
        IntegrationScopeType::ATTENDANCE_SELF_SUBMIT => 'attendance.timesheet',
        IntegrationScopeType::LEAVE_SELF_READ => 'paid_leave.requests',
        IntegrationScopeType::LEAVE_SELF_CREATE => 'paid_leave.requests',
        IntegrationScopeType::ATTENDANCE_SELF_PUNCH_CORRECT => 'attendance.entry',
        IntegrationScopeType::APPROVALS_SELF_READ => 'workflow.requests',
        IntegrationScopeType::APPROVALS_SELF_DECIDE => 'workflow.requests',
    ];

    /*
     * 表示名は docs/changesets/20261221-ui-polish-wizard-warnings-labels/spec.md §1.3 の統一表が正
     * (mcp/config/mcp.php・frontend integrationScopes.ts と一字一句同じ。McpScopeCatalogMatchesTest で固定する)。
     * 「(常に許可)」等の付記は表示名に含めず、必須は `required` で表す。
     */
    private const LABELS = [
        IntegrationScopeType::PROFILE_SELF_READ => '自分のプロフィールを閲覧する',
        IntegrationScopeType::ATTENDANCE_SELF_READ => '自分の勤怠を閲覧する',
        IntegrationScopeType::ATTENDANCE_SELF_CLOCK => '自分の打刻を行う',
        IntegrationScopeType::ATTENDANCE_SELF_DRAFT => '自分の月次勤怠下書きを作成・編集する',
        IntegrationScopeType::ATTENDANCE_SELF_UPDATE => '自分の日次勤怠を編集する',
        IntegrationScopeType::ATTENDANCE_SELF_VALIDATE => '自分の月次勤怠下書きを検証する',
        IntegrationScopeType::ATTENDANCE_SELF_SUBMIT => '自分の月次勤怠を提出する',
        IntegrationScopeType::LEAVE_SELF_READ => '自分の休暇(有給・特別休暇・代休)を閲覧する',
        IntegrationScopeType::ATTENDANCE_SELF_PUNCH_CORRECT => '自分の打刻を訂正・削除する',
        IntegrationScopeType::LEAVE_SELF_CREATE => '自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する',
        IntegrationScopeType::APPROVALS_SELF_READ => '自分が承認者の申請を閲覧する',
        IntegrationScopeType::APPROVALS_SELF_DECIDE => '自分が承認者の申請を承認・差戻し・却下する',
        IntegrationScopeType::SCHEDULE_SELF_READ => '自分の勤務予定を閲覧する',
        IntegrationScopeType::REPORT_SELF_IMPORT => '作業報告書を取り込む',
        IntegrationScopeType::APPROVER_SEARCH => '承認者候補(氏名・所属)を検索する',
        IntegrationScopeType::NOTIFICATIONS_SELF_READ => '自分の通知を閲覧する',
        IntegrationScopeType::TASKS_SELF_READ => '自分の申請・タスクを閲覧する',
    ];

    public function __construct(private readonly EffectiveAccessResolver $resolver) {}

    public static function isWrite(string $scope): bool
    {
        return in_array($scope, self::WRITE_SCOPES, true);
    }

    /**
     * 許可画面に出す項目(claimsの`scopes`のうち、連携で許可できるスコープ)。
     *
     * @param  array<int, string>  $claimScopes
     * @return array<int, array{key: string, label: string, required: bool, write: bool}>
     */
    public function describe(array $claimScopes): array
    {
        $items = [];
        foreach (IntegrationScopeType::values() as $scope) {
            if (! in_array($scope, $claimScopes, true)) {
                continue;
            }
            $items[] = [
                'key' => $scope,
                'label' => self::LABELS[$scope] ?? $scope,
                'required' => $scope === IntegrationScopeType::PROFILE_SELF_READ,
                'write' => self::isWrite($scope),
            ];
        }

        return $items;
    }

    /**
     * 要求スコープの違反を`[メッセージ]`で返す(違反が無ければ空)。
     *
     * @param  array<int, string>  $requested
     * @param  array<int, string>  $claimScopes
     * @return array<int, string>
     */
    public function violations(User $user, array $requested, array $claimScopes, ApplicationClientState $client): array
    {
        $errors = [];

        if (! in_array(IntegrationScopeType::PROFILE_SELF_READ, $requested, true)) {
            $errors[] = IntegrationScopeType::PROFILE_SELF_READ.'は常に必要です。';
        }

        $outOfClaims = array_diff($requested, $claimScopes);
        if ($outOfClaims !== []) {
            $errors[] = '要求の範囲外のスコープが含まれています: '.implode(', ', $outOfClaims);
        }

        $unknown = array_diff($requested, IntegrationScopeType::values());
        if ($unknown !== []) {
            $errors[] = '許可されていないスコープが含まれています: '.implode(', ', $unknown);
        }

        // 更新系は、信頼済み(`stateOf`。ブロック中は信頼の状態にかかわらず不可)のOAuth2クライアントにだけ許可できる。
        if (! $client->mayGrantWrite()) {
            $writes = array_values(array_filter($requested, fn (string $scope) => self::isWrite($scope)));
            if ($writes !== []) {
                $errors[] = '信頼していないOAuth2クライアントには更新系のスコープを許可できません: '.implode(', ', $writes);
            }
        }

        $errors = [...$errors, ...$this->accessViolations($user, $requested)];

        return $errors;
    }

    /**
     * 本人のFeature・Permissionの範囲外のスコープを`[メッセージ]`で返す(違反が無ければ空)。
     * 連携の許可の新規登録(`violations`)と、許可する操作の拡大(IntegrationScopeChangePolicy)で共通に使う。
     *
     * @param  array<int, string>  $requested
     * @return array<int, string>
     */
    public function accessViolations(User $user, array $requested): array
    {
        $denied = [];
        // Featureの検証は、API側(`feature.route`)と同じく、アクセス制御カタログ未設定の互換モードでは行わない。
        $checkFeatures = ! config('access_control.allow_unconfigured_catalog', false);
        foreach ($requested as $scope) {
            $feature = self::REQUIRED_FEATURES[$scope] ?? null;
            if ($checkFeatures && $feature !== null && ! $this->resolver->hasFeature($user, $feature)) {
                $denied[] = $scope;

                continue;
            }
            $permission = self::REQUIRED_PERMISSIONS[$scope] ?? null;
            if ($permission !== null && ! $this->resolver->hasPermission($user, $permission, null, $user->id)) {
                $denied[] = $scope;
            }
        }
        if ($denied !== []) {
            return ['あなたの権限の範囲外のスコープが含まれています: '.implode(', ', $denied)];
        }

        return [];
    }
}
