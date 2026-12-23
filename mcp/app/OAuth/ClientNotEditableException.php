<?php

namespace App\OAuth;

use RuntimeException;

/** DCR(動的クライアント登録)由来のクライアントは管理APIから編集できない。 */
class ClientNotEditableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This client was registered dynamically and cannot be edited.');
    }
}
