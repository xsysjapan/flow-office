<?php

namespace App\Console\Commands;

use App\Models\McpClient;
use Illuminate\Console\Command;
use Laravel\Passport\ClientRepository;

/**
 * 事前登録クライアント(検証済み)を作る公開クライアント(PKCE必須・client secretなし)。
 * Claude・ChatGPT・Museなど、固定のredirect URIを持つAIクライアントごとに1つ作り、表示されたclient_idを
 * そのクライアントのコネクター設定に入力する。DCRで登録されたクライアントは「未検証」になるが、
 * このコマンド(または php artisan passport:client --public)で作ったものは「検証済み」になる。
 * redirect URIは各サービスの画面に表示されるものと完全一致させる(複数ならカンマ区切り)。
 */
class RegisterClient extends Command
{
    protected $signature = 'mcp:register-client {name : クライアント名(承認ページに表示される)} {redirect_uri : redirect URI(複数はカンマ区切り)}';

    protected $description = '事前登録のMCPクライアント(検証済み・公開クライアント)を作成する';

    public function handle(ClientRepository $clients): int
    {
        $redirectUris = array_values(array_filter(array_map('trim', explode(',', (string) $this->argument('redirect_uri')))));

        foreach ($redirectUris as $uri) {
            if (! filter_var($uri, FILTER_VALIDATE_URL) || ! in_array(parse_url($uri, PHP_URL_SCHEME), ['http', 'https'], true)) {
                $this->error("redirect URIが不正です: {$uri}");

                return self::FAILURE;
            }
        }

        if ($redirectUris === []) {
            $this->error('redirect URIを1つ以上指定してください。');

            return self::FAILURE;
        }

        /** @var McpClient $client */
        $client = $clients->createAuthorizationCodeGrantClient(
            (string) $this->argument('name'),
            $redirectUris,
            confidential: false,
            enableDeviceFlow: false,
        );

        $this->info('クライアントを作成しました(検証済み)。');
        $this->line('client_id: '.$client->getKey());

        return self::SUCCESS;
    }
}
