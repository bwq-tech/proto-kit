<?php

namespace App\Services;

use App\Models\ProxyConversion;
use InvalidArgumentException;

class ClientConfigGenerator
{
    /**
     * Supported client profiles metadata.
     *
     * @return array<string, array{
     *     key: string,
     *     label: string,
     *     short: string,
     *     badge: string,
     *     description: string,
     *     extension: string,
     *     content_type: string,
     *     scheme_label: string
     * }>
     */
    public function clients(): array
    {
        return [
            'clash' => [
                'key' => 'clash',
                'label' => 'Clash / Mihomo',
                'short' => 'Clash',
                'badge' => 'YAML',
                'description' => '适配 Clash Verge Rev、Clash Meta / Mihomo、ClashX、FlClash、Stash 等全系客户端',
                'extension' => 'yaml',
                'content_type' => 'text/yaml; charset=utf-8',
                'scheme_label' => 'Clash 一键导入',
            ],
            'shadowrocket' => [
                'key' => 'shadowrocket',
                'label' => 'Shadowrocket (小火箭)',
                'short' => '小火箭',
                'badge' => 'Base64',
                'description' => '适配 iOS Shadowrocket，支持小火箭相机扫码直接添加订阅或单节点导入',
                'extension' => 'txt',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => '小火箭一键订阅',
            ],
            'v2ray' => [
                'key' => 'v2ray',
                'label' => 'V2Ray / v2rayNG',
                'short' => 'V2Ray',
                'badge' => 'Base64',
                'description' => '适配 v2rayNG、v2rayN、NekoBox、NekoRay、Hiddify 等通用 Base64 订阅客户端',
                'extension' => 'txt',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => 'v2rayNG 一键订阅',
            ],
            'singbox' => [
                'key' => 'singbox',
                'label' => 'Sing-box',
                'short' => 'Sing-box',
                'badge' => 'JSON',
                'description' => '适配 sing-box 官方客户端 (SFI / SFA / SFM)、Karing 等新版 JSON 订阅格式',
                'extension' => 'json',
                'content_type' => 'application/json; charset=utf-8',
                'scheme_label' => 'Sing-box 一键导入',
            ],
            'surge' => [
                'key' => 'surge',
                'label' => 'Surge',
                'short' => 'Surge',
                'badge' => 'CONF',
                'description' => '适配 Surge for iOS / macOS 托管配置（自动带 MANAGED-CONFIG 订阅头）',
                'extension' => 'conf',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => 'Surge 一键导入',
            ],
            'quanx' => [
                'key' => 'quanx',
                'label' => 'Quantumult X',
                'short' => 'QuanX',
                'badge' => 'Server',
                'description' => '适配 Quantumult X 远程节点资源订阅格式',
                'extension' => 'txt',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => 'QuanX 添加资源',
            ],
            'uri' => [
                'key' => 'uri',
                'label' => '通用明文 URI',
                'short' => '明文 URI',
                'badge' => 'RAW',
                'description' => '未编码的标准 socks5:// 明文链接列表，方便剪贴板批量粘贴或脚本调用',
                'extension' => 'txt',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => '复制明文链接',
            ],
        ];
    }

    public function supports(string $format): bool
    {
        return array_key_exists(strtolower($format), $this->clients());
    }

    /**
     * Build complete client payload metadata (URLs, deep links, previews) for UI rendering.
     *
     * @return array<string, array<string, mixed>>
     */
    public function buildAllClientPayloads(ProxyConversion $conversion): array
    {
        $result = [];

        foreach ($this->clients() as $key => $meta) {
            $subUrl = route('subscription.show', [
                'token' => $conversion->token,
                'format' => $key,
            ]);

            $downloadUrl = route('subscription.show', [
                'token' => $conversion->token,
                'format' => $key,
                'download' => 1,
            ]);

            $schemeUrl = $this->buildImportScheme($key, $subUrl, $conversion->title);
            $preview = $this->generate($conversion, $key, $subUrl, true);

            $result[$key] = [
                ...$meta,
                'sub_url' => $subUrl,
                'download_url' => $downloadUrl,
                'scheme_url' => $schemeUrl,
                'qr_default' => $schemeUrl ?? $subUrl,
                'preview' => $preview,
            ];
        }

        return $result;
    }

