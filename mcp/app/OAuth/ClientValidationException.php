<?php

namespace App\OAuth;

use RuntimeException;

/**
 * OAuthクライアントの名前・redirect URIの検証失敗。errors は 項目名(name・redirect_uris.0 等)=>メッセージの配列。
 * 入力値そのものは例外メッセージに含めない。
 */
class ClientValidationException extends RuntimeException
{
    /** @param array<string, string[]> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The OAuth client input is invalid.');
    }
}
