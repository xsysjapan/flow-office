<?php

namespace Database\Seeders;

use App\Domain\Attendance\Commands\CreateCompanyCalendar;
use App\Domain\Attendance\Commands\CreateCompanyCalendarYear;
use App\Domain\Attendance\Commands\CreateWorkStyle;
use App\Domain\Attendance\Commands\GenerateEmployeeCalendarEntries;
use App\Domain\Attendance\Commands\PublishCompanyCalendarYear;
use App\Domain\Attendance\Commands\UpdateCompanyCalendarDays;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\UserManagement\Aggregates\UserAggregate;
use App\Domain\AccessControl\Commands\CreateRoleAssignment;
use App\Domain\UserManagement\Commands\LinkSsoAccount;
use App\Domain\UserManagement\Commands\SetUserHireDate;
use App\Domain\UserManagement\Services\StandardGroupMembershipRecorder;
use App\Models\CompanyCalendar;
use App\Models\EmploymentCategory;
use App\Domain\PaidLeaveSchedule\Commands\CreatePaidLeaveGrantRule;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveGrantRule;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * docs/testing/scenario-tests.md のシナリオを実施するための最小マスタデータを投入する。
 *
 * 前提: DatabaseSeeder (roles / request_types / admin@example.com) が実行済みであること。
 * 何度実行しても壊れないよう、既存データの有無を確認してから作成する(CQRS+ESの対象と
 * なるドメイン(CompanyCalendar/WorkStyle/User/EmployeeCalendarEntry/PaidLeaveGrant/PaidLeaveGrantRule)は
 * 必ずCommand経由でstored_eventsに記録し、マスタ相当のテーブル(EmploymentCategory等)のみfirstOrCreateで直接投入する)。
 *
 * 実行: cd backend && php artisan db:seed --class=ScenarioSeeder
 *
 * 投入するユーザーは mock-oidc/server.js の追加ユーザー(mock-entra-user-004〜009)と
 * entra_user_id・emailを揃えている。モックOIDCでログインすると初回ログインではなく
 * このユーザーとして扱われ、ロール・入社日が設定済みの状態でシナリオを開始できる。
 */
class ScenarioSeeder extends Seeder
{
    public function run(): void
    {
        $commandBus = app(CommandBus::class);

        $admin = $this->linkAdminToMockOidc();

        $month = Carbon::now()->startOfMonth();
        $calendarFrom = $month->copy()->subMonth()->startOfMonth();
        $calendarTo = $month->copy()->addMonth()->endOfMonth();

        $calendar = $this->seedCalendar($commandBus, $admin->id, $month, $calendarFrom, $calendarTo);
        // weekly_scheduled_days/annual_scheduled_daysは付与Schedule/Assessmentドメイン
        // (App\Domain\PaidLeaveSchedule)が通常付与/比例付与の区分判定に用いる所定労働日数
        // (docs/09-usecases-paid-leave.md UC-P011、docs/testing/scenario-tests.md §5-18)。
        // 追加時点でこれらの列を参照する既存のE2Eシナリオ・単体テストは無いため、既存の
        // WorkStyleへの追加は他シナリオの挙動に影響しない(週5日勤務=通常付与想定の値)。
        $punchWorkStyle = $this->seedWorkStyle($commandBus, $admin->id, 'standard_punch', '標準勤務(打刻)', $calendar, weeklyScheduledDays: 5, annualScheduledDays: 245);
        // 伊藤舞(monthly)は週3日勤務の短時間勤務者とし、比例付与区分の想定データとして使う
        // (docs/testing/scenario-tests.md §5-18)。
        $monthlyWorkStyle = $this->seedWorkStyle($commandBus, $admin->id, 'standard_monthly', '標準勤務(月次入力)', $calendar, weeklyScheduledDays: 3, annualScheduledDays: 147);
        $this->seedPaidLeaveGrantRule();

        $users = $this->seedUsers($commandBus);

        // DatabaseSeederの共通グループ構築後にシナリオユーザーを作成するため、
        // 新規ユーザーを全利用者・バックオフィス等へ反映し、実効アクセスも同期する。
        $this->call([
            UserManagementSeeder::class,
            AccessControlSeeder::class,
            ScenarioAccessSeeder::class,
        ]);

        $commandBus->dispatch(new GenerateEmployeeCalendarEntries(
            userId: $users['punch']->id,
            workStyleId: $punchWorkStyle->id,
            from: $calendarFrom->toDateString(),
            to: $calendarTo->toDateString(),
            generatedByUserId: $admin->id,
        ));
        $commandBus->dispatch(new GenerateEmployeeCalendarEntries(
            userId: $users['monthly']->id,
            workStyleId: $monthlyWorkStyle->id,
            from: $calendarFrom->toDateString(),
            to: $calendarTo->toDateString(),
            generatedByUserId: $admin->id,
        ));

        $this->grantPaidLeave($commandBus, $users['punch'], $month);
        $this->grantPaidLeave($commandBus, $users['monthly'], $month);
    }

