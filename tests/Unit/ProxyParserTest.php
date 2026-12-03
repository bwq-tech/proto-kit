<?php

namespace Tests\Unit;

use App\Services\ProxyParser;
use PHPUnit\Framework\TestCase;

class ProxyParserTest extends TestCase
{
    public function test_parses_multiple_socks5_and_http_formats(): void
    {
        $parser = new ProxyParser;

        $srPayload = base64_encode('sruser:srpass@198.51.100.50:1085');
        $input = implode("\n", [
            '# comment line should be ignored',
            '',
            '198.51.100.10:1080:alice:pass:with:colon#NodeA',
            'socks5://bob:s3cr3t@203.0.113.20:10808#NodeB',
            'charlie:pw123@192.0.2.30:2080|NodeC',
            '198.51.100.40:1080',
            "socks://{$srPayload}#RocketNode",
            '[2001:db8::1]:1080:v6user:v6pass#IPv6Node',
            'http://huser:hpass@203.0.113.60:8080#HttpNode',
            'not-a-valid-proxy-line',
            '198.51.100.10:99999:bad:port',
        ]);

        $result = $parser->parse($input);

        $this->assertCount(7, $result['proxies']);
        $this->assertCount(2, $result['invalid']);

        // Colon password preserved
        $this->assertSame('NodeA', $result['proxies'][0]['name']);
        $this->assertSame('socks5', $result['proxies'][0]['type']);
        $this->assertSame('198.51.100.10', $result['proxies'][0]['server']);
        $this->assertSame(1080, $result['proxies'][0]['port']);
        $this->assertSame('alice', $result['proxies'][0]['username']);
        $this->assertSame('pass:with:colon', $result['proxies'][0]['password']);

        // Standard socks5 URI
        $this->assertSame('NodeB', $result['proxies'][1]['name']);
        $this->assertSame('bob', $result['proxies'][1]['username']);

        // user:pass@host:port|remark
        $this->assertSame('NodeC', $result['proxies'][2]['name']);
        $this->assertSame('charlie', $result['proxies'][2]['username']);
        $this->assertSame('pw123', $result['proxies'][2]['password']);

        // Auto-named no-auth node
        $this->assertSame('SOCKS5-04', $result['proxies'][3]['name']);
        $this->assertSame('', $result['proxies'][3]['username']);

        // Shadowrocket base64 socks://
        $this->assertSame('RocketNode', $result['proxies'][4]['name']);
        $this->assertSame('198.51.100.50', $result['proxies'][4]['server']);
        $this->assertSame(1085, $result['proxies'][4]['port']);
        $this->assertSame('sruser', $result['proxies'][4]['username']);
        $this->assertSame('srpass', $result['proxies'][4]['password']);

        // IPv6
        $this->assertSame('IPv6Node', $result['proxies'][5]['name']);
        $this->assertSame('2001:db8::1', $result['proxies'][5]['server']);

        // HTTP proxy
        $this->assertSame('http', $result['proxies'][6]['type']);
    }

    public function test_deduplicates_identical_node_names(): void
    {
        $parser = new ProxyParser;
        $result = $parser->parse("198.51.100.1:1080#Same\n198.51.100.2:1080#Same\n198.51.100.3:1080#Same");

        $this->assertSame(['Same', 'Same-2', 'Same-3'], array_column($result['proxies'], 'name'));
    }

