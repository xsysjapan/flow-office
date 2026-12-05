/**
 * IDを重複なしにしたうえで、`size`件ずつのチャンクに分ける。
 * 例: `GET /api/users/search` の `ids[]` は最大100件のため、それを超えるIDを分割して取得する用途。
 */
export function chunkIds(ids: readonly string[], size = 100): string[][] {
  const unique = [...new Set(ids)];
  const chunks: string[][] = [];
  for (let i = 0; i < unique.length; i += size) {
    chunks.push(unique.slice(i, i + size));
  }
  return chunks;
}
