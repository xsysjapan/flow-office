<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\ReleaseTimeZoneCheck;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * リリース移行の事前検査のタイムゾーン(docs/changesets/20261204-release-migration-rehearsal-fixes 論点4)。判定だけを直接呼ぶ。
 */
class ReleaseTimeZoneCheckTest extends TestCase
{
    #[Test]
    public function sqlite_prints_that_the_check_does_not_apply_and_never_warns(): void
    {
        $result = ReleaseTimeZoneCheck::evaluate('sqlite', 'UTC', null, null);

        $this->assertContains('該当なし(MySQL 以外のためセッションのタイムゾーンは確認しない)', $result['lines']);
        $this->assertSame([], $result['warnings']);
    }

    #[Test]
    public function mysql_prints_the_values_and_warns_when_session_and_global_differ(): void
    {
        $result = ReleaseTimeZoneCheck::evaluate('mysql', 'Asia/Tokyo', 'Asia/Tokyo', [
            'global' => 'SYSTEM', 'session' => 'UTC', 'now' => '2026-12-04 18:00:00', 'utc' => '2026-12-04 09:00:00',
        ]);

        $this->assertContains('MySQL のセッション(@@session.time_zone): UTC', $result['lines']);
        $this->assertContains('MySQL のグローバル(@@global.time_zone): SYSTEM', $result['lines']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('UTC', $result['warnings'][0]);
        $this->assertStringContainsString('SYSTEM', $result['warnings'][0]);
    }

    #[Test]
    public function mysql_does_not_warn_when_session_and_global_are_equal(): void
    {
        $result = ReleaseTimeZoneCheck::evaluate('mysql', 'UTC', null, [
            'global' => '+09:00', 'session' => '+09:00', 'now' => '2026-12-04 18:00:00', 'utc' => '2026-12-04 09:00:00',
        ]);

        $this->assertSame([], $result['warnings']);
        $this->assertContains('接続の timezone 設定(config database): (指定なし。DBサーバーの既定)', $result['lines']);
    }
}