    /**
     * Generate configuration text for the requested client format.
     */
    public function generate(
        ProxyConversion $conversion,
        string $format,
        ?string $subscriptionUrl = null,
        bool $forPreview = false
    ): string {
        $format = strtolower($format);
        $proxies = $conversion->parsed_proxies ?? [];

        return match ($format) {
            'clash' => $this->generateClash($proxies),
            'shadowrocket' => $this->generateShadowrocket($proxies, $forPreview),
            'v2ray' => $this->generateV2ray($proxies, $forPreview),
            'singbox' => $this->generateSingbox($proxies),
            'surge' => $this->generateSurge($proxies, $subscriptionUrl),
            'quanx' => $this->generateQuanx($proxies),
            'uri' => $this->generatePlainUris($proxies),
            default => throw new InvalidArgumentException("Unsupported format: {$format}"),
        };
    }

    /**
     * Build single-node URI links for individual QR popups in the node table.
     *
     * @param  array<string, mixed>  $proxy
     * @return array{standard: string, shadowrocket: string}
     */
    public function buildSingleNodeUris(array $proxy): array
    {
        return [
            'standard' => $this->formatStandardUri($proxy),
            'shadowrocket' => $this->formatShadowrocketUri($proxy),
        ];
    }

    public function buildImportScheme(string $format, string $subUrl, string $title): ?string
    {
        return match ($format) {
            'clash' => 'clash://install-config?url='.rawurlencode($subUrl).'&name='.rawurlencode($title),
            'shadowrocket' => 'shadowrocket://add/sub://'.$this->base64UrlEncode($subUrl).'?remark='.rawurlencode($title),
            'v2ray' => 'v2rayng://install-sub?url='.rawurlencode($subUrl).'&name='.rawurlencode($title),
            'singbox' => 'sing-box://import-remote-profile?url='.rawurlencode($subUrl).'#'.rawurlencode($title),
            'surge' => 'surge:///install-config?url='.rawurlencode($subUrl),
            'quanx' => 'quantumult-x:///add-resource?remote-resource='.rawurlencode(
                json_encode([
                    'server_remote' => [
                        $subUrl.', tag='.$title.', update-interval=86400, opt-parser=false, enabled=true',
                    ],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'
            ),
            default => null,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateClash(array $proxies): string
    {
        $lines = [
            'mixed-port: 7890',
            'allow-lan: false',
            'bind-address: "*"',
            'mode: rule',
            'log-level: info',
            'ipv6: false',
            'external-controller: 127.0.0.1:9090',
            '',
            'dns:',
            '  enable: true',
            '  ipv6: false',
            '  enhanced-mode: fake-ip',
            '  fake-ip-range: 198.18.0.1/16',
            '  default-nameserver:',
            '    - 223.5.5.5',
            '    - 119.29.29.29',
            '  nameserver:',
            '    - https://dns.alidns.com/dns-query',
            '    - https://doh.pub/dns-query',
            '',
            'proxies:',
        ];

        $names = [];
        foreach ($proxies as $proxy) {
            $name = (string) $proxy['name'];
            $names[] = $name;
            $type = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks5';
            $server = (string) $proxy['server'];
            $port = (int) $proxy['port'];
            $username = (string) ($proxy['username'] ?? '');
            $password = (string) ($proxy['password'] ?? '');

            $lines[] = '  - name: '.$this->yamlQuote($name);
            $lines[] = '    type: '.$type;
            $lines[] = '    server: '.$this->yamlQuote($server);
            $lines[] = '    port: '.$port;

            if ($username !== '') {
                $lines[] = '    username: '.$this->yamlQuote($username);
            }
            if ($password !== '') {
                $lines[] = '    password: '.$this->yamlQuote($password);
            }
            if ($type === 'socks5') {
                $lines[] = '    udp: '.(($proxy['udp'] ?? true) ? 'true' : 'false');
            }
        }

        $lines[] = '';
        $lines[] = 'proxy-groups:';
        $lines[] = '  - name: "🚀 节点选择"';
        $lines[] = '    type: select';
        $lines[] = '    proxies:';
        $lines[] = '      - "♻️ 自动选择"';
        $lines[] = '      - DIRECT';
        foreach ($names as $name) {
            $lines[] = '      - '.$this->yamlQuote($name);
        }

        $lines[] = '';
        $lines[] = '  - name: "♻️ 自动选择"';
        $lines[] = '    type: url-test';
        $lines[] = '    url: "https://www.gstatic.com/generate_204"';
        $lines[] = '    interval: 300';
        $lines[] = '    tolerance: 50';
        $lines[] = '    proxies:';
        foreach ($names as $name) {
            $lines[] = '      - '.$this->yamlQuote($name);
        }

        $lines[] = '';
        $lines[] = '  - name: "🐟 漏网之鱼"';
        $lines[] = '    type: select';
        $lines[] = '    proxies:';
        $lines[] = '      - "🚀 节点选择"';
        $lines[] = '      - DIRECT';

        $lines[] = '';
        $lines[] = 'rules:';
        $lines[] = '  - IP-CIDR,127.0.0.0/8,DIRECT,no-resolve';
        $lines[] = '  - IP-CIDR,10.0.0.0/8,DIRECT,no-resolve';
        $lines[] = '  - IP-CIDR,172.16.0.0/12,DIRECT,no-resolve';
        $lines[] = '  - IP-CIDR,192.168.0.0/16,DIRECT,no-resolve';
        $lines[] = '  - DOMAIN-SUFFIX,local,DIRECT';
        $lines[] = '  - MATCH,🐟 漏网之鱼';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateShadowrocket(array $proxies, bool $forPreview = false): string
    {
        $uris = array_map(fn (array $p) => $this->formatShadowrocketUri($p), $proxies);
        $plain = implode("\n", $uris);

        if ($forPreview) {
            return "# 订阅接口返回内容为以下节点列表的 Base64 编码：\n".$plain;
        }

        return base64_encode($plain);
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateV2ray(array $proxies, bool $forPreview = false): string
    {
        $uris = array_map(fn (array $p) => $this->formatV2rayUri($p), $proxies);
        $plain = implode("\n", $uris);

        if ($forPreview) {
            return "# 订阅接口返回内容为以下标准节点 URI 的 Base64 编码：\n".$plain;
        }

        return base64_encode($plain);
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateSingbox(array $proxies): string
    {
        $tags = array_map(fn (array $p) => (string) $p['name'], $proxies);

        $outbounds = [
            [
                'type' => 'selector',
                'tag' => '🚀 节点选择',
                'outbounds' => array_merge(['♻️ 自动选择', 'direct'], $tags),
                'default' => '♻️ 自动选择',
            ],
            [
                'type' => 'urltest',
                'tag' => '♻️ 自动选择',
                'outbounds' => $tags,
                'url' => 'https://www.gstatic.com/generate_204',
                'interval' => '5m',
                'tolerance' => 50,
            ],
        ];

        foreach ($proxies as $proxy) {
            $type = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks';
            $item = [
                'type' => $type,
                'tag' => (string) $proxy['name'],
                'server' => (string) $proxy['server'],
                'server_port' => (int) $proxy['port'],
            ];

            if ($type === 'socks') {
                $item['version'] = '5';
            }
            if (($proxy['username'] ?? '') !== '') {
                $item['username'] = (string) $proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $item['password'] = (string) $proxy['password'];
            }

            $outbounds[] = $item;
        }

        $outbounds[] = [
            'type' => 'direct',
            'tag' => 'direct',
        ];

        $config = [
            'log' => [
                'level' => 'info',
                'timestamp' => true,
            ],
            'inbounds' => [
                [
                    'type' => 'mixed',
                    'tag' => 'mixed-in',
                    'listen' => '127.0.0.1',
                    'listen_port' => 2080,
                ],
            ],
            'outbounds' => $outbounds,
            'route' => [
                'rules' => [
                    [
                        'ip_is_private' => true,
                        'outbound' => 'direct',
                    ],
                ],
                'final' => '🚀 节点选择',
            ],
        ];

        return (json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateSurge(array $proxies, ?string $subscriptionUrl = null): string
    {
        $lines = [];
        if ($subscriptionUrl !== null && $subscriptionUrl !== '') {
            $lines[] = "#!MANAGED-CONFIG {$subscriptionUrl} interval=86400 strict=false";
            $lines[] = '';
        }

        $lines[] = '[General]';
        $lines[] = 'loglevel = notify';
        $lines[] = 'skip-proxy = 127.0.0.1, 192.168.0.0/16, 10.0.0.0/8, 172.16.0.0/12, localhost, *.local';
        $lines[] = 'dns-server = 223.5.5.5, 119.29.29.29, system';
        $lines[] = '';
        $lines[] = '[Proxy]';
        $lines[] = 'DIRECT = direct';

        $names = [];
        foreach ($proxies as $proxy) {
            $name = str_replace(['=', ','], '_', (string) $proxy['name']);
            $names[] = $name;
            $type = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks5';
            $parts = [$type, (string) $proxy['server'], (string) $proxy['port']];

            if (($proxy['username'] ?? '') !== '') {
                $parts[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $parts[] = 'password='.$proxy['password'];
            }
            if ($type === 'socks5') {
                $parts[] = 'udp-relay=true';
            }

            $lines[] = $name.' = '.implode(', ', $parts);
        }

        $nameList = implode(', ', $names);
        $lines[] = '';
        $lines[] = '[Proxy Group]';
        $lines[] = '🚀 节点选择 = select, ♻️ 自动选择, DIRECT, '.$nameList;
        $lines[] = '♻️ 自动选择 = url-test, '.$nameList.', url=https://www.gstatic.com/generate_204, interval=300';
        $lines[] = '';
        $lines[] = '[Rule]';
        $lines[] = 'IP-CIDR,192.168.0.0/16,DIRECT,no-resolve';
        $lines[] = 'IP-CIDR,10.0.0.0/8,DIRECT,no-resolve';
        $lines[] = 'IP-CIDR,172.16.0.0/12,DIRECT,no-resolve';
        $lines[] = 'FINAL,🚀 节点选择';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateQuanx(array $proxies): string
    {
        $lines = [];
        foreach ($proxies as $proxy) {
            $type = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks5';
            $host = $this->formatHostForUri((string) $proxy['server']);
            $port = (int) $proxy['port'];
            $fields = ["{$type}={$host}:{$port}"];

            if (($proxy['username'] ?? '') !== '') {
                $fields[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $fields[] = 'password='.$proxy['password'];
            }
            if ($type === 'socks5') {
                $fields[] = 'udp-relay=true';
            }
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.str_replace([',', '='], '_', (string) $proxy['name']);

            $lines[] = implode(', ', $fields);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generatePlainUris(array $proxies): string
    {
        $uris = array_map(fn (array $p) => $this->formatStandardUri($p), $proxies);

        return implode("\n", $uris)."\n";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatStandardUri(array $proxy): string
    {
        $scheme = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks5';
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $user = (string) ($proxy['username'] ?? '');
        $pass = (string) ($proxy['password'] ?? '');
        $name = rawurlencode((string) $proxy['name']);

        $auth = '';
        if ($user !== '' || $pass !== '') {
            $auth = rawurlencode($user).':'.rawurlencode($pass).'@';
        }

        return "{$scheme}://{$auth}{$host}:{$port}#{$name}";
    }

    /**
     * Shadowrocket native URI: socks://base64(user:pass@host:port)#remark
     *
     * @param  array<string, mixed>  $proxy
     */
    private function formatShadowrocketUri(array $proxy): string
    {
        $scheme = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks';
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $user = (string) ($proxy['username'] ?? '');
        $pass = (string) ($proxy['password'] ?? '');
        $name = rawurlencode((string) $proxy['name']);

        $payload = ($user !== '' || $pass !== '')
            ? "{$user}:{$pass}@{$host}:{$port}"
            : "{$host}:{$port}";

        return $scheme.'://'.base64_encode($payload).'#'.$name;
    }

    /**
     * V2Ray/v2rayNG compatible URI: socks://base64(user:pass)@host:port#remark or socks://host:port#remark
     *
     * @param  array<string, mixed>  $proxy
     */
    private function formatV2rayUri(array $proxy): string
    {
        $scheme = ($proxy['type'] ?? 'socks5') === 'http' ? 'http' : 'socks';
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $user = (string) ($proxy['username'] ?? '');
        $pass = (string) ($proxy['password'] ?? '');
        $name = rawurlencode((string) $proxy['name']);

        if ($user !== '' || $pass !== '') {
            $encodedAuth = base64_encode("{$user}:{$pass}");

            return "{$scheme}://{$encodedAuth}@{$host}:{$port}#{$name}";
        }

        return "{$scheme}://{$host}:{$port}#{$name}";
    }

    private function formatHostForUri(string $server): string
    {
        if (str_contains($server, ':') && ! str_starts_with($server, '[')) {
            return "[{$server}]";
        }

        return $server;
    }

    private function yamlQuote(string $value): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"'.$escaped.'"';
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
