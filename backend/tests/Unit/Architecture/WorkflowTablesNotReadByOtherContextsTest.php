<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 原則15(文脈間はイベントで連携する)の検査: ワークフロー文脈のテーブル(workflow_requests・request_types)を
 * 他の文脈が読まないことを、ソースの走査で確かめる。
 *
 * 対象は app/Domain/<文脈>/{Reactors,Handlers,Projectors,Support,Queries} の全ファイル(Workflow 文脈は除く)。
 * コメントは除いて検査する(「workflow_requestsは読まない」のような説明文で誤検知しないため)。
 * 入口(app/Http/Controllers/Api・app/Console・app/Queries(休暇・自分の情報の合成))も走査する(許可リストを除く。変更セット 20261205-approval-api-unification)。
 *
 * 許可リスト: Workflow 文脈だけ(自分のテーブルを読んでよい)。Asset・BackOffice は対応表・申請時点の設定
 * (asset_loan_workflow_links・backoffice_workflow_task_settings)に切り替え済みのため、許可リストから外した
 * (変更セット 20261129-workflow-link-tables)。
 */
class WorkflowTablesNotReadByOtherContextsTest extends TestCase
{
    /** ワークフロー自身の文脈は自分のテーブルを読んでよい。 */
    private const WORKFLOW_CONTEXT = 'Workflow';

    private const ALLOWED_CONTEXTS = [self::WORKFLOW_CONTEXT];

    /** 文脈の下のうち検査するディレクトリ。 */
    private const SCANNED_DIRECTORIES = ['Reactors', 'Handlers', 'Projectors', 'Support', 'Queries'];

    /** ワークフロー・申請種別のテーブルを指す記述。 */
    private const FORBIDDEN = ['WorkflowRequest::', 'workflow_requests', 'RequestType::', 'request_types'];

    /** 入口として走査するディレクトリ(app からの相対)。 */
    private const SCANNED_ENTRYPOINT_DIRECTORIES = ['Http/Controllers/Api', 'Console', 'Queries'];

    /**
     * 入口の許可リスト(app からの相対パス => 理由)。ワークフロー文脈自身の入口に限る。
     * 違反を許可リストで逃がさない(他の文脈の Controller・Console は対応表と自文脈の読み取りを使う)。
     */
    private const ALLOWED_ENTRYPOINTS = [
        // ワークフロー文脈自身の入口(申請の CRUD・承認・差戻し)。
        'Http/Controllers/Api/WorkflowRequestController.php' => 'Workflow 文脈自身の入口',
        // 申請種別マスタの入口。Workflow 文脈自身。
        'Http/Controllers/Api/RequestTypeController.php' => 'Workflow 文脈自身の入口(申請種別マスタ)',
        // 申請(workflow_request)の添付の所有者確認と、申請種別ごとの添付の上限(request_types)の読み取り。申請の添付の窓口として Workflow 側の入口に含める。
        'Http/Controllers/Api/AttachmentController.php' => '申請の添付の窓口(所有者確認と申請種別ごとの上限)',
    ];

    public function test_other_contexts_do_not_read_workflow_tables(): void
    {
        $domainRoot = dirname(__DIR__, 3).'/app/Domain';
        $scannedFiles = 0;
        $violations = [];

        foreach ($this->domainFiles($domainRoot) as $context => $files) {
            if (in_array($context, self::ALLOWED_CONTEXTS, true)) {
                continue;
            }

            foreach ($files as $file) {
                $scannedFiles++;
                $code = $this->codeWithoutComments($file);

                foreach (self::FORBIDDEN as $needle) {
                    if (str_contains($code, $needle)) {
                        $violations[] = $this->relative($file, $domainRoot).' に '.$needle;
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $scannedFiles, '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');
        $this->assertSame([], $violations, "ワークフロー文脈のテーブルを他の文脈が読んでいる(対応表とpayloadを使う):\n".implode("\n", $violations));
    }

    public function test_entrypoints_do_not_read_workflow_tables(): void
    {
        $appRoot = dirname(__DIR__, 3).'/app';
        $scannedFiles = 0;
        $violations = [];

        foreach (self::SCANNED_ENTRYPOINT_DIRECTORIES as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($appRoot.'/'.$directory));

            foreach ($iterator as $fileInfo) {
                if (! $fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }

                $relative = str_replace($appRoot.'/', '', $fileInfo->getPathname());

                if (array_key_exists($relative, self::ALLOWED_ENTRYPOINTS)) {
                    continue;
                }

                $scannedFiles++;
                $code = $this->codeWithoutComments($fileInfo->getPathname());

                foreach (self::FORBIDDEN as $needle) {
                    if (str_contains($code, $needle)) {
                        $violations[] = $relative.' に '.$needle;
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $scannedFiles, '検査対象のファイルが1つも見つからない(走査の設定が誤っている)');
        $this->assertSame([], $violations, "入口(Controller・Console)がワークフロー文脈のテーブルを読んでいる:\n".implode("\n", $violations));
    }

    /**
     * @return array<string, list<string>> 文脈名 => ファイルパス
     */
    private function domainFiles(string $domainRoot): array
    {
        $result = [];

        foreach (glob($domainRoot.'/*', GLOB_ONLYDIR) ?: [] as $contextDir) {
            $context = basename($contextDir);

            foreach (self::SCANNED_DIRECTORIES as $directory) {
                $path = $contextDir.'/'.$directory;

                if (! is_dir($path)) {
                    continue;
                }

                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path));

                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                        $result[$context][] = $fileInfo->getPathname();
                    }
                }
            }
        }

        return $result;
    }

    /** PHPのコメント(通常・docblock)を除いたコードの文字列。 */
    private function codeWithoutComments(string $file): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    private function relative(string $file, string $domainRoot): string
    {
        return str_replace($domainRoot.'/', '', $file);
    }
}
