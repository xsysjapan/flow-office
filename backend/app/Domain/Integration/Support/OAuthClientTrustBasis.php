<?php

namespace App\Domain\Integration\Support;

/**
 * OAuth2クライアントの信頼の根拠(`oauth_client.recorded`・`registered`・`trusted`のイベントの値。docs/changesets/20261227-oauth-client-trust 仕様確定事項2)。
 *
 * - `rule`: 記録のとき、自動信頼ルールが全てのリダイレクトURLで信頼済みだった。
 * - `pre_registered`: 事前登録のクライアント(mcpの署名クレームverified=DCRでない)。ルールに関係なく信頼済み。
 * - `admin_registered`: 管理者が管理画面から信頼済みで登録した。
 * - `manual`: 利用者・管理者が信頼した。
 * - `migrated`: 移行で引き継いだ。
 * - `none`: 信頼していない。
 */
final class OAuthClientTrustBasis
{
    public const RULE = 'rule';

    public const PRE_REGISTERED = 'pre_registered';

    public const ADMIN_REGISTERED = 'admin_registered';

    public const MANUAL = 'manual';

    public const MIGRATED = 'migrated';

    public const NONE = 'none';
}
