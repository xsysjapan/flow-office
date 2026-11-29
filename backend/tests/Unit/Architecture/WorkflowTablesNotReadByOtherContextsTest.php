<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * 原則15(文脈間はイベントで連携する)の検査: ワークフロー文脈のテーブル(workflow_requests・request_types)を
 * 他の文脈が読まないことを、ソースの走査で確かめる。
 *
 * 対象は app/Domain/<文脈>/{Reactors,Handlers,Projectors,Support} の全ファイル(Workflow 文脈は除く)。
 * コメントは除いて検査する(「workflow_requestsは読まない」のような説明文で誤検知しないため)。
 * Controller・Console は対象外(対象外の一覧は docs/10 と変更セット参照)。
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
    private const SCANNED_DIRECTORIES = ['Reactors', 'Handlers', 'Projectors', 'Support'];

    /** ワークフロー・申請種別のテーブルを指す記述。 */
    private const FORBIDDEN = ['WorkflowRequest::', 'workflow_requests', 'RequestType::', 'request_types'];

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
