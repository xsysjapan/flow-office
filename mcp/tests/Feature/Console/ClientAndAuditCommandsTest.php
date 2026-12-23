<?php

namespace Tests\Feature\Console;

use App\Models\McpAuditLog;
use App\Models\McpClient;
use App\Models\McpUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ClientAndAuditCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_client_creates_a_verified_public_client(): void
    {
        $this->artisan('mcp:register-client', ['name' => 'My Claude', 'redirect_uri' => 'https://a.example/cb,https://b.example/cb'])->assertSuccessful();

        $client = McpClient::query()->firstOrFail();
        $this->assertSame('My Claude', $client->name);
        $this->assertSame(['https://a.example/cb', 'https://b.example/cb'], $client->redirect_uris);
        $this->assertFalse($client->dynamically_registered);
        $this->assertTrue($client->verified());
        $this->assertFalse($client->confidential());
    }

    public function test_register_client_applies_the_same_redirect_uri_rules_as_the_admin_api(): void
    {
        $this->artisan('mcp:register-client', ['name' => 'Bad', 'redirect_uri' => 'http://agent.example/cb'])->assertFailed();
        $this->artisan('mcp:register-client', ['name' => 'Bad', 'redirect_uri' => 'https://*.example/cb'])->assertFailed();
        $this->artisan('mcp:register-client', ['name' => 'Bad', 'redirect_uri' => 'https://a.example/cb,https://a.example/cb'])->assertFailed();

        $this->assertSame(0, McpClient::query()->count());

        $this->artisan('mcp:register-client', ['name' => 'Local', 'redirect_uri' => 'http://localhost:3000/cb'])->assertSuccessful();
        $this->assertSame(1, McpClient::query()->count());
    }

    public function test_prune_audit_logs_deletes_only_rows_older_than_retention(): void
    {
        $old = McpAuditLog::query()->create(['tool_name' => 'old', 'result' => 'success']);
        $recent = McpAuditLog::query()->create(['tool_name' => 'recent', 'result' => 'success']);
        McpAuditLog::query()->whereKey($old->id)->update(['created_at' => now()->subDays(91)]);
        McpAuditLog::query()->whereKey($recent->id)->update(['created_at' => now()->subDays(89)]);

        $this->artisan('mcp:prune-audit-logs')->assertSuccessful();

        $this->assertSame(['recent'], McpAuditLog::query()->pluck('tool_name')->all());
    }

    public function test_prune_audit_logs_keeps_revoked_rows_for_365_days_and_prunes_others_at_90(): void
    {
        $rows = [
            ['tool_name' => 'revoked-200', 'result' => 'revoked', 'days' => 200],
            ['tool_name' => 'revoked-400', 'result' => 'revoked', 'days' => 400],
            ['tool_name' => 'forbidden-100', 'result' => 'forbidden', 'days' => 100],
            ['tool_name' => 'forbidden-80', 'result' => 'forbidden', 'days' => 80],
        ];
        foreach ($rows as $row) {
            $log = McpAuditLog::query()->create(['tool_name' => $row['tool_name'], 'result' => $row['result']]);
            McpAuditLog::query()->whereKey($log->id)->update(['created_at' => now()->subDays($row['days'])]);
        }

        $this->artisan('mcp:prune-audit-logs')->assertSuccessful();

        $this->assertSame(['revoked-200', 'forbidden-80'], McpAuditLog::query()->orderBy('id')->pluck('tool_name')->all());
    }

    public function test_prune_clients_deletes_only_old_dcr_clients_without_tokens(): void
    {
        $oldDcr = $this->createClient(['https://1.example/cb'], 'old dcr', dynamic: true);
        $newDcr = $this->createClient(['https://2.example/cb'], 'new dcr', dynamic: true);
        $preRegistered = $this->createClient(['https://3.example/cb'], 'pre');
        $oldWithToken = $this->createClient(['https://4.example/cb'], 'old dcr with token', dynamic: true);
        foreach ([$oldDcr, $preRegistered, $oldWithToken] as $c) {
            $c->forceFill(['created_at' => now()->subDays(91)])->save();
        }
        $user = McpUser::query()->create(['email' => 'a@example.com', 'display_name' => 'A']);
        Passport::token()->newQuery()->create([
            'id' => bin2hex(random_bytes(20)), 'user_id' => $user->getKey(), 'client_id' => $oldWithToken->getKey(),
            'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => now()->addMinutes(15),
        ]);

        $this->artisan('mcp:prune-clients')->assertSuccessful();

        $remaining = McpClient::query()->pluck('name')->sort()->values()->all();
        $this->assertSame(['new dcr', 'old dcr with token', 'pre'], $remaining);
    }
}
