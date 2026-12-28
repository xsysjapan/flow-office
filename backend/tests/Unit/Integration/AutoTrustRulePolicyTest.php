<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Services\AutoTrustRulePolicy;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\OAuthAutoTrustRule;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 自動信頼ルールの評価の真理値表(docs/changesets/20261227-oauth-client-trust 仕様確定事項B.6・受け入れ条件3・6)。
 * `evaluate`はルール一覧を渡せば何も読まない純粋関数なので、DBなしで確かめる。
 */
class AutoTrustRulePolicyTest extends TestCase
{
    private const A = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const B = 'https://agent.meta.ai/api/other/callback';

    /**
     * @param  array<string, array{0: bool, 1: string}>  $spec  URL => [初期の信頼, 初期のリフレッシュトークンの更新方式]
     * @return Collection<string, OAuthAutoTrustRule>
     */
    private function rules(array $spec): Collection
    {
        $rules = collect();
        foreach ($spec as $url => [$trusted, $policy]) {
            $id = OAuthRedirectUrl::ruleId($url);
            $rules->put($id, new OAuthAutoTrustRule([
                'rule_id' => $id, 'redirect_url' => $url, 'label' => 'ラベル '.substr($url, -8),
                'initial_trusted' => $trusted, 'initial_refresh_token_policy' => $policy,
            ]));
        }

        return $rules;
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: bool, 2: array<string, array{0: bool, 1: string}>, 3: bool, 4: string, 5: string}>
     */
    public static function truthTable(): array
    {
        return [
            'all urls have trusted rules' => [[self::A, self::B], false, [self::A => [true, 'rotate'], self::B => [true, 'rotate']], true, 'rule', 'rotate'],
            'one url has no rule' => [[self::A, self::B], false, [self::A => [true, 'rotate']], false, 'none', 'rotate'],
            'one url has an untrusted rule' => [[self::A, self::B], false, [self::A => [true, 'rotate'], self::B => [false, 'rotate']], false, 'none', 'rotate'],
            'no urls' => [[], false, [self::A => [true, 'rotate']], false, 'none', 'rotate'],
            'no rules' => [[self::A], false, [], false, 'none', 'rotate'],
            'only an untrusted rule' => [[self::A], false, [self::A => [false, 'reuse']], false, 'none', 'rotate'],
            'all reuse' => [[self::A, self::B], false, [self::A => [true, 'reuse'], self::B => [true, 'reuse']], true, 'rule', 'reuse'],
            'one reuse and one rotate' => [[self::A, self::B], false, [self::A => [true, 'reuse'], self::B => [true, 'rotate']], true, 'rule', 'rotate'],
            'pre registered without rules' => [[self::A], true, [], true, 'pre_registered', 'rotate'],
            'pre registered with no urls' => [[], true, [], true, 'pre_registered', 'rotate'],
            'pre registered ignores a reuse rule' => [[self::A], true, [self::A => [true, 'reuse']], true, 'pre_registered', 'rotate'],
            'an invalid url is never matched' => [['http://agent.example.test/callback'], false, [self::A => [true, 'rotate']], false, 'none', 'rotate'],
            'a valid and an invalid url' => [[self::A, 'https://agent.example.test/cb?x=1'], false, [self::A => [true, 'rotate']], false, 'none', 'rotate'],
            'host case is normalized' => [['HTTPS://Agent.Meta.AI/api/hatch/oauth/callback'], false, [self::A => [true, 'rotate']], true, 'rule', 'rotate'],
            'a different path does not match' => [['https://agent.meta.ai/api/hatch/oauth/callback/'], false, [self::A => [true, 'rotate']], false, 'none', 'rotate'],
        ];
    }

    /**
     * @param  array<int, string>  $uris
     * @param  array<string, array{0: bool, 1: string}>  $rules
     */
    #[DataProvider('truthTable')]
    public function test_the_initial_state_follows_the_truth_table(array $uris, bool $preRegistered, array $rules, bool $trusted, string $basis, string $policy): void
    {
        $state = AutoTrustRulePolicy::evaluate($uris, $preRegistered, $this->rules($rules));

        $this->assertSame($trusted, $state->trusted);
        $this->assertSame($basis, $state->trustBasis);
        $this->assertSame($policy, $state->refreshTokenPolicy);
    }

    public function test_a_rule_based_state_snapshots_the_rule_urls_and_labels_and_ids(): void
    {
        $state = AutoTrustRulePolicy::evaluate([self::A, self::A, self::B], false, $this->rules([self::A => [true, 'rotate'], self::B => [true, 'rotate']]));

        $this->assertSame([OAuthRedirectUrl::ruleId(self::A), OAuthRedirectUrl::ruleId(self::B)], $state->ruleIds);
        $this->assertSame([self::A, self::B], array_column($state->ruleSnapshots, 'redirect_url'));
        $this->assertStringStartsWith('ラベル', $state->ruleSnapshots[0]['label']);
    }

    public function test_rule_matches_reports_the_rule_result_regardless_of_pre_registration(): void
    {
        $rules = $this->rules([self::A => [true, 'rotate']]);

        $this->assertTrue(AutoTrustRulePolicy::evaluate([self::A], true, $rules)->ruleMatches);
        $this->assertFalse(AutoTrustRulePolicy::evaluate([self::B], true, $rules)->ruleMatches);
        $this->assertFalse(AutoTrustRulePolicy::evaluate([self::B], false, $rules)->ruleMatches);
    }
}
