<?php

namespace App\Console\Commands;

use App\OAuth\ClientRegistrar;
use App\OAuth\ClientValidationException;
use Illuminate\Console\Command;

/**
 * 事前登録のクライアント(初回の接続で自動的に信頼済みになる公開クライアント。PKCE必須・client secretなし)を作る。
 * Claude・ChatGPT・Museなど、固定のredirect URIを持つAIクライアントごとに1つ作り、表示されたclient_idを
 * そのクライアントのコネクター設定に入力する。DCRで登録されたクライアントは信頼の状態を自動信頼ルール(backend)で決めるが、
 * このコマンド(または php artisan passport:client --public)で作ったものは事前登録として信頼済みになる。
 * redirect URIは各サービスの画面に表示されるものと完全一致させる(複数ならカンマ区切り)。
 * 検証は App\OAuth\ClientRegistrar(管理APIと共通。httpはlocalhost等のみ)。
 */
class RegisterClient extends Command
{
    protected $signature = 'mcp:register-client {name : クライアント名(承認ページに表示される)} {redirect_uri : redirect URI(複数はカンマ区切り)}';

    protected $description = '事前登録のクライアント(初回の接続で自動的に信頼済みになる公開クライアント)を作成する';

    public function handle(ClientRegistrar $registrar): int
    {
        $redirectUris = array_values(array_filter(array_map('trim', explode(',', (string) $this->argument('redirect_uri')))));

        try {
            $client = $registrar->register((string) $this->argument('name'), $redirectUris, confidential: false);
        } catch (ClientValidationException $e) {
            foreach ($e->errors as $field => $messages) {
                foreach ($messages as $message) {
                    $this->error("{$field}: {$message}");
                }
            }

            return self::FAILURE;
        }

        $this->info('事前登録のクライアントを作成しました(初回の接続で自動的に信頼済みになります)。');
        $this->line('client_id: '.$client->getKey());

        return self::SUCCESS;
    }
}
