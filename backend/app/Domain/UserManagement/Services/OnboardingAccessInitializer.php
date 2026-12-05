<?php

namespace App\Domain\UserManagement\Services;

use Database\Seeders\AccessControlSeeder;
use Database\Seeders\PaidLeaveGrantPolicySeeder;
use Database\Seeders\PaidLeaveGrantRuleSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Support\Facades\DB;

final class OnboardingAccessInitializer
{
    public function initialize(): void
    {
        DB::transaction(function (): void {
            app(RoleSeeder::class)->run();
            app(UserManagementSeeder::class)->run();
            app(AccessControlSeeder::class)->run();
            // 本番の新規導入では、初期の法定の表と全社の有給付与ルールをCommandで作る(マイグレーションでは作らない)。
            app(PaidLeaveGrantPolicySeeder::class)->run();
            app(PaidLeaveGrantRuleSeeder::class)->run();
        });
    }
}
