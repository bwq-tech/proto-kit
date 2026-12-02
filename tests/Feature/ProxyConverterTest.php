<?php

namespace Tests\Feature;

use App\Models\ProxyConversion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProxyConverterTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_renders_with_placeholder_retention_notice(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('ProtoKit');
        $response->assertSee('最长保留 7 天');
        $response->assertSee('历史记录');
    }

    public function test_user_can_convert_socks5_and_fetch_all_client_subscriptions(): void
    {
        $uuid = (string) Str::uuid();

        $response = $this->postJson('/convert', [
            'client_uuid' => $uuid,
            'title' => '测试批次 A',
            'raw_input' => "198.51.100.11:1080:u1:p1#US-01\nsocks5://u2:p2@203.0.113.22:10808#JP-02",
        ]);

        $response->assertCreated();
        $response->assertJsonPath('record.title', '测试批次 A');
        $response->assertJsonPath('record.proxy_count', 2);

        $token = $response->json('record.token');
        $this->assertNotEmpty($token);

        // Clash YAML
        $clash = $this->get("/sub/{$token}/clash");
        $clash->assertOk();
        $clash->assertHeader('Content-Type', 'text/yaml; charset=utf-8');
        $clash->assertSee('type: socks5', false);
        $clash->assertSee('US-01', false);
        $clash->assertSee('JP-02', false);

        // Clash with .yaml extension alias
        $this->get("/sub/{$token}/clash.yaml")->assertOk();

        // Shadowrocket Base64
        $sr = $this->get("/sub/{$token}/shadowrocket");
        $sr->assertOk();
        $decodedSr = base64_decode($sr->getContent(), true);
        $this->assertIsString($decodedSr);
        $this->assertStringContainsString('socks://', $decodedSr);
        $this->assertStringContainsString('#US-01', $decodedSr);

        // V2Ray Base64
        $v2 = $this->get("/sub/{$token}/v2ray");
        $v2->assertOk();
        $decodedV2 = base64_decode($v2->getContent(), true);
        $this->assertIsString($decodedV2);
        $this->assertStringContainsString('@198.51.100.11:1080#US-01', $decodedV2);

        // Sing-box JSON
        $sb = $this->get("/sub/{$token}/singbox");
        $sb->assertOk();
        $json = json_decode($sb->getContent(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('outbounds', $json);

        // Surge & QuanX & Raw URI
        $this->get("/sub/{$token}/surge")->assertOk()->assertSee('[Proxy]', false);
        $this->get("/sub/{$token}/quanx")->assertOk()->assertSee('socks5=198.51.100.11:1080', false);
        $this->get("/sub/{$token}/uri")->assertOk()->assertSee('socks5://u1:p1@198.51.100.11:1080#US-01', false);

        // Download attachment header
        $dl = $this->get("/sub/{$token}/clash?download=1");
        $dl->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $dl->headers->get('Content-Disposition'));
    }

    public function test_history_is_isolated_by_client_uuid(): void
    {
        $uuidA = (string) Str::uuid();
        $uuidB = (string) Str::uuid();

        $resA = $this->postJson('/convert', [
            'client_uuid' => $uuidA,
            'title' => 'User A Config',
            'raw_input' => '198.51.100.1:1080:a:b',
        ])->assertCreated();

        $tokenA = $resA->json('record.token');

        // User A sees own history and record
        $this->withHeader('X-Client-UUID', $uuidA)
            ->getJson('/history')
            ->assertOk()
            ->assertJsonCount(1, 'history')
            ->assertJsonPath('history.0.title', 'User A Config');

        $this->withHeader('X-Client-UUID', $uuidA)
            ->getJson("/records/{$tokenA}")
            ->assertOk()
            ->assertJsonPath('record.raw_input', '198.51.100.1:1080:a:b');

        // User B cannot see User A's history, record, or delete it
        $this->withHeader('X-Client-UUID', $uuidB)
            ->getJson('/history')
            ->assertOk()
            ->assertJsonCount(0, 'history');

        $this->withHeader('X-Client-UUID', $uuidB)
            ->getJson("/records/{$tokenA}")
            ->assertNotFound();

        $this->withHeader('X-Client-UUID', $uuidB)
            ->deleteJson("/records/{$tokenA}")
            ->assertNotFound();
    }

    public function test_records_older_than_7_days_are_soft_deleted_and_inaccessible(): void
    {
        $uuid = (string) Str::uuid();

        $active = ProxyConversion::create([
            'client_uuid' => $uuid,
            'token' => bin2hex(random_bytes(12)),
            'title' => '未过期记录',
            'raw_input' => '198.51.100.1:1080',
            'parsed_proxies' => [['name' => 'SOCKS5-01', 'type' => 'socks5', 'server' => '198.51.100.1', 'port' => 1080, 'username' => '', 'password' => '', 'udp' => true]],
            'proxy_count' => 1,
            'expires_at' => now()->addDays(6),
        ]);

        $expired = ProxyConversion::create([
            'client_uuid' => $uuid,
            'token' => bin2hex(random_bytes(12)),
            'title' => '超过7天的记录',
            'raw_input' => '198.51.100.2:1080',
            'parsed_proxies' => [['name' => 'SOCKS5-01', 'type' => 'socks5', 'server' => '198.51.100.2', 'port' => 1080, 'username' => '', 'password' => '', 'udp' => true]],
            'proxy_count' => 1,
            'expires_at' => now()->subMinute(),
        ]);

        // Direct subscription request on expired record fails with 404 and immediately soft-deletes it
        $this->get("/sub/{$expired->token}/clash")->assertNotFound();
        $this->assertSoftDeleted('proxy_conversions', ['id' => $expired->id]);

        // Record detail endpoint also returns 404
        $this->withHeader('X-Client-UUID', $uuid)
            ->getJson("/records/{$expired->token}")
            ->assertNotFound();

        // History list only returns the non-expired record
        $this->withHeader('X-Client-UUID', $uuid)
            ->getJson('/history')
            ->assertOk()
            ->assertJsonCount(1, 'history')
            ->assertJsonPath('history.0.token', $active->token);

        // Active record still works fine
        $this->get("/sub/{$active->token}/clash")->assertOk();
    }

    public function test_prune_expired_command_soft_deletes_only_expired_records(): void
    {
        $uuid = (string) Str::uuid();

        $expired = ProxyConversion::create([
            'client_uuid' => $uuid,
            'token' => bin2hex(random_bytes(12)),
            'title' => '过期项',
            'raw_input' => '198.51.100.9:1080',
            'parsed_proxies' => [['name' => 'SOCKS5-01', 'type' => 'socks5', 'server' => '198.51.100.9', 'port' => 1080, 'username' => '', 'password' => '', 'udp' => true]],
            'proxy_count' => 1,
            'expires_at' => now()->subHour(),
        ]);

        $active = ProxyConversion::create([
            'client_uuid' => $uuid,
            'token' => bin2hex(random_bytes(12)),
            'title' => '有效项',
            'raw_input' => '198.51.100.10:1080',
            'parsed_proxies' => [['name' => 'SOCKS5-01', 'type' => 'socks5', 'server' => '198.51.100.10', 'port' => 1080, 'username' => '', 'password' => '', 'udp' => true]],
            'proxy_count' => 1,
            'expires_at' => now()->addDays(7),
        ]);

        $this->artisan('conversions:prune-expired')
            ->expectsOutputToContain('Soft-deleted 1 expired')
            ->assertSuccessful();

        $this->assertSoftDeleted('proxy_conversions', ['id' => $expired->id]);
        $this->assertNotSoftDeleted('proxy_conversions', ['id' => $active->id]);
    }
}
