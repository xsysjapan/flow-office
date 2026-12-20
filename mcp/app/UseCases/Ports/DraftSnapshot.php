<?php

namespace App\UseCases\Ports;

/**
 * 月次勤怠下書きの読み取り結果(ユースケースに渡す値。Eloquentのモデルは渡さない)。
 * attributes は従来の応答(Eloquentの toArray())と同じ全列の配列。ツールの応答の draft に使う。
 */
final class DraftSnapshot
{
    /** @param  array<string, mixed>  $attributes */
    public function __construct(
        public readonly int $id,
        public readonly string $targetMonth,
        public readonly string $status,
        public readonly array $attributes = [],
    ) {}
}
