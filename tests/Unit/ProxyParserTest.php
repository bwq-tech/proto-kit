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
}
