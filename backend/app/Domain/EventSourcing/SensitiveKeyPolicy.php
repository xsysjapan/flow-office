<?php

namespace App\Domain\EventSourcing;

/**
 * イベント・監査ログに秘密を入れない方針(docs/03-architecture.md 3.12)の判定。
 *
 * - isSensitive(): 項目名が秘密を示すかを判定する。機械的な検査(tests/Unit/Architecture/EventPayloadSecretGuardTest.php)と
 *   監査APIの応答のマスク(AuditLogController)が同じ判定を使う。
 * - ALLOWED_SENSITIVE_FIELDS: 秘密を示す名前でも、イベントに入れてよい項目の許可リスト(理由つき)。
 *   許可は「イベントに入れてよい」だけを意味し、監査画面では常に [MASKED] にする。
 *
 * 判定規則(項目名を単語に分ける。camelCase・snake_case・kebab-case の境目で区切り、小文字にする):
 * 1. 除外(秘密を示さない): 末尾の単語が id / ids / count / counts のもの(IDや件数。例: personalAccessTokenId・tokenCount)、
 *    末尾の単語が policy のもの(設定の種別。例: refreshTokenPolicy)、先頭の単語が is / has のもの(真偽値。例: hasPassword)。
 * 2. 秘密を示す語: 単語として password / passwords / secret / secrets / token / tokens / credential / credentials /
 *    otp / passcode / passcodes / apikey / privatekey / keyhash が含まれる。
 *    単語の連続として api+key・private+key・key+hash が含まれる(apiKey・api_key・privateKey・keyHash)。
 *    qrToken は token に含まれる。
 *
 * 単語の一致で判定するため、部分一致による誤検知(例: tokenizer のような名前)はしない。
 */
final class SensitiveKeyPolicy
{
    /** 監査画面で秘密を示す項目の値を置き換える文字列。 */
    public const MASK = '[MASKED]';

    /**
     * 末尾の単語がこれらなら、秘密を示さない。id/ids/count/counts は ID・件数。
     * policy は設定(更新の扱い・強度の規則などの種別)で、値そのものではない(例: refreshTokenPolicy = rotate・reuse)。
     */
    private const EXCLUDED_SUFFIXES = ['id', 'ids', 'count', 'counts', 'policy'];

    /** 先頭の単語がこれらなら、真偽値として秘密を示さない。 */
    private const EXCLUDED_PREFIXES = ['is', 'has'];

    /** 単語1つで秘密を示す語。 */
    private const SENSITIVE_WORDS = [
        'password', 'passwords', 'secret', 'secrets', 'token', 'tokens',
        'credential', 'credentials', 'otp', 'passcode', 'passcodes',
        'apikey', 'privatekey', 'keyhash',
    ];

    /** 単語が連続して並ぶと秘密を示す語の組。 */
    private const SENSITIVE_WORD_PAIRS = [
        ['api', 'key'],
        ['private', 'key'],
        ['key', 'hash'],
    ];

    /**
     * 秘密を示す名前でも、イベントに入れてよい項目の許可リスト。
     *
     * キーはイベントクラスの短縮名(クラス名の末尾。名前空間を除く)、値は「項目名 => 理由」。
     * 例外を足す手順: ここへ理由つきで追加し、docs/03-architecture.md 3.12 の節へ追記する。
     *
     * @var array<string, array<string, string>>
     */
    public const ALLOWED_SENSITIVE_FIELDS = [
        'AuthenticationKeyIssued' => [
            'keyHash' => '認証キーの鍵付きハッシュ(HMAC-SHA256)。ハッシュ値そのものは平文の認証情報ではなく、照合(打刻時の一致判定)と'
                .'キーの作り直し(投影の再構築)に必要。平文の値は保存しない。',
        ],
        'DeviceAdminSessionStarted' => [
            'registeredKeyHash' => '端末管理者のブートストラップで同時に登録する認証キーの鍵付きハッシュ(HMAC-SHA256)。'
                .'AuthenticationKeyIssued.keyHash と同じ理由(照合と作り直しに必要)。平文の値は保存しない。',
        ],
        'AssetRegistered' => [
            'qrToken' => '備品のQR識別子。認証ではなく備品の照会(QRの読み取りで備品を開く)に使い、作り直しに必要。'
                .'備品の識別情報であり、権限を与えない。',
        ],
        'AssetQrCodeReissued' => [
            'qrToken' => '備品のQR識別子(再発行後の値)。AssetRegistered.qrToken と同じ理由。',
        ],
    ];

    /**
     * 項目名が秘密を示すかを判定する。
     */
    public static function isSensitive(string $key): bool
    {
        $words = self::words($key);
        if ($words === []) {
            return false;
        }

        if (in_array($words[array_key_last($words)], self::EXCLUDED_SUFFIXES, true)) {
            return false;
        }

        if (in_array($words[0], self::EXCLUDED_PREFIXES, true)) {
            return false;
        }

        foreach ($words as $word) {
            if (in_array($word, self::SENSITIVE_WORDS, true)) {
                return true;
            }
        }

        foreach (self::SENSITIVE_WORD_PAIRS as [$first, $second]) {
            foreach (array_slice($words, 0, -1) as $index => $word) {
                if ($word === $first && $words[$index + 1] === $second) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 指定したイベントの項目が許可リストに載っているかを判定する。
     */
    public static function isAllowed(string $eventShortName, string $key): bool
    {
        return array_key_exists($key, self::ALLOWED_SENSITIVE_FIELDS[$eventShortName] ?? []);
    }

    /**
     * 項目名を小文字の単語に分ける。camelCase・snake_case・kebab-case・連続する大文字(APIKey 等)に対応する。
     *
     * @return list<string>
     */
    private static function words(string $key): array
    {
        $spaced = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $key) ?? $key;
        $spaced = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $spaced) ?? $spaced;
        $spaced = str_replace('-', '_', $spaced);

        return array_values(array_filter(explode('_', strtolower($spaced)), fn (string $word): bool => $word !== ''));
    }
}
