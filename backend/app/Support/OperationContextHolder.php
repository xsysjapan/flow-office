<?php

namespace App\Support;

/**
 * 現在の操作の文脈を保持する(コンテナでシングルトン登録。AppServiceProvider参照)。
 * HTTPリクエストの開始時に設定し、terminateでクリアする。未設定はsystem。
 */
final class OperationContextHolder
{
    private ?OperationContext $current = null;

    public function set(OperationContext $context): void
    {
        $this->current = $context;
    }

    public function clear(): void
    {
        $this->current = null;
    }

    public function current(): OperationContext
    {
        return $this->current ?? OperationContext::system();
    }
}