    /**
     * DatabaseSeederが作成する admin@example.com は、mock有効でなければ entra_user_id が未設定のため、
     * そのままではモックOIDCでログインできない。mock-oidc/server.js の 'mock-entra-admin' エントリと
     * 対応させ、管理者としてもシナリオを実施できるようにする。
     *
     * 連携はLinkSsoAccountコマンド(イベントを記録する)で行う。未連携のときだけ発行する
     * (DatabaseSeederで連携済みなら何もしない)。
     */
    private function linkAdminToMockOidc(): User
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        if ($admin->entra_user_id === null) {
            app(CommandBus::class)->dispatch(new LinkSsoAccount($admin->id, 'mock-entra-admin'));
            $admin->refresh();
        }

        return $admin;
    }

    private function seedCalendar(CommandBus $commandBus, string $adminId, Carbon $month, Carbon $from, Carbon $to): CompanyCalendar
    {
        $calendarName = "{$month->year}年度 シナリオテスト用カレンダー";
        $calendar = CompanyCalendar::query()->where('name', $calendarName)->first();

        if ($calendar === null) {
            $calendar = $commandBus->dispatch(new CreateCompanyCalendar(
                name: $calendarName,
                weekStartsOn: 1,
                fiscalYearStartMonth: 4,
                fiscalYearStartDay: 1,
                createdByUserId: $adminId,
            ));
        }

        $year = $calendar->years()->where('fiscal_year', $month->year)->first();

        if ($year === null) {
            $year = $commandBus->dispatch(new CreateCompanyCalendarYear(
                companyCalendarId: $calendar->id,
                fiscalYear: $month->year,
                startsOn: $from->toDateString(),
                endsOn: $to->toDateString(),
                generatedFrom: 'manual',
                createdByUserId: $adminId,
            ));
        }

        // 土日を法定休日、それ以外を平日として簡易的に登録する(実運用では祝日マスタ等と
        // 突き合わせて個別設定するが、シナリオテスト用の最小データとして割り切る)。
        $days = [];
        $period = $from->copy()->toPeriod($to);
        foreach ($period as $date) {
            $isWeekend = $date->isWeekend();

            $days[] = [
                'date' => $date->toDateString(),
                'day_type' => $isWeekend ? 'legal_holiday' : 'weekday',
                'is_working_day' => ! $isWeekend,
                'is_legal_holiday' => $isWeekend,
                'is_company_holiday' => false,
            ];
        }

        $commandBus->dispatch(new UpdateCompanyCalendarDays(
            companyCalendarYearId: $year->id,
            days: $days,
            updatedByUserId: $adminId,
        ));

        if ($year->status !== 'published') {
            $commandBus->dispatch(new PublishCompanyCalendarYear(
                companyCalendarYearId: $year->id,
                publishedByUserId: $adminId,
            ));
        }

        return $calendar->refresh();
    }

    private function seedWorkStyle(CommandBus $commandBus, string $adminId, string $code, string $name, CompanyCalendar $calendar, ?int $weeklyScheduledDays = null, ?int $annualScheduledDays = null): WorkStyle
    {
        $existing = WorkStyle::query()->where('code', $code)->first();

        if ($existing !== null) {
            return $existing;
        }

        $employmentCategory = EmploymentCategory::query()->firstOrCreate(
            ['code' => EmploymentCategory::REGULAR],
            ['name' => '正社員'],
        );

        return $commandBus->dispatch(new CreateWorkStyle(
            attributes: [
                'code' => $code,
                'name' => $name,
                'employment_category_id' => $employmentCategory->id,
                'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
                'prescribed_daily_minutes' => 480,
                'prescribed_weekly_minutes' => 2400,
                'default_start_time' => '09:00',
                'default_end_time' => '18:00',
                'default_break_minutes' => 60,
                'company_calendar_id' => $calendar->id,
                'is_shift_based' => false,
                'weekly_scheduled_days' => $weeklyScheduledDays,
                'annual_scheduled_days' => $annualScheduledDays,
            ],
            createdByUserId: $adminId,
        ));
    }

    private function seedPaidLeaveGrantRule(): PaidLeaveGrantRule
    {
        $name = '一般社員 標準付与ルール(シナリオテスト用)';

        // 付与方式は入社日基準(周年)にする(付与方式の初期値は年度はじめの一斉付与なので明示する)。
        // 作成はCreatePaidLeaveGrantRuleのCommandで行い、既にあれば作らない(変更セット 20261128-grant-rules-events 論点3)。
        if (! PaidLeaveGrantRule::query()->where('name', $name)->exists()) {
            app(CommandBus::class)->dispatch(new CreatePaidLeaveGrantRule(
                name: $name,
                workStyleId: null,
                minAttendanceRate: 80,
                firstGrantAfterMonths: 6,
                grantCycleMonths: 12,
                grantCycleType: PaidLeaveGrantRule::CYCLE_TYPE_ANNIVERSARY,
                isActive: true,
                steps: [
                    ['continuous_service_months' => 6, 'grant_days' => 10],
                    ['continuous_service_months' => 18, 'grant_days' => 11],
                    ['continuous_service_months' => 30, 'grant_days' => 12],
                ],
            ));
        }

        return PaidLeaveGrantRule::query()->with('steps')->where('name', $name)->firstOrFail();
    }

    /**
     * @return array<string, User>
     */
    private function seedUsers(CommandBus $commandBus): array
    {
        $definitions = [
            'punch' => [
                'entra_user_id' => 'mock-entra-user-004',
                'name' => '高橋 健太',
                'email' => 'kenta.takahashi@example.com',
                'department' => '開発部',
                'job_title' => '一般社員',
                'roles' => [Role::EMPLOYEE],
                'hire_date' => '2023-04-01',
            ],
            'monthly' => [
                'entra_user_id' => 'mock-entra-user-005',
                'name' => '伊藤 舞',
                'email' => 'mai.ito@example.com',
                'department' => '営業部',
                'job_title' => '一般社員',
                'roles' => [Role::EMPLOYEE],
                'hire_date' => '2023-04-01',
            ],
            'approver' => [
                'entra_user_id' => 'mock-entra-user-006',
                'name' => '渡辺 直樹',
                'email' => 'naoki.watanabe@example.com',
                'department' => '開発部',
                'job_title' => 'マネージャー',
                'roles' => [Role::EMPLOYEE, Role::BACKOFFICE_STAFF],
                'hire_date' => '2018-04-01',
            ],
            'accounting_staff' => [
                'entra_user_id' => 'mock-entra-user-007',
                'name' => '小林 誠',
                'email' => 'makoto.kobayashi@example.com',
                'department' => '経理部',
                'job_title' => '経理担当者',
                'roles' => [Role::ACCOUNTING_STAFF],
                'hire_date' => '2019-04-01',
            ],
            'general_affairs_staff' => [
                'entra_user_id' => 'mock-entra-user-008',
                'name' => '中村 恵',
                'email' => 'megumi.nakamura@example.com',
                'department' => '総務部',
                'job_title' => '総務担当者',
                'roles' => [Role::GENERAL_AFFAIRS_STAFF],
                'hire_date' => '2019-04-01',
            ],
            'hr_staff' => [
                'entra_user_id' => 'mock-entra-user-009',
                'name' => '加藤 由美',
                'email' => 'yumi.kato@example.com',
                'department' => '人事部',
                'job_title' => '人事担当者',
                'roles' => [Role::HR_STAFF],
                'hire_date' => '2017-04-01',
            ],
        ];

        $users = [];

        foreach ($definitions as $key => $definition) {
            $existing = User::query()->where('entra_user_id', $definition['entra_user_id'])->first();
            $userId = $existing?->id ?? (string) Str::uuid();

            // department/job_titleは実運用ではMS365同期(UserSyncedFromMs365)でのみ設定される
            // ため、シナリオテスト用ユーザーもMS365同期を経由したものとして同じ集約イベントで
            // 作成する(SyncUsersFromMs365Handlerの1ユーザー分の処理と同じ経路)。
            UserAggregate::retrieve($userId)
                ->syncFromMs365(
                    entraUserId: $definition['entra_user_id'],
                    name: $definition['name'],
                    email: $definition['email'],
                    department: $definition['department'],
                    jobTitle: $definition['job_title'],
                    employmentStatus: 'active',
                    timezone: \App\Models\SystemSetting::current()->default_timezone,
                )
                ->persist();

            foreach ($definition['roles'] as $roleCode) {
                $roleId = Role::query()->where('code', $roleCode)->value('id');
                $scopeType = match ($roleCode) {
                    Role::EMPLOYEE => 'self',
                    Role::BACKOFFICE_STAFF => 'approval_task',
                    default => 'global',
                };
                $assignmentId = Uuid::uuid5(Uuid::NAMESPACE_URL, "scenario-user-role-assignment:{$userId}:{$roleCode}")->toString();
                if (! DB::table('role_assignments')->where('id', $assignmentId)->exists()) {
                    $commandBus->dispatch(new CreateRoleAssignment($assignmentId, 'user', $userId, (int) $roleId, $scopeType, null, false, null, null, null));
                }
            }

            $standardGroupCodes = ['ALL_USERS'];
            if (in_array(Role::HR_STAFF, $definition['roles'], true)) {
                $standardGroupCodes[] = 'HUMAN_RESOURCES_USERS';
            }
            if (array_intersect($definition['roles'], [Role::BACKOFFICE_STAFF, Role::ACCOUNTING_STAFF, Role::GENERAL_AFFAIRS_STAFF, Role::HR_STAFF, Role::ADMIN]) !== []) {
                $standardGroupCodes[] = 'BACKOFFICE_USERS';
            }
            if (in_array(Role::ADMIN, $definition['roles'], true)) {
                $standardGroupCodes[] = 'SYSTEM_ADMINISTRATORS';
            }
            app(StandardGroupMembershipRecorder::class)->add($userId, $standardGroupCodes, $userId);

            $commandBus->dispatch(new SetUserHireDate(
                userId: $userId,
                hireDate: $definition['hire_date'],
                changedByUserId: $userId,
            ));

            $users[$key] = User::query()->findOrFail($userId);
        }

        return $users;
    }

    private function grantPaidLeave(CommandBus $commandBus, User $user, Carbon $month): void
    {
        $grantedOn = $month->copy()->startOfMonth();

        $alreadyGranted = PaidLeaveGrant::query()
            ->where('user_id', $user->id)
            ->whereDate('granted_on', $grantedOn->toDateString())
            ->exists();

        if ($alreadyGranted) {
            return;
        }

        $commandBus->dispatch(new GrantPaidLeave(
            userId: $user->id,
            grantedOn: $grantedOn->toDateString(),
            expiresOn: $grantedOn->copy()->addYears(2)->toDateString(),
            grantedDays: 10.0,
            grantReason: 'シナリオテスト用 初期付与',
        ));
    }
}
