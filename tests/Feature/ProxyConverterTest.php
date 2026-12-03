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

    public function test_multi_protocol_conversion_outputs_reference_clash_format_and_all_clients(): void
    {
        $uuid = (string) Str::uuid();
        $b64url = fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        $ssUser = $b64url('aes-256-gcm:ss_pass_123');
        $ssrBody = sprintf(
            '198.51.100.5:8388:origin:aes-256-cfb:plain:%s/?remarks=%s',
            $b64url('ssr_pw'),
            $b64url('TW-SSR')
        );
        $vmessJson = json_encode([
            'v' => '2',
            'ps' => 'US-VMess',
            'add' => '198.51.100.6',
            'port' => '443',
            'id' => '11111111-2222-3333-4444-555555555555',
            'aid' => '0',
            'scy' => 'auto',
            'net' => 'ws',
            'type' => 'none',
            'host' => 'vm.example.com',
            'path' => '/vm',
            'tls' => 'tls',
            'sni' => 'vm.example.com',
        ]);

        $rawInput = implode("\n", [
            "ss://{$ssUser}@198.51.100.10:8388?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Dwww.bing.com#HK-SS",
            'ssr://'.$b64url($ssrBody),
            'vmess://'.base64_encode((string) $vmessJson),
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@198.41.208.242:2096?encryption=none&security=tls&sni=demo.pages.dev&fp=chrome&type=ws&host=demo.pages.dev&path=%2F%3Fed%3D2048#免费优选1',
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@203.0.113.10:443?encryption=none&security=reality&sni=www.microsoft.com&fp=chrome&pbk=4x1Q6mK8nL9pR2vW5yZ8&sid=6ba85179e30d4fc2&type=tcp&flow=xtls-rprx-vision#JP-Reality',
            'trojan://tr_pw@203.0.113.20:443?security=tls&sni=tr.example.com&type=tcp#SG-Trojan',
            'hy2://1:22PsqrMymdqf0PL0@43.108.41.217:8445?sni=bing.com&insecure=1&fastopen=1#【私】韩国-住宅[kr]',
            'tuic://aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee:tuic_pw@203.0.113.40:8443?sni=tuic.example.com&alpn=h3&congestion_control=bbr#UK-TUIC',
            'socks5://alice:s3cr3t@192.0.2.50:1080#US-Socks5',
        ]);

        $response = $this->postJson('/convert', [
            'client_uuid' => $uuid,
            'raw_input' => $rawInput,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('record.proxy_count', 9);
        $response->assertJsonPath('record.clients.clash.supported_count', 9);
        $response->assertJsonPath('record.clients.clash.skipped_count', 0);
        $response->assertJsonPath('record.clients.clash.preview_truncated', true);
        $response->assertJsonPath('record.clients.singbox.supported_count', 8);
        $response->assertJsonPath('record.clients.singbox.skipped_count', 1);
        $response->assertJsonPath('record.clients.surge.supported_count', 6);
        $response->assertJsonPath('record.clients.surge.skipped_count', 3);
        $response->assertJsonPath('record.clients.quanx.supported_count', 6);
        $response->assertJsonPath('record.clients.quanx.skipped_count', 3);
        $this->assertNotEmpty($response->json('record.clients.surge.compatibility_warning'));
        $this->assertGreaterThan(6000, (int) $response->json('record.clients.clash.rules_count'));

        $token = (string) $response->json('record.token');

        // 1. Clash YAML matches reference header, inline flow proxies, 3 groups & full 6700+ rules
        $clashResp = $this->get("/sub/{$token}/clash");
        $clashResp->assertOk();
        $clashYaml = (string) $clashResp->getContent();
        $this->assertStringContainsString("mixed-port: 7890\nsocks-port: 7891\nredir-port: 7892\nallow-lan: true\nmode: rule\nlog-level: silent\nexternal-controller: '0.0.0.0:9090'\nsecret: ''", $clashYaml);
        $this->assertStringContainsString('- { name: HK-SS, type: ss, server: 198.51.100.10, port: 8388, cipher: aes-256-gcm, password: ss_pass_123, udp: true, plugin: obfs, plugin-opts: { mode: http, host: www.bing.com } }', $clashYaml);
        $this->assertStringContainsString("name: '【私】韩国-住宅[kr]', type: hysteria2, server: 43.108.41.217, port: 8445, password: '1:22PsqrMymdqf0PL0', sni: bing.com, fast-open: true, skip-cert-verify: true", $clashYaml);
        $this->assertStringContainsString('type: vless', $clashYaml);
        $this->assertStringContainsString("reality-opts: { public-key: 4x1Q6mK8nL9pR2vW5yZ8, short-id: '6ba85179e30d4fc2' }", $clashYaml);
        $this->assertStringContainsString('ws-opts: { path: ', $clashYaml);
        $this->assertStringContainsString('- { name: 节点选择, type: select, proxies: [HK-SS, TW-SSR, US-VMess, 免费优选1, JP-Reality, SG-Trojan, \'【私】韩国-住宅[kr]\', UK-TUIC, US-Socks5] }', $clashYaml);
        $this->assertStringContainsString('- { name: 绕过选择, type: select, proxies: [DIRECT, 节点选择] }', $clashYaml);
        $this->assertStringContainsString('- { name: 漏网之鱼, type: select, proxies: [节点选择, DIRECT] }', $clashYaml);
        $this->assertStringContainsString("- 'DOMAIN-SUFFIX,1password.com,节点选择'", $clashYaml);
        $this->assertStringContainsString("- 'GEOIP,CN,绕过选择'", $clashYaml);
        $this->assertStringContainsString("- 'MATCH,漏网之鱼'", $clashYaml);
        $this->assertGreaterThan(6700, substr_count($clashYaml, "\n"));

        // copy=1 returns full config without incrementing hit_count
        $record = ProxyConversion::where('token', $token)->firstOrFail();
        $hitsBefore = $record->hit_count;
        $copyResp = $this->get("/sub/{$token}/clash?copy=1");
        $copyResp->assertOk();
        $this->assertSame($clashYaml, $copyResp->getContent());
        $this->assertSame($hitsBefore, $record->fresh()->hit_count);

        // 2. Sing-box JSON
        $sbResp = $this->get("/sub/{$token}/singbox");
        $sbResp->assertOk();
        $sbJson = json_decode((string) $sbResp->getContent(), true);
        $this->assertIsArray($sbJson);
        $types = array_column($sbJson['outbounds'], 'type');
        $this->assertContains('shadowsocks', $types);
        $this->assertContains('vless', $types);
        $this->assertContains('vmess', $types);
        $this->assertContains('trojan', $types);
        $this->assertContains('hysteria2', $types);
        $this->assertContains('tuic', $types);
        $this->assertContains('socks', $types);
        $this->assertNotContains('ssr', $types);

        $wsVless = collect($sbJson['outbounds'])->firstWhere('tag', '免费优选1');
        $this->assertSame('/', $wsVless['transport']['path']);
        $this->assertSame(2048, $wsVless['transport']['max_early_data']);

        // 3. Surge CONF (skips VLESS and SSR cleanly)
        $surgeResp = $this->get("/sub/{$token}/surge");
        $surgeResp->assertOk();
        $surgeText = (string) $surgeResp->getContent();
        $this->assertStringContainsString('HK-SS = ss, 198.51.100.10, 8388', $surgeText);
        $this->assertStringContainsString('【私】韩国-住宅[kr] = hysteria2, 43.108.41.217, 8445', $surgeText);
        $this->assertStringContainsString('UK-TUIC = tuic-v5, 203.0.113.40, 8443', $surgeText);
        $this->assertStringContainsString('绕过选择 = select, DIRECT, 节点选择', $surgeText);
        $this->assertStringNotContainsString('JP-Reality =', $surgeText);

        // 4. Quantumult X (skips Hysteria2, TUIC, and Reality VLESS)
        $quanxResp = $this->get("/sub/{$token}/quanx");
        $quanxResp->assertOk();
        $quanxText = (string) $quanxResp->getContent();
        $this->assertStringContainsString('shadowsocks=198.51.100.10:8388', $quanxText);
        $this->assertStringContainsString('vless=198.41.208.242:2096', $quanxText);
        $this->assertStringNotContainsString('JP-Reality', $quanxText);
        $this->assertStringNotContainsString('UK-TUIC', $quanxText);

        // 5. Shadowrocket & V2Ray Base64 & Raw URI
        $srDecoded = base64_decode((string) $this->get("/sub/{$token}/shadowrocket")->assertOk()->getContent(), true);
        $this->assertIsString($srDecoded);
        $this->assertStringContainsString('ss://', $srDecoded);
        $this->assertStringContainsString('vless://', $srDecoded);
        $this->assertStringContainsString('hysteria2://', $srDecoded);

        $uriText = (string) $this->get("/sub/{$token}/uri")->assertOk()->getContent();
        $this->assertStringContainsString('ss://', $uriText);
        $this->assertStringContainsString('ssr://', $uriText);
        $this->assertStringContainsString('vmess://', $uriText);
        $this->assertStringContainsString('vless://', $uriText);
        $this->assertStringContainsString('trojan://', $uriText);
        $this->assertStringContainsString('hysteria2://', $uriText);
        $this->assertStringContainsString('tuic://', $uriText);
        $this->assertStringContainsString('socks5://', $uriText);
    }

    public function test_base64_subscription_input_converts_end_to_end(): void
    {
        $uuid = (string) Str::uuid();
        $ssUser = base64_encode('aes-256-gcm:demo_pw');
        $b64Sub = base64_encode(implode("\n", [
            "ss://{$ssUser}@198.51.100.99:8388#Airport-HK",
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@198.51.100.100:443?security=tls&sni=node.example.com&type=ws&path=/ws#Airport-JP',
        ]));

        $res = $this->postJson('/convert', [
            'client_uuid' => $uuid,
            'raw_input' => $b64Sub,
        ]);

        $res->assertCreated();
        $res->assertJsonPath('record.proxy_count', 2);
        $this->assertStringContainsString('SS/VLESS 混合转换', (string) $res->json('record.title'));
    }
}
