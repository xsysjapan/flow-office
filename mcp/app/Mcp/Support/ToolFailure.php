<?php

namespace App\Mcp\Support;

use RuntimeException;

/**
 * ツールが利用者向けにそのまま返したいエラーメッセージ(「予期しないエラー」の接頭辞を付けない)。
 */
class ToolFailure extends RuntimeException {}
