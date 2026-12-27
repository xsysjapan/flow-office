<?php

namespace Tests\Feature\Oauth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * 承認ページへ渡す署名付きrequest(LinkRequestSigner)の redirect_uris クレーム
 * (docs/changesets/20261227-trusted-destination の決定事項6)。接続先の認定は backend がこの値で判定する。
 */
class LinkRequestRedirectUrisTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    /** @return array<string, mixed> 承認ページ(login)へ渡された署名付きrequestのクレーム */
    private function claimsFor(array $redirectUris, ?string $redirectUri = null): array
    {
        $client = $this->createClient($redirectUris, 'Multi redirect');
        $pkce = $this->pkce();
        $query = $this->authorizeQuery($client, $pkce['challenge'], $redirectUri === null ? [] : ['redirect_uri' => $redirectUri]);

        $this->authorize($query)->assertRedirect(route('login'));

        return $this->decodeLinkRequest($this->get('/oauth/login'));
    }

    public function test_the_signed_request_carries_every_registered_redirect_uri_in_order(): void
    {
        $uris = ['https://multi.example/cb', 'https://multi.example/cb/second'];

        $claims = $this->claimsFor($uris, 'https://multi.example/cb/second');

        $this->assertSame($uris, $claims['redirect_uris']);
        // 既存のクレームは変えない。
        $this->assertSame('multi.example', $claims['redirect_host']);
        $this->assertArrayHasKey('client_name', $claims);
        $this->assertArrayHasKey('verified', $claims);
    }

    public function test_a_single_redirect_uri_is_a_one_item_list(): void
    {
        $claims = $this->claimsFor(['https://single.example/cb']);

        $this->assertSame(['https://single.example/cb'], $claims['redirect_uris']);
        $this->assertNotEmpty($claims['redirect_uris']);
    }
}
