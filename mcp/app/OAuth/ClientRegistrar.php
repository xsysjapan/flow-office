<?php

namespace App\OAuth;

use App\Models\McpClient;
use Laravel\Passport\ClientRepository;

/**
 * OAuth2クライアント(認可コードグラント)の名前・redirect URIの検証と、作成・更新。
 * 管理者の内部API(/internal/clients)とCLI(mcp:register-client)が共有する。
 *
 * redirect URIの規則(mcp/README.md「redirect URIの検証規則」と同じ。変えるときは両方):
 * - https のみ。http はホストが完全一致で localhost・127.0.0.1・[::1] のときだけ許可
 * - userinfo(user@)・フラグメント(#)・ワイルドカード(*)・バックスラッシュ・空白/制御文字・パスの `..`・カスタムスキームは不可
 * - 1〜10件、各2048文字以内、正規化後(スキーム・ホストの小文字化、既定ポートの除去、空パスを/)の重複は不可
 */
class ClientRegistrar
{
    public const NAME_MAX_LENGTH = 255;

    public const REDIRECT_URIS_MAX_COUNT = 10;

    public const REDIRECT_URI_MAX_LENGTH = 2048;

    private const LOCAL_HTTP_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(private readonly ClientRepository $clients) {}

    /**
     * 事前登録のクライアントを作る(DCRではないので、backendでは初回の記録のとき信頼済みになる)。機密のときは作成直後のインスタンスの
     * plainSecret に平文シークレットが入る(呼び出し元がこの1回だけ返す。DBはハッシュ)。
     * 認証方式は McpClient の creating フックで決まる(機密=client_secret_basic・公開=none)。
     *
     * @param  array<int, mixed>  $redirectUris
     *
     * @throws ClientValidationException
     */
    public function register(string $name, array $redirectUris, bool $confidential): McpClient
    {
        $validated = $this->validate($name, $redirectUris);

        return $this->clients->createAuthorizationCodeGrantClient(
            $validated['name'],
            $validated['redirect_uris'],
            confidential: $confidential,
            enableDeviceFlow: false,
        );
    }

    /**
     * 名前とredirect URIを更新する(種別・シークレットは変えない)。DCR由来は更新不可。
     *
     * @param  array<int, mixed>  $redirectUris
     *
     * @throws ClientValidationException
     * @throws ClientNotEditableException
     */
    public function update(McpClient $client, string $name, array $redirectUris): McpClient
    {
        if ($client->dynamically_registered) {
            throw new ClientNotEditableException;
        }

        $validated = $this->validate($name, $redirectUris);
        $client->forceFill([
            'name' => $validated['name'],
            'redirect_uris' => $validated['redirect_uris'],
        ])->save();

        return $client;
    }

    /**
     * @param  array<int, mixed>  $redirectUris
     * @return array{name: string, redirect_uris: string[]}
     *
     * @throws ClientValidationException
     */
    public function validate(string $name, array $redirectUris): array
    {
        $errors = [];

        $trimmed = trim($name);
        $length = mb_strlen($trimmed);
        if ($length < 1 || $length > self::NAME_MAX_LENGTH) {
            $errors['name'] = ['name must be 1 to '.self::NAME_MAX_LENGTH.' characters.'];
        }

        $uriErrors = $this->validateRedirectUris($redirectUris);
        $errors = [...$errors, ...$uriErrors];

        if ($errors !== []) {
            throw new ClientValidationException($errors);
        }

        return ['name' => $trimmed, 'redirect_uris' => array_values($redirectUris)];
    }

    /**
     * @param  array<int, mixed>  $redirectUris
     * @return array<string, string[]> 項目名(redirect_uris.{番号})=>メッセージ
     */
    private function validateRedirectUris(array $redirectUris): array
    {
        $count = count($redirectUris);
        if ($count === 0) {
            return ['redirect_uris' => ['at least one redirect_uri is required.']];
        }
        if ($count > self::REDIRECT_URIS_MAX_COUNT) {
            return ['redirect_uris' => ['at most '.self::REDIRECT_URIS_MAX_COUNT.' redirect_uris are allowed.']];
        }

        $errors = [];
        $seen = [];
        foreach (array_values($redirectUris) as $index => $uri) {
            $key = "redirect_uris.{$index}";
            if (! is_string($uri)) {
                $errors[$key] = ['redirect_uri must be a string.'];

                continue;
            }

            $message = $this->redirectUriError($uri);
            if ($message !== null) {
                $errors[$key] = [$message];

                continue;
            }

            $normalized = $this->normalizeRedirectUri($uri);
            if (isset($seen[$normalized])) {
                $errors[$key] = ['duplicate redirect_uri.'];
            }
            $seen[$normalized] = true;
        }

        return $errors;
    }

    private function redirectUriError(string $uri): ?string
    {
        if ($uri === '') {
            return 'redirect_uri must not be empty.';
        }
        if (mb_strlen($uri) > self::REDIRECT_URI_MAX_LENGTH) {
            return 'redirect_uri must be '.self::REDIRECT_URI_MAX_LENGTH.' characters or less.';
        }
        if (preg_match('/[\s\x00-\x1F\x7F]/', $uri) === 1) {
            return 'redirect_uri must not contain whitespace or control characters.';
        }
        if (str_contains($uri, '\\')) {
            return 'redirect_uri must not contain a backslash.';
        }
        if (str_contains($uri, '*')) {
            return 'redirect_uri must not contain a wildcard.';
        }
        if (str_contains($uri, '#')) {
            return 'redirect_uri must not contain a fragment.';
        }

        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'redirect_uri must be an absolute URL with a host.';
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['https', 'http'], true)) {
            return 'redirect_uri must use https (http is allowed only for localhost).';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'redirect_uri must not contain user information.';
        }

        $host = strtolower($parts['host']);
        if ($scheme === 'http' && ! in_array($host, self::LOCAL_HTTP_HOSTS, true)) {
            return 'http is allowed only for localhost, 127.0.0.1 and [::1].';
        }
        if (preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)$/', $host) !== 1) {
            return 'redirect_uri host is invalid.';
        }

        $path = rawurldecode($parts['path'] ?? '');
        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return 'redirect_uri must not contain ".." in the path.';
        }

        return null;
    }

    /** 重複判定用の正規化(検証済みのURIに対してだけ呼ぶ)。 */
    private function normalizeRedirectUri(string $uri): string
    {
        $parts = parse_url($uri);
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        if ($port !== null && ! (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $host .= ':'.$port;
        }
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return "{$scheme}://{$host}{$path}{$query}";
    }
}
