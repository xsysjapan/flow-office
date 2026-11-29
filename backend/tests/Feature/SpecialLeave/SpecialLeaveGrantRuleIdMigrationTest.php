<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 特別休暇の付与ルールの主キーと段の rule_id を文字列(UUID)にするマイグレーションの確認。
 * 既存の行の値('1','2')は残り、段の参照(外部キー)も切れないこと。データの補正はマイグレーションでは行わない。
 */
class SpecialLeaveGrantRuleIdMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_29_000020_change_special_leave_grant_rule_ids_to_uuid.php';

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    private function columnTypeName(string $table, string $column): string
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return strtolower((string) $definition['type_name']);
            }
        }

        $this->fail("{$table}.{$column} が見つからない");
    }

    public function test_existing_integer_ids_become_strings_and_the_steps_still_reference_them(): void
    {
        // 旧の型(bigint)に戻し、旧の値('1','2')の行と段を入れてから、このマイグレーションを流す。
        $this->migration()->down();

        $typeId = DB::table('special_leave_types')->insertGetId([
            'name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([1 => '旧の付与ルール1', 2 => '旧の付与ルール2'] as $id => $name) {
            DB::table('special_leave_grant_rules')->insert([
                'id' => $id, 'special_leave_type_id' => $typeId, 'name' => $name, 'work_style_id' => null,
                'min_attendance_rate' => 80, 'first_grant_after_months' => 0, 'grant_cycle_months' => 12,
                'expires_after_months' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('special_leave_grant_rule_steps')->insert([
                'rule_id' => $id, 'continuous_service_months' => 0, 'grant_days' => $id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->migration()->up();

        $this->assertNotContains($this->columnTypeName('special_leave_grant_rules', 'id'), ['integer', 'bigint', 'int']);
        $this->assertNotContains($this->columnTypeName('special_leave_grant_rule_steps', 'rule_id'), ['integer', 'bigint', 'int']);

        $this->assertSame(['1', '2'], DB::table('special_leave_grant_rules')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all());
        $this->assertSame('旧の付与ルール1', SpecialLeaveGrantRule::query()->findOrFail('1')->name);
        $this->assertSame(1, DB::table('special_leave_grant_rule_steps')->where('rule_id', '1')->count());
        $this->assertSame(1, DB::table('special_leave_grant_rule_steps')->where('rule_id', '2')->count());

        $foreignKeys = collect(Schema::getForeignKeys('special_leave_grant_rule_steps'));
        $this->assertTrue($foreignKeys->contains(fn (array $fk) => $fk['columns'] === ['rule_id']
            && $fk['foreign_table'] === 'special_leave_grant_rules'));
    }

    public function test_a_new_uuid_rule_can_be_created_after_the_migration(): void
    {
        $typeId = DB::table('special_leave_types')->insertGetId([
            'name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            $typeId, '新しいルール', null, null, null, null, null, null,
            [['continuous_service_months' => 0, 'grant_days' => 1]], null,
        ));

        $this->assertTrue(Str::isUuid($rule->id));
        $this->assertSame(1, $rule->steps()->count());
    }
}
