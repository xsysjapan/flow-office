<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveType;
use App\Models\SpecialLeaveType;
use Illuminate\Support\Facades\DB;

/**
 * 特別休暇の種別の前提データを、CreateSpecialLeaveType(Command)で作る(テスト用。行を直接書かない)。
 * 種別のIDは発番されたUUID(文字列)。省略した項目の既定値は CreateSpecialLeaveTypeHandler が決める。
 */
trait CreatesSpecialLeaveTypes
{
    /**
     * @param  array{name?: string, is_active?: bool, requires_grant?: bool}  $attributes
     */
    protected function createSpecialLeaveType(array $attributes = []): SpecialLeaveType
    {
        return app(CommandBus::class)->dispatch(new CreateSpecialLeaveType(
            name: (string) ($attributes['name'] ?? '特別休暇'),
            isActive: $attributes['is_active'] ?? null,
            requiresGrant: $attributes['requires_grant'] ?? null,
        ));
    }

    /**
     * 移行前の旧形式(連番の整数ID)の種別の行を直接書く。種別の移行を確かめるテストだけで使う(通常のテストは createSpecialLeaveType を使う)。
     * 旧形式の行にはイベントが無い(移行の対象になる状態)。
     *
     * @param  array{name?: string, is_active?: bool, requires_grant?: bool}  $attributes
     */
    protected function insertLegacySpecialLeaveTypeRow(array $attributes = [], string $legacyId = '1'): string
    {
        DB::table('special_leave_types')->insert([
            'id' => $legacyId,
            'name' => (string) ($attributes['name'] ?? '特別休暇'),
            'is_active' => $attributes['is_active'] ?? true,
            'requires_grant' => $attributes['requires_grant'] ?? true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $legacyId;
    }
}
