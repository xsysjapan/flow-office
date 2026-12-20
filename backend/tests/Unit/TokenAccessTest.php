<?php

namespace Tests\Unit;

use App\Support\TokenAccess;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class TokenAccessTest extends TestCase
{
    /**
     * @param  object|null  $token  currentAccessToken() が返すトークン(nullならトークン無し・セッション認証)
     */
    private function requestWithToken(?object $token): Request
    {
        $user = new class($token)
        {
            public function __construct(private ?object $token) {}

            public function currentAccessToken(): ?object
            {
                return $this->token;
            }
        };

        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function sanctumToken(array $abilities): object
    {
        return new class($abilities)
        {
            public function __construct(private array $abilities) {}

            public function can(string $ability): bool
            {
                return in_array('*', $this->abilities, true) || in_array($ability, $this->abilities, true);
            }
        };
    }

    public function test_session_without_token_has_full_access(): void
    {
        $this->assertTrue(TokenAccess::hasFullAccess($this->requestWithToken(null)));
    }

    public function test_token_with_wildcard_ability_has_full_access(): void
    {
        $this->assertTrue(TokenAccess::hasFullAccess($this->requestWithToken($this->sanctumToken(['*']))));
    }

    public function test_token_with_limited_ability_does_not_have_full_access(): void
    {
        $this->assertFalse(TokenAccess::hasFullAccess($this->requestWithToken($this->sanctumToken(['approver:search']))));
    }

    public function test_token_without_can_method_has_full_access(): void
    {
        $tokenWithoutCan = new \stdClass;

        $this->assertTrue(TokenAccess::hasFullAccess($this->requestWithToken($tokenWithoutCan)));
    }
}
