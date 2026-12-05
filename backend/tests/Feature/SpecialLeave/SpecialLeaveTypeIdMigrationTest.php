<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 特別休暇の種別の主キーと、種別IDを持つ表の列を文字列(UUID)にするマイグレーションの確認
 * (変更セット 20261129-special-leave-type-events 論点2)。
 * 既存の行の値('1')は残り、子の外部キーも切れないこと。attendance_day_leaves の列は nullable のまま。
 * データの補正(UUIDへの書き換え)はマイグレーションでは行わない(運用コマンドで行う)。
 */
class SpecialLeaveTypeIdMigrationTest extends TestCase
{
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_29_000070_change_special_leave_type_ids_to_uuid.php';

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    /** @return array<string, mixed> */
    private function column(string $table, string $column): array
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return $definition;
            }
        }

        $this->fail("{$table}.{$column} が見つからない");
    }

    /** @return list<string> 表 => 外部キーの参照先 */
    private function referencesTypes(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->filter(fn (array $fk) => $fk['columns'] === ['special_leave_type_id'] && $fk['foreign_table'] === 'special_leave_types')
            ->values()
            ->all();
    }

    public function test_the_type_ids_become_strings_and_the_existing_values_are_kept(): void
    {
        // 旧の型(bigint)に戻し、旧の値(連番)の種別と、それを参照する付与ルールを入れてから、このマイグレーションを流す。
        $this->migration()->down();

        $legacyTypeId = DB::table('special_leave_types')->insertGetId([
            'name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('special_leave_grant_rules')->insert([
            'id' => (string) Str::uuid(), 'special_leave_type_id' => $legacyTypeId, 'name' => '旧の付与ルール', 'work_style_id' => null,
            'min_attendance_rate' => 80, 'first_grant_after_months' => 0, 'grant_cycle_months' => 12,
            'expires_after_months' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->up();

        $this->assertSame('1', (string) DB::table('special_leave_types')->value('id'));
        $this->assertSame((string) $legacyTypeId, DB::table('special_leave_grant_rules')->value('special_leave_type_id'));
        $this->assertSame('慶弔休暇', DB::table('special_leave_types')->where('id', (string) $legacyTypeId)->value('name'));

        foreach ([
            ['special_leave_types', 'id'],
            ['special_leave_grant_rules', 'special_leave_type_id'],
            ['special_leave_requests', 'special_leave_type_id'],
            ['special_leave_grants', 'special_leave_type_id'],
            ['attendance_special_leave_shortages', 'special_leave_type_id'],
            ['attendance_day_leaves', 'special_leave_type_id'],
        ] as [$table, $column]) {
            $this->assertNotContains(strtolower((string) $this->column($table, $column)['type_name']), ['integer', 'bigint', 'int', 'unsigned big int'], "{$table}.{$column}");
        }
    }

    public function test_the_nullable_leave_type_column_stays_nullable(): void
    {
        $this->assertTrue((bool) $this->column('attendance_day_leaves', 'special_leave_type_id')['nullable']);
        $this->assertFalse((bool) $this->column('attendance_special_leave_shortages', 'special_leave_type_id')['nullable']);
        $this->assertFalse((bool) $this->column('special_leave_grant_rules', 'special_leave_type_id')['nullable']);
    }

    public function test_the_foreign_keys_to_the_types_are_back_after_the_migration(): void
    {
        $this->assertNotEmpty($this->referencesTypes('special_leave_grant_rules'));
        $this->assertNotEmpty($this->referencesTypes('special_leave_requests'));
        $this->assertNotEmpty($this->referencesTypes('special_leave_grants'));
    }

    public function test_a_reference_to_a_missing_type_is_still_rejected(): void
    {
        $this->expectException(QueryException::class);

        DB::table('special_leave_grant_rules')->insert([
            'id' => (string) Str::uuid(), 'special_leave_type_id' => (string) Str::uuid(), 'name' => '存在しない種別', 'work_style_id' => null,
            'min_attendance_rate' => 80, 'first_grant_after_months' => 0, 'grant_cycle_months' => 12,
            'expires_after_months' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_uuid_type_created_by_the_command_can_be_referenced_after_the_migration(): void
    {
        $typeId = $this->createSpecialLeaveType(['name' => '慶弔休暇'])->id;

        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            $typeId, '新しいルール', null, null, null, null, null, null,
            [['continuous_service_months' => 0, 'grant_days' => 1]], null,
        ));

        $this->assertTrue(Str::isUuid((string) $typeId));
        $this->assertSame($typeId, $rule->special_leave_type_id);
    }
}