    public function test_parses_shadowsocks_variants_and_plugins(): void
    {
        $parser = new ProxyParser;

        $sip002User = rtrim(strtr(base64_encode('aes-256-gcm:my_secret_pw'), '+/', '-_'), '=');
        $legacyPayload = base64_encode('chacha20-ietf-poly1305:legacy_pw@198.51.100.20:8389');

        $input = implode("\n", [
            "ss://{$sip002User}@198.51.100.10:8388?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Dwww.bing.com&uot=1#HK-SS-Obfs",
            "ss://{$legacyPayload}#JP-SS-Legacy",
            'ss://2022-blake3-aes-128-gcm:srvKeyBase64%3D%3D:usrKeyBase64%3D%3D@203.0.113.30:443#SG-SS2022',
        ]);

        $result = $parser->parse($input);

        $this->assertCount(3, $result['proxies']);
        $this->assertCount(0, $result['invalid']);

        // SIP002 + obfs plugin + uot
        $ss1 = $result['proxies'][0];
        $this->assertSame('ss', $ss1['type']);
        $this->assertSame('HK-SS-Obfs', $ss1['name']);
        $this->assertSame('aes-256-gcm', $ss1['cipher']);
        $this->assertSame('my_secret_pw', $ss1['password']);
        $this->assertSame('obfs', $ss1['plugin']);
        $this->assertSame(['mode' => 'http', 'host' => 'www.bing.com'], $ss1['plugin_opts']);
        $this->assertTrue($ss1['uot']);

        // Legacy full base64
        $ss2 = $result['proxies'][1];
        $this->assertSame('ss', $ss2['type']);
        $this->assertSame('chacha20-ietf-poly1305', $ss2['cipher']);
        $this->assertSame('legacy_pw', $ss2['password']);
        $this->assertSame('198.51.100.20', $ss2['server']);
        $this->assertSame(8389, $ss2['port']);

        // SS-2022 preserving colon in password
        $ss3 = $result['proxies'][2];
        $this->assertSame('2022-blake3-aes-128-gcm', $ss3['cipher']);
        $this->assertSame('srvKeyBase64==:usrKeyBase64==', $ss3['password']);
    }

