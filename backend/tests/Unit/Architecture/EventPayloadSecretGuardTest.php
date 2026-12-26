<?php

namespace Tests\Unit\Architecture;

use App\Domain\EventSourcing\SensitiveKeyPolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * イベントに秘密を入れない方針(docs/03-architecture.md 3.12)の機械的な検査。
 *
 * app/Domain/**\/Events/ の全イベントクラスのコンストラクタ項目名(リフレクション)を走査し、
 * SensitiveKeyPolicy::isSensitive() に該当する項目が SensitiveKeyPolicy::ALLOWED_SENSITIVE_FIELDS に
 * 無ければ失敗する。許可リストの項目が実在する・秘密を示す名前であることも確かめる。
 * 検査そのものが効くことは、秘密を示す名前を持つテスト用のイベントで確かめる。
 */
class EventPayloadSecretGuardTest extends TestCase
{
    private const POLICY_LOCATION = 'backend/app/Domain/EventSourcing/SensitiveKeyPolicy.php の ALLOWED_SENSITIVE_FIELDS';

    private const POLICY_DOC = 'docs/03-architecture.md 3.12「イベント・監査ログに秘密を入れない」';

    public function test_domain_events_have_no_sensitive_fields_outside_the_allowlist(): void
    {
        $violations = [];
        foreach ($this->eventClasses() as $class) {
            $allowed = SensitiveKeyPolicy::ALLOWED_SENSITIVE_FIELDS[$class->getShortName()] ?? [];
            foreach ($this->violationsOf($class, $allowed) as $item) {
                $violations[] = sprintf(
                    '%s の項目 "%s" は秘密を示す名前です。%s の方針に従い、値を入れないか、理由をつけて %s に追加してください。',
                    $class->getName(),
                    $item,
                    self::POLICY_DOC,
                    self::POLICY_LOCATION,
                );
            }
        }

        $this->assertSame([], $violations, implode("\n", $violations));
    }

    public function test_the_scan_covers_the_known_events_with_secret_looking_fields(): void
    {
        $names = array_map(fn (ReflectionClass $class): string => $class->getName(), $this->eventClasses());

        $this->assertContains('App\Domain\AuthenticationKey\Events\AuthenticationKeyIssued', $names);
        $this->assertContains('App\Domain\Asset\Events\AssetRegistered', $names);
        $this->assertGreaterThan(100, count($names), '走査したイベントが少なすぎる(走査の設定が誤っている)');
    }

    public function test_every_allowlisted_field_exists_on_its_event_and_is_sensitive(): void
    {
        $classes = [];
        foreach ($this->eventClasses() as $class) {
            $classes[$class->getShortName()][] = $class;
        }

        $problems = [];
        foreach (SensitiveKeyPolicy::ALLOWED_SENSITIVE_FIELDS as $shortName => $fields) {
            if (count($classes[$shortName] ?? []) !== 1) {
                $problems[] = "許可リストのイベント {$shortName} が一意に存在しない(存在しないか、同名のクラスが複数ある)";

                continue;
            }

            $parameters = $this->constructorParameterNames($classes[$shortName][0]);
            foreach (array_keys($fields) as $field) {
                if (! in_array($field, $parameters, true)) {
                    $problems[] = "許可リストの {$shortName}.{$field} はイベントに存在しない(許可リストから削除する)";
                } elseif (! SensitiveKeyPolicy::isSensitive($field)) {
                    $problems[] = "許可リストの {$shortName}.{$field} は秘密を示す名前ではない(許可リストから削除する)";
                }
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_the_check_detects_secret_looking_fields_on_an_event(): void
    {
        $event = new class(
            password: 'x',
            apiToken: 'y',
            personalAccessTokenId: 'z',
            tokenCount: 3,
            isTokenRevoked: true,
        ) extends ShouldBeStored
        {
            public function __construct(
                public readonly string $password,
                public readonly string $apiToken,
                public readonly string $personalAccessTokenId,
                public readonly int $tokenCount,
                public readonly bool $isTokenRevoked,
            ) {}
        };

        $this->assertSame(
            ['password', 'apiToken'],
            $this->violationsOf(new ReflectionClass($event), []),
            '秘密を示す名前の項目が違反として検出されない(検査が効いていない)',
        );
    }

    public function test_the_check_allows_an_allowlisted_field_on_an_event(): void
    {
        $event = new class(keyHash: 'x') extends ShouldBeStored
        {
            public function __construct(public readonly string $keyHash) {}
        };

        $this->assertSame([], $this->violationsOf(new ReflectionClass($event), ['keyHash' => '理由']));
        $this->assertSame(['keyHash'], $this->violationsOf(new ReflectionClass($event), []));
    }

    /**
     * 項目のうち、秘密を示す名前で許可リストに無いものの名前を返す。
     *
     * @param  array<string, string>  $allowedFields  このイベントの許可項目(項目名 => 理由)
     * @return list<string>
     */
    private function violationsOf(ReflectionClass $class, array $allowedFields): array
    {
        $violations = [];
        foreach ($this->constructorParameterNames($class) as $name) {
            if (SensitiveKeyPolicy::isSensitive($name) && ! array_key_exists($name, $allowedFields)) {
                $violations[] = $name;
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function constructorParameterNames(ReflectionClass $class): array
    {
        $constructor = $class->getConstructor();

        return $constructor === null
            ? []
            : array_map(fn ($parameter): string => $parameter->getName(), $constructor->getParameters());
    }

    /**
     * app/Domain/<Domain>/Events/**\/*.php の全イベントクラス(ShouldBeStored の派生)を返す。
     *
     * @return list<ReflectionClass>
     */
    private function eventClasses(): array
    {
        $root = dirname(__DIR__, 3).'/app/Domain';
        $classes = [];
        $unloadable = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (! $file->isFile() || $file->getExtension() !== 'php' || ! str_contains($path, '/Events/')) {
                continue;
            }

            // backend/app からの相対(Domain/<Domain>/Events/<Name>)を名前空間に直す(App\Domain\...)
            $relative = substr($path, strlen(dirname($root)) + 1, -strlen('.php'));
            $fqcn = 'App\\'.str_replace('/', '\\', $relative);
            if (! class_exists($fqcn)) {
                $unloadable[] = $fqcn;

                continue;
            }

            $class = new ReflectionClass($fqcn);
            if ($class->isSubclassOf(ShouldBeStored::class) && ! $class->isAbstract()) {
                $classes[] = $class;
            }
        }

        $this->assertSame([], $unloadable, 'Events配下のファイルがクラスとして読めない(名前空間・ファイル名を確認する): '.implode(', ', $unloadable));
        $this->assertNotEmpty($classes, '検査対象のイベントが1つも見つからない(走査の設定が誤っている)');

        return $classes;
    }
}
