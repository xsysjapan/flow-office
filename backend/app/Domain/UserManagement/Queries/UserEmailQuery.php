<?php

namespace App\Domain\UserManagement\Queries;

use App\Models\User;

/**
 * 利用者のメールの読み取り(読み取りのみ)。他の文脈(Integration)が利用者のテーブルを直接読まないために経由する
 * (原則15)。mcpからの失効通知の持ち主の照合にだけ使う。
 */
class UserEmailQuery
{
    public function emailOf(string $userId): ?string
    {
        return User::query()->whereKey($userId)->value('email');
    }
}
