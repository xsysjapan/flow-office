<?php

namespace App\Domain\Integration\Support;

use Ramsey\Uuid\Uuid;

/**
 * 認定する接続先(リダイレクトURI)の正規化・検証・キー(docs/changesets/20261227-trusted-destination 決定1・決定8)。
 *
 * - 正規化は前後の空白の除去・スキームとホストの小文字化のみ。パス・ポートはそのまま(末尾のスラッシュも別物)。
 * - 検証は`OAuthRedirectUriRule`(https・localhost等のhttp・userinfo・フラグメント・ワイルドカード・2048字以内)に加え、
 *   クエリ(`?`)を含まないこと。
 * - 接続先のキー(destination_id)は、正規化したURLから決まるUUIDv5。名前空間は定数(変更しない)。
 */
final class McpDestinationUri
{
    /** 接続先のキーを作るUUIDv5の名前空間(変更しない。変えると既存の接続先のキーが変わる)。 */
    public const NAMESPACE = '0d7b6f0e-2c4a-4e8b-9f31-5a6c7d8e9f01';

    /**
     * 1件の規則違反を返す(問題なければnull)。
     */
    public static function problem(string $uri): ?string
    {
        $trimmed = trim($uri);

        if ($trimmed === '') {
            return 'redirect URIを入力してください。';
        }

        if (str_contains($trimmed, '?')) {
            return 'redirect URIにクエリ(?)は含められません。';
        }

        return OAuthRedirectUriRule::problem($trimmed);
    }

    /**
     * 規則を満たすURIを正規化して返す(満たさなければnull)。
     */
    public static function normalize(string $uri): ?string
    {
        if (self::problem($uri) !== null) {
            return null;
        }

        $parts = parse_url(trim($uri));
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).$port.($parts['path'] ?? '');
    }

    /**
     * 正規化済みのURLから接続先のキーを決める(同じURLは常に同じキー)。
     */
    public static function destinationId(string $normalized): string
    {
        return Uuid::uuid5(self::NAMESPACE, $normalized)->toString();
    }
}
