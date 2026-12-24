<?php

namespace App\Models;

/**
 * integration_scopes.scope。個人API/MCP連携に許可できるスコープの固定一覧
 * (docs/25-usecases-integrations-mcp.md UC-I002「個人連携の権限」)。他人の勤怠閲覧・登録・
 * 代理打刻、勤怠承認、月次締め、組織設定変更、端末管理、認証キーの管理者操作は含めない。
 */
final class IntegrationScopeType
{
    /**
     * 「自分は誰か」を確認できる最低限のスコープ。他のツール(get_my_work_schedule等が
     * 対象ユーザーIDを得るために必要)の前提となるため、連携登録時に選択したスコープに
     * 関わらず常に付与する(RegisterIntegrationHandler参照)。
     */
    public const PROFILE_SELF_READ = 'profile:self:read';

    public const ATTENDANCE_SELF_READ = 'attendance:self:read';

    public const ATTENDANCE_SELF_CLOCK = 'attendance:self:clock';

    public const ATTENDANCE_SELF_DRAFT = 'attendance:self:draft';

    public const ATTENDANCE_SELF_UPDATE = 'attendance:self:update';

    public const ATTENDANCE_SELF_VALIDATE = 'attendance:self:validate';

    public const ATTENDANCE_SELF_SUBMIT = 'attendance:self:submit';

    /** 自分の打刻の訂正・削除(時刻指定の打刻を含む)。更新系。 */
    public const ATTENDANCE_SELF_PUNCH_CORRECT = 'attendance:self:punch_correct';

    public const LEAVE_SELF_READ = 'leave:self:read';

    public const LEAVE_SELF_CREATE = 'leave:self:create';

    public const SCHEDULE_SELF_READ = 'schedule:self:read';

    public const REPORT_SELF_IMPORT = 'report:self:import';

    /**
     * 承認者候補の検索(GET /users/search のみ)。承認権限を持つ社員を探すための参照系スコープ。
     * 必須のFeature・Permissionは設けない(検索の可否は既存の`/users/search`の仕様に従う)。
     */
    public const APPROVER_SEARCH = 'approver:search';

    /** 自分の通知の参照(Feature・Permissionの要求は無し=全員)。更新系ではない。 */
    public const NOTIFICATIONS_SELF_READ = 'notifications:self:read';

    /**
     * 自分の申請・タスクの参照(自分の申請の状況・承認待ちの件数・担当バックオフィスタスクの件数)。
     * スコープ自体のFeature・Permissionは要求しない(項目ごとの判定は各ブロックで行う)。更新系ではない。
     */
    public const TASKS_SELF_READ = 'tasks:self:read';

    /** 自分が承認者の申請の閲覧(承認待ち一覧・詳細)。参照系。 */
    public const APPROVALS_SELF_READ = 'approvals:self:read';

    /** 自分が承認者の申請の承認・差戻し・却下。更新系(承認は取り消せない。原則13)。 */
    public const APPROVALS_SELF_DECIDE = 'approvals:self:decide';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [
            self::PROFILE_SELF_READ,
            self::ATTENDANCE_SELF_READ, self::ATTENDANCE_SELF_CLOCK, self::ATTENDANCE_SELF_DRAFT,
            self::ATTENDANCE_SELF_UPDATE, self::ATTENDANCE_SELF_VALIDATE, self::ATTENDANCE_SELF_SUBMIT,
            self::ATTENDANCE_SELF_PUNCH_CORRECT,
            self::LEAVE_SELF_READ, self::LEAVE_SELF_CREATE, self::SCHEDULE_SELF_READ, self::REPORT_SELF_IMPORT,
            self::APPROVER_SEARCH,
            self::NOTIFICATIONS_SELF_READ, self::TASKS_SELF_READ,
            self::APPROVALS_SELF_READ, self::APPROVALS_SELF_DECIDE,
        ];
    }
}