    public function test_parses_ssr_vmess_vless_trojan_hysteria2_and_tuic(): void
    {
        $parser = new ProxyParser;

        $b64url = fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $ssrBody = sprintf(
            '198.51.100.5:8388:auth_aes128_md5:aes-256-cfb:tls1.2_ticket_auth:%s/?obfsparam=%s&remarks=%s',
            $b64url('ssr_pass'),
            $b64url('cloudfront.com'),
            $b64url('TW-SSR')
        );

        $vmessJson = json_encode([
            'v' => '2',
            'ps' => 'US-VMess-WS',
            'add' => '198.51.100.6',
            'port' => '443',
            'id' => '11111111-2222-3333-4444-555555555555',
            'aid' => '0',
            'scy' => 'auto',
            'net' => 'ws',
            'type' => 'none',
            'host' => 'vmess.example.com',
            'path' => '/ws',
            'tls' => 'tls',
            'sni' => 'vmess.example.com',
            'fp' => 'chrome',
        ]);

        $input = implode("\n", [
            'ssr://'.$b64url($ssrBody),
            'vmess://'.base64_encode((string) $vmessJson),
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@198.41.208.242:2096?encryption=none&security=tls&sni=demo.pages.dev&fp=chrome&type=ws&host=demo.pages.dev&path=%2F%3Fed%3D2048#免费优选1',
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@203.0.113.10:443?encryption=none&security=reality&sni=www.microsoft.com&fp=chrome&pbk=abc+def/123&sid=6ba85179e30d4fc2&type=tcp&flow=xtls-rprx-vision#JP-Reality',
            'trojan://tr%3Apass@203.0.113.20:443?security=tls&sni=tr.example.com&type=grpc&serviceName=tr-grpc#SG-Trojan',
            'hy2://1:22PsqrMymdqf0PL0@43.108.41.217:8445/?sni=bing.com&insecure=1&fastopen=1&obfs=salamander&obfs-password=obfspw&mport=20000-30000#【私】韩国-住宅[kr]',
            'tuic://aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee:tuicpw@203.0.113.40:8443?sni=tuic.example.com&alpn=h3&congestion_control=bbr&udp_relay_mode=native&allow_insecure=1#UK-TUIC',
        ]);

        $result = $parser->parse($input);

        $this->assertCount(7, $result['proxies']);
        $this->assertCount(0, $result['invalid']);

        // SSR
        $this->assertSame('ssr', $result['proxies'][0]['type']);
        $this->assertSame('TW-SSR', $result['proxies'][0]['name']);
        $this->assertSame('ssr_pass', $result['proxies'][0]['password']);
        $this->assertSame('cloudfront.com', $result['proxies'][0]['obfs_param']);

        // VMess
        $this->assertSame('vmess', $result['proxies'][1]['type']);
        $this->assertSame('US-VMess-WS', $result['proxies'][1]['name']);
        $this->assertSame('ws', $result['proxies'][1]['network']);
        $this->assertSame('/ws', $result['proxies'][1]['ws_path']);
        $this->assertTrue($result['proxies'][1]['tls']);

        // VLESS WS TLS
        $this->assertSame('vless', $result['proxies'][2]['type']);
        $this->assertSame('免费优选1', $result['proxies'][2]['name']);
        $this->assertSame('/?ed=2048', $result['proxies'][2]['ws_path']);
        $this->assertSame('demo.pages.dev', $result['proxies'][2]['ws_host']);

        // VLESS Reality preserves '+' in pbk
        $this->assertSame('vless', $result['proxies'][3]['type']);
        $this->assertSame('reality', $result['proxies'][3]['security']);
        $this->assertSame('abc+def/123', $result['proxies'][3]['public_key']);
        $this->assertSame('6ba85179e30d4fc2', $result['proxies'][3]['short_id']);
        $this->assertSame('xtls-rprx-vision', $result['proxies'][3]['flow']);

        // Trojan gRPC
        $this->assertSame('trojan', $result['proxies'][4]['type']);
        $this->assertSame('tr:pass', $result['proxies'][4]['password']);
        $this->assertSame('grpc', $result['proxies'][4]['network']);
        $this->assertSame('tr-grpc', $result['proxies'][4]['grpc_service_name']);

        // Hysteria2 preserves colon in auth & brackets in name
        $this->assertSame('hysteria2', $result['proxies'][5]['type']);
        $this->assertSame('【私】韩国-住宅[kr]', $result['proxies'][5]['name']);
        $this->assertSame('1:22PsqrMymdqf0PL0', $result['proxies'][5]['password']);
        $this->assertSame('salamander', $result['proxies'][5]['obfs']);
        $this->assertSame('20000-30000', $result['proxies'][5]['ports']);
        $this->assertTrue($result['proxies'][5]['fast_open']);

        // TUIC
        $this->assertSame('tuic', $result['proxies'][6]['type']);
        $this->assertSame('UK-TUIC', $result['proxies'][6]['name']);
        $this->assertSame(['h3'], $result['proxies'][6]['alpn']);
        $this->assertSame('bbr', $result['proxies'][6]['congestion_control']);
    }

    public function test_auto_decodes_base64_subscription_payload(): void
    {
        $parser = new ProxyParser;

        $ssUser = base64_encode('aes-128-gcm:pass1');
        $rawSubscription = implode("\n", [
            "ss://{$ssUser}@198.51.100.1:8388#Sub-SS",
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@198.51.100.2:443?security=tls&sni=a.example.com&type=tcp#Sub-VLESS',
            'hy2://secret@198.51.100.3:8443?sni=bing.com&insecure=1#Sub-HY2',
        ]);

        $encodedSub = base64_encode($rawSubscription);
        $result = $parser->parse($encodedSub);

        $this->assertCount(3, $result['proxies']);
        $this->assertCount(0, $result['invalid']);
        $this->assertSame(['ss', 'vless', 'hysteria2'], array_column($result['proxies'], 'type'));
        $this->assertSame(['Sub-SS', 'Sub-VLESS', 'Sub-HY2'], array_column($result['proxies'], 'name'));
    }
}
