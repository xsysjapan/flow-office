<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelOrphans;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 孤児行(外部キーの参照先が無い子の行)の検出と、孤児を除いた比較(docs/changesets/20261204-release-migration-rehearsal-fixes 論点1)。
 * 親の主キーはUUID(attendance_days と同じ形)。自動採番の親ではないので、ReadModelFingerprinter の既存の孤児マークでは拾えない。
 */
class ReadModelOrphansTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_DAY = '11111111-1111-1111-1111-111111111111';

    private function createTables(): void
    {
        Schema::create('orphan_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('work_date');
        });
        Schema::create('orphan_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('day_id')->nullable()->constrained('orphan_days')->cascadeOnDelete();
            $table->string('label');
        });
    }

    /** 親は1行。子は有効な参照・null・存在しない親(孤児)の3種を入れる(SQLiteでは遅延検査で孤児を入れられる)。 */
    private function fillWithTwoOrphans(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('orphan_breaks')->delete();
        DB::table('orphan_days')->delete();
        DB::table('orphan_days')->insert(['id' => self::VALID_DAY, 'work_date' => '2026-08-10']);
        DB::table('orphan_breaks')->insert([
            ['day_id' => self::VALID_DAY, 'label' => 'valid'],
            ['day_id' => null, 'label' => 'null-reference'],
            ['day_id' => '99999999-9999-9999-9999-999999999999', 'label' => 'orphan-1'],
            ['day_id' => '88888888-8888-8888-8888-888888888888', 'label' => 'orphan-2'],
        ]);
    }

    public function test_the_orphan_rows_are_counted_by_the_foreign_key_definition_and_null_references_are_not_orphans(): void
    {
        $this->createTables();
        $this->fillWithTwoOrphans();

        $this->assertSame(['orphan_breaks' => 2], (new ReadModelOrphans)->counts(['orphan_days', 'orphan_breaks']));
        $this->assertSame(0, (new ReadModelOrphans)->count('orphan_days'), '外部キーの無い表は孤児が無い');
    }

    public function test_the_fingerprint_without_the_orphans_equals_the_fingerprint_of_the_rows_that_have_a_parent(): void
    {
        $this->createTables();
        $this->fillWithTwoOrphans();
        $withoutOrphans = (new ReadModelFingerprinter)->fingerprint('orphan_breaks', true);

        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('orphan_breaks')->whereIn('label', ['orphan-1', 'orphan-2'])->delete();
        $expected = (new ReadModelFingerprinter)->fingerprint('orphan_breaks');

        $this->assertSame($expected, $withoutOrphans);
        $this->assertSame(2, $withoutOrphans['count']);
    }

    public function test_the_fingerprint_with_the_orphans_counts_them(): void
    {
        $this->createTables();
        $this->fillWithTwoOrphans();

        $this->assertSame(4, (new ReadModelFingerprinter)->fingerprint('orphan_breaks')['count']);
    }

    public function test_a_table_without_orphans_gives_the_same_fingerprint_with_or_without_excluding(): void
    {
        $this->createTables();
        $this->fillWithTwoOrphans();
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('orphan_breaks')->whereIn('label', ['orphan-1', 'orphan-2'])->delete();

        $this->assertSame(
            (new ReadModelFingerprinter)->fingerprint('orphan_breaks'),
            (new ReadModelFingerprinter)->fingerprint('orphan_breaks', true),
        );
    }
}
