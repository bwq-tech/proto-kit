<?php

namespace App\Services;

use App\Models\ProxyConversion;
use InvalidArgumentException;

class ClientConfigGenerator
{
    /**
     * Cached Clash routing rules loaded from resources/rules/clash-default-rules.txt.
     *
     * @var array<int, string>|null
     */
    private static ?array $cachedClashRules = null;

    private const CLASH_PREVIEW_HEAD_RULES = 30;

    private const CLASH_PREVIEW_TAIL_RULES = 8;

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
                'description' => '适配 Clash Verge Rev、Mihomo / Clash Meta、FlClash、Stash 等全系客户端（含三分组与完整分流规则）',
                'extension' => 'yaml',
                'content_type' => 'text/yaml; charset=utf-8',
                'scheme_label' => 'Clash 一键导入',
            ],
            'shadowrocket' => [
                'key' => 'shadowrocket',
                'label' => 'Shadowrocket (小火箭)',
                'short' => '小火箭',
                'badge' => 'Base64',
                'description' => '适配 iOS Shadowrocket，支持全协议扫码一键添加订阅或单节点导入',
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
                'description' => '适配 Surge for iOS / macOS 托管配置（自动跳过 Surge 不支持的 VLESS / SSR 节点）',
                'extension' => 'conf',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => 'Surge 一键导入',
            ],
            'quanx' => [
                'key' => 'quanx',
                'label' => 'Quantumult X',
                'short' => 'QuanX',
                'badge' => 'Server',
                'description' => '适配 Quantumult X 远程节点资源订阅格式（自动跳过不支持的新协议节点）',
                'extension' => 'txt',
                'content_type' => 'text/plain; charset=utf-8',
                'scheme_label' => 'QuanX 添加资源',
            ],
            'uri' => [
                'key' => 'uri',
                'label' => '通用明文 URI',
                'short' => '明文 URI',
                'badge' => 'RAW',
                'description' => '未编码的标准多协议明文链接列表（ss:// / vless:// / vmess:// / trojan:// / hy2:// / socks5://）',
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
     * Build complete client payload metadata (URLs, deep links, compatibility stats, previews) for UI rendering.
     *
     * @return array<string, array<string, mixed>>
     */
    public function buildAllClientPayloads(ProxyConversion $conversion): array
    {
        $result = [];
        $proxies = $conversion->parsed_proxies ?? [];
        $clashRulesCount = count($this->loadClashRules());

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
            $compat = $this->analyzeCompatibility($proxies, $key);

            $result[$key] = [
                ...$meta,
                'sub_url' => $subUrl,
                'download_url' => $downloadUrl,
                'scheme_url' => $schemeUrl,
                'qr_default' => $schemeUrl ?? $subUrl,
                'preview' => $preview,
                'preview_truncated' => $key === 'clash' && $clashRulesCount > (self::CLASH_PREVIEW_HEAD_RULES + self::CLASH_PREVIEW_TAIL_RULES),
                'rules_count' => $key === 'clash' ? $clashRulesCount : null,
                'supported_count' => $compat['supported_count'],
                'skipped_count' => $compat['skipped_count'],
                'compatibility_warning' => $compat['warning'],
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
            'clash' => $this->generateClash($proxies, $forPreview),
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
     * @return array{standard: string, shadowrocket: string, has_distinct_shadowrocket: bool}
     */
    public function buildSingleNodeUris(array $proxy): array
    {
        $standard = $this->formatStandardUri($proxy);
        $shadowrocket = $this->formatShadowrocketUri($proxy);

        return [
            'standard' => $standard,
            'shadowrocket' => $shadowrocket,
            'has_distinct_shadowrocket' => $standard !== $shadowrocket,
        ];
    }

    /**
     * Build concise protocol detail summary for the UI node table.
     *
     * @param  array<string, mixed>  $proxy
     */
    public function summarizeProxy(array $proxy): string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));

        return match ($type) {
            'socks5' => ($proxy['username'] ?? '') !== '' ? '账密认证' : '免密',
            'http' => (($proxy['tls'] ?? false) ? 'HTTPS · ' : '').(($proxy['username'] ?? '') !== '' ? '账密认证' : '免密'),
            'ss' => implode(' · ', array_filter([
                (string) ($proxy['cipher'] ?? 'aes-256-gcm'),
                ! empty($proxy['plugin']) ? (string) $proxy['plugin'] : null,
            ])),
            'ssr' => implode(' · ', array_filter([
                (string) ($proxy['cipher'] ?? ''),
                (string) ($proxy['protocol'] ?? ''),
            ])),
            'vless' => implode(' · ', array_filter([
                strtoupper((string) ($proxy['security'] ?? (($proxy['tls'] ?? false) ? 'tls' : 'none'))),
                strtoupper((string) ($proxy['network'] ?? 'tcp')),
                ! empty($proxy['flow']) ? (string) $proxy['flow'] : null,
            ])),
            'vmess' => implode(' · ', array_filter([
                ($proxy['tls'] ?? false) ? 'TLS' : 'TCP',
                strtoupper((string) ($proxy['network'] ?? 'tcp')),
                (string) ($proxy['cipher'] ?? 'auto'),
            ])),
            'trojan' => implode(' · ', array_filter([
                strtoupper((string) ($proxy['security'] ?? (($proxy['tls'] ?? true) ? 'tls' : 'none'))),
                strtoupper((string) ($proxy['network'] ?? 'tcp')),
            ])),
            'hysteria2' => implode(' · ', array_filter([
                'QUIC',
                ! empty($proxy['obfs']) ? 'obfs:'.$proxy['obfs'] : 'TLS',
                ! empty($proxy['ports']) ? '跳跃端口' : null,
            ])),
            'tuic' => implode(' · ', array_filter([
                'v5',
                strtoupper((string) ($proxy['congestion_control'] ?? 'bbr')),
            ])),
            default => strtoupper($type),
        };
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
     * Analyze compatibility of parsed proxies against a specific client format.
     *
     * @param  array<int, array<string, mixed>>  $proxies
     * @return array{supported_count: int, skipped_count: int, warning: ?string}
     */
    private function analyzeCompatibility(array $proxies, string $format): array
    {
        $supported = 0;
        $skippedReasons = [];

        foreach ($proxies as $proxy) {
            $reason = $this->incompatibilityReason($proxy, $format);
            if ($reason === null) {
                $supported++;
            } else {
                $skippedReasons[$reason] = ($skippedReasons[$reason] ?? 0) + 1;
            }
        }

        $skipped = count($proxies) - $supported;
        if ($skipped === 0) {
            return [
                'supported_count' => $supported,
                'skipped_count' => 0,
                'warning' => null,
            ];
        }

        $parts = [];
        foreach ($skippedReasons as $label => $cnt) {
            $parts[] = "{$label} ({$cnt})";
        }

        $clientName = $this->clients()[$format]['short'] ?? strtoupper($format);
        $warning = "{$clientName} 原生不支持 ".implode('、', $parts)."，已自动跳过 {$skipped} 个不兼容节点（可用 {$supported} 个）。";

        return [
            'supported_count' => $supported,
            'skipped_count' => $skipped,
            'warning' => $warning,
        ];
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function incompatibilityReason(array $proxy, string $format): ?string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));

        return match ($format) {
            'singbox' => $type === 'ssr' ? 'SSR' : null,
            'surge' => match ($type) {
                'vless' => 'VLESS',
                'ssr' => 'SSR',
                default => null,
            },
            'quanx' => match (true) {
                $type === 'hysteria2' => 'Hysteria2',
                $type === 'tuic' => 'TUIC',
                $type === 'vless' && (($proxy['security'] ?? 'none') === 'reality') => 'VLESS Reality',
                $type === 'vless' && ! in_array((string) ($proxy['network'] ?? 'tcp'), ['tcp', 'ws'], true) => 'VLESS '.strtoupper((string) ($proxy['network'] ?? '')),
                default => null,
            },
            default => null,
        };
    }

    /**
     * Generate Clash / Mihomo YAML configuration matching the reference 3-group + full ruleset format.
     *
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateClash(array $proxies, bool $forPreview = false): string
    {
        $lines = [
            'mixed-port: 7890',
            'socks-port: 7891',
            'redir-port: 7892',
            'allow-lan: true',
            'mode: rule',
            'log-level: silent',
            "external-controller: '0.0.0.0:9090'",
            "secret: ''",
            'proxies:',
        ];

        $names = [];
        foreach ($proxies as $proxy) {
            $clashProxy = $this->buildClashProxy($proxy);
            if ($clashProxy === null) {
                continue;
            }
            $names[] = (string) $clashProxy['name'];
            $lines[] = '  - '.$this->yamlFlowMap($clashProxy);
        }

        $selectProxies = $names !== [] ? $names : ['DIRECT'];

        $lines[] = 'proxy-groups:';
        $lines[] = '  - '.$this->yamlFlowMap([
            'name' => '节点选择',
            'type' => 'select',
            'proxies' => $selectProxies,
        ]);
        $lines[] = '  - '.$this->yamlFlowMap([
            'name' => '绕过选择',
            'type' => 'select',
            'proxies' => ['DIRECT', '节点选择'],
        ]);
        $lines[] = '  - '.$this->yamlFlowMap([
            'name' => '漏网之鱼',
            'type' => 'select',
            'proxies' => ['节点选择', 'DIRECT'],
        ]);

        $rules = $this->loadClashRules();
        $totalRules = count($rules);

        $lines[] = 'rules:';
        if ($forPreview && $totalRules > (self::CLASH_PREVIEW_HEAD_RULES + self::CLASH_PREVIEW_TAIL_RULES)) {
            $head = array_slice($rules, 0, self::CLASH_PREVIEW_HEAD_RULES);
            $tail = array_slice($rules, -self::CLASH_PREVIEW_TAIL_RULES);
            $omitted = $totalRules - count($head) - count($tail);

            foreach ($head as $rule) {
                $lines[] = '  - '.$this->yamlSingleQuote($rule);
            }
            $lines[] = "  # ... 已省略中间 {$omitted} 条分流规则（共 {$totalRules} 条，HTTP 订阅链接 / 下载文件 / 复制全文均包含完整规则） ...";
            foreach ($tail as $rule) {
                $lines[] = '  - '.$this->yamlSingleQuote($rule);
            }
        } else {
            foreach ($rules as $rule) {
                $lines[] = '  - '.$this->yamlSingleQuote($rule);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Build a single Clash / Mihomo proxy map for any supported protocol.
     *
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>|null
     */
    private function buildClashProxy(array $proxy): ?array
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        $name = (string) $proxy['name'];
        $server = (string) $proxy['server'];
        $port = (int) $proxy['port'];
        $udp = (bool) ($proxy['udp'] ?? true);

        return match ($type) {
            'socks5' => $this->filterEmptyValues([
                'name' => $name,
                'type' => 'socks5',
                'server' => $server,
                'port' => $port,
                'username' => (string) ($proxy['username'] ?? ''),
                'password' => (string) ($proxy['password'] ?? ''),
                'udp' => $udp,
            ]),
            'http' => $this->filterEmptyValues([
                'name' => $name,
                'type' => 'http',
                'server' => $server,
                'port' => $port,
                'username' => (string) ($proxy['username'] ?? ''),
                'password' => (string) ($proxy['password'] ?? ''),
                'tls' => ! empty($proxy['tls']) ? true : null,
                'sni' => (string) ($proxy['sni'] ?? ''),
                'skip-cert-verify' => ! empty($proxy['skip_cert_verify']) ? true : null,
            ]),
            'ss' => $this->buildClashShadowsocks($proxy),
            'ssr' => $this->filterEmptyValues([
                'name' => $name,
                'type' => 'ssr',
                'server' => $server,
                'port' => $port,
                'cipher' => (string) ($proxy['cipher'] ?? 'aes-256-cfb'),
                'password' => (string) ($proxy['password'] ?? ''),
                'obfs' => (string) ($proxy['obfs'] ?? 'plain'),
                'protocol' => (string) ($proxy['protocol'] ?? 'origin'),
                'obfs-param' => (string) ($proxy['obfs_param'] ?? ''),
                'protocol-param' => (string) ($proxy['protocol_param'] ?? ''),
                'udp' => $udp,
            ]),
            'vmess' => $this->buildClashVmess($proxy),
            'vless' => $this->buildClashVless($proxy),
            'trojan' => $this->buildClashTrojan($proxy),
            'hysteria2' => $this->buildClashHysteria2($proxy),
            'tuic' => $this->buildClashTuic($proxy),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashShadowsocks(array $proxy): array
    {
        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'ss',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'cipher' => (string) ($proxy['cipher'] ?? 'aes-256-gcm'),
            'password' => (string) ($proxy['password'] ?? ''),
            'udp' => (bool) ($proxy['udp'] ?? true),
        ];

        if (! empty($proxy['plugin'])) {
            $item['plugin'] = (string) $proxy['plugin'];
            if (! empty($proxy['plugin_opts']) && is_array($proxy['plugin_opts'])) {
                $item['plugin-opts'] = $proxy['plugin_opts'];
            }
        }
        if (! empty($proxy['tfo'])) {
            $item['tfo'] = true;
        }
        if (! empty($proxy['uot'])) {
            $item['udp-over-tcp'] = true;
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashVmess(array $proxy): array
    {
        $tls = (bool) ($proxy['tls'] ?? false);
        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'vmess',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'uuid' => (string) ($proxy['uuid'] ?? ''),
            'alterId' => (int) ($proxy['alter_id'] ?? 0),
            'cipher' => (string) ($proxy['cipher'] ?? 'auto'),
            'udp' => (bool) ($proxy['udp'] ?? true),
        ];

        if ($tls) {
            $item['tls'] = true;
            if (! empty($proxy['sni'])) {
                $item['servername'] = (string) $proxy['sni'];
            }
            $item['skip-cert-verify'] = (bool) ($proxy['skip_cert_verify'] ?? false);
            if (! empty($proxy['fingerprint'])) {
                $item['client-fingerprint'] = (string) $proxy['fingerprint'];
            }
            if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
                $item['alpn'] = array_values($proxy['alpn']);
            }
        }

        $this->attachClashTransport($item, $proxy);

        return $item;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashVless(array $proxy): array
    {
        $security = strtolower((string) ($proxy['security'] ?? (($proxy['tls'] ?? false) ? 'tls' : 'none')));
        $tls = in_array($security, ['tls', 'reality'], true) || (bool) ($proxy['tls'] ?? false);

        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'vless',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'uuid' => (string) ($proxy['uuid'] ?? ''),
            'udp' => (bool) ($proxy['udp'] ?? true),
        ];

        if ($tls) {
            $item['tls'] = true;
        }
        if (! empty($proxy['flow'])) {
            $item['flow'] = (string) $proxy['flow'];
        }
        if (! empty($proxy['packet_encoding'])) {
            $item['packet-encoding'] = (string) $proxy['packet_encoding'];
        }

        $this->attachClashTransport($item, $proxy);

        if ($tls) {
            if (! empty($proxy['sni'])) {
                $item['servername'] = (string) $proxy['sni'];
            }
            if ($security === 'reality') {
                $realityOpts = [
                    'public-key' => (string) ($proxy['public_key'] ?? ''),
                ];
                if (($proxy['short_id'] ?? '') !== '') {
                    $realityOpts['short-id'] = (string) $proxy['short_id'];
                }
                $item['reality-opts'] = $realityOpts;
                $item['client-fingerprint'] = (string) (($proxy['fingerprint'] ?? '') ?: 'chrome');
            } else {
                $item['skip-cert-verify'] = (bool) ($proxy['skip_cert_verify'] ?? false);
                if (! empty($proxy['fingerprint'])) {
                    $item['client-fingerprint'] = (string) $proxy['fingerprint'];
                }
            }
            if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
                $item['alpn'] = array_values($proxy['alpn']);
            }
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashTrojan(array $proxy): array
    {
        $security = strtolower((string) ($proxy['security'] ?? 'tls'));
        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'trojan',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'password' => (string) ($proxy['password'] ?? ''),
            'udp' => (bool) ($proxy['udp'] ?? true),
        ];

        if (! empty($proxy['sni'])) {
            $item['sni'] = (string) $proxy['sni'];
        }
        if ($security === 'reality') {
            $realityOpts = [
                'public-key' => (string) ($proxy['public_key'] ?? ''),
            ];
            if (($proxy['short_id'] ?? '') !== '') {
                $realityOpts['short-id'] = (string) $proxy['short_id'];
            }
            $item['reality-opts'] = $realityOpts;
            $item['client-fingerprint'] = (string) (($proxy['fingerprint'] ?? '') ?: 'chrome');
        } else {
            $item['skip-cert-verify'] = (bool) ($proxy['skip_cert_verify'] ?? false);
            if (! empty($proxy['fingerprint'])) {
                $item['client-fingerprint'] = (string) $proxy['fingerprint'];
            }
        }

        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $item['alpn'] = array_values($proxy['alpn']);
        }

        $this->attachClashTransport($item, $proxy);

        return $item;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashHysteria2(array $proxy): array
    {
        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'hysteria2',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'password' => (string) ($proxy['password'] ?? ''),
        ];

        if (! empty($proxy['ports'])) {
            $item['ports'] = (string) $proxy['ports'];
        }
        if (! empty($proxy['sni'])) {
            $item['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['obfs'])) {
            $item['obfs'] = (string) $proxy['obfs'];
            if (isset($proxy['obfs_password']) && $proxy['obfs_password'] !== '') {
                $item['obfs-password'] = (string) $proxy['obfs_password'];
            }
        }
        if (! empty($proxy['up'])) {
            $item['up'] = (string) $proxy['up'];
        }
        if (! empty($proxy['down'])) {
            $item['down'] = (string) $proxy['down'];
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $item['alpn'] = array_values($proxy['alpn']);
        }
        if (! empty($proxy['fingerprint'])) {
            $item['fingerprint'] = (string) $proxy['fingerprint'];
        }
        if (! empty($proxy['fast_open'])) {
            $item['fast-open'] = true;
        }
        if (array_key_exists('skip_cert_verify', $proxy)) {
            $item['skip-cert-verify'] = (bool) $proxy['skip_cert_verify'];
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildClashTuic(array $proxy): array
    {
        $item = [
            'name' => (string) $proxy['name'],
            'type' => 'tuic',
            'server' => (string) $proxy['server'],
            'port' => (int) $proxy['port'],
            'uuid' => (string) ($proxy['uuid'] ?? ''),
            'password' => (string) ($proxy['password'] ?? ''),
        ];

        if (! empty($proxy['sni'])) {
            $item['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $item['alpn'] = array_values($proxy['alpn']);
        }
        if (! empty($proxy['congestion_control'])) {
            $item['congestion-controller'] = (string) $proxy['congestion_control'];
        }
        if (! empty($proxy['udp_relay_mode'])) {
            $item['udp-relay-mode'] = (string) $proxy['udp_relay_mode'];
        }
        if (! empty($proxy['disable_sni'])) {
            $item['disable-sni'] = true;
        }
        if (! empty($proxy['reduce_rtt'])) {
            $item['reduce-rtt'] = true;
        }
        if (! empty($proxy['skip_cert_verify'])) {
            $item['skip-cert-verify'] = true;
        }

        return $item;
    }

    /**
     * Attach Clash network + transport opts (ws-opts, grpc-opts, h2-opts, http-opts) to a node map.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $proxy
     */
    private function attachClashTransport(array &$item, array $proxy): void
    {
        $network = strtolower((string) ($proxy['network'] ?? 'tcp'));

        if ($network === 'ws' || $network === 'httpupgrade') {
            $item['network'] = 'ws';
            $wsOpts = [
                'path' => (string) (($proxy['ws_path'] ?? '') ?: '/'),
            ];
            if (! empty($proxy['ws_host'])) {
                $wsOpts['headers'] = ['Host' => (string) $proxy['ws_host']];
            }
            if ($network === 'httpupgrade') {
                $wsOpts['v2ray-http-upgrade'] = true;
            }
            $item['ws-opts'] = $wsOpts;

            return;
        }

        if ($network === 'grpc') {
            $item['network'] = 'grpc';
            $item['grpc-opts'] = [
                'grpc-service-name' => (string) ($proxy['grpc_service_name'] ?? ''),
            ];

            return;
        }

        if ($network === 'h2') {
            $item['network'] = 'h2';
            $h2Opts = [
                'path' => (string) (($proxy['h2_path'] ?? '') ?: '/'),
            ];
            if (! empty($proxy['h2_host']) && is_array($proxy['h2_host'])) {
                $h2Opts['host'] = array_values($proxy['h2_host']);
            }
            $item['h2-opts'] = $h2Opts;

            return;
        }

        if ($network === 'http') {
            $item['network'] = 'http';
            $httpOpts = [
                'method' => 'GET',
                'path' => [(string) (($proxy['h2_path'] ?? '') ?: '/')],
            ];
            if (! empty($proxy['h2_host']) && is_array($proxy['h2_host'])) {
                $httpOpts['headers'] = ['Host' => array_values($proxy['h2_host'])];
            }
            $item['http-opts'] = $httpOpts;
        }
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
        $nodeOutbounds = [];
        $tags = [];

        foreach ($proxies as $proxy) {
            $outbound = $this->buildSingboxOutbound($proxy);
            if ($outbound === null) {
                continue;
            }
            $tags[] = (string) $outbound['tag'];
            $nodeOutbounds[] = $outbound;
        }

        $selectorMembers = $tags !== [] ? $tags : ['direct'];

        $outbounds = [
            [
                'type' => 'selector',
                'tag' => '节点选择',
                'outbounds' => $selectorMembers,
                'default' => $selectorMembers[0],
            ],
            [
                'type' => 'selector',
                'tag' => '绕过选择',
                'outbounds' => ['direct', '节点选择'],
                'default' => 'direct',
            ],
            [
                'type' => 'selector',
                'tag' => '漏网之鱼',
                'outbounds' => ['节点选择', 'direct'],
                'default' => '节点选择',
            ],
            ...$nodeOutbounds,
            [
                'type' => 'direct',
                'tag' => 'direct',
            ],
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
                        'outbound' => '绕过选择',
                    ],
                ],
                'final' => '漏网之鱼',
            ],
        ];

        return (json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')."\n";
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>|null
     */
    private function buildSingboxOutbound(array $proxy): ?array
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        $tag = (string) $proxy['name'];
        $server = (string) $proxy['server'];
        $port = (int) $proxy['port'];

        if ($type === 'socks5') {
            $item = [
                'type' => 'socks',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'version' => '5',
            ];
            if (($proxy['username'] ?? '') !== '') {
                $item['username'] = (string) $proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $item['password'] = (string) $proxy['password'];
            }

            return $item;
        }

        if ($type === 'http') {
            $item = [
                'type' => 'http',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
            ];
            if (($proxy['username'] ?? '') !== '') {
                $item['username'] = (string) $proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $item['password'] = (string) $proxy['password'];
            }
            if (! empty($proxy['tls'])) {
                $item['tls'] = $this->buildSingboxTls($proxy, true);
            }

            return $item;
        }

        if ($type === 'ss') {
            $item = [
                'type' => 'shadowsocks',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'method' => (string) ($proxy['cipher'] ?? 'aes-256-gcm'),
                'password' => (string) ($proxy['password'] ?? ''),
            ];
            if (! empty($proxy['plugin'])) {
                $pluginName = $proxy['plugin'] === 'obfs' ? 'obfs-local' : (string) $proxy['plugin'];
                $item['plugin'] = $pluginName;
                $pluginOpts = $this->formatSsPluginOptsForSingbox((string) $proxy['plugin'], (array) ($proxy['plugin_opts'] ?? []));
                if ($pluginOpts !== '') {
                    $item['plugin_opts'] = $pluginOpts;
                }
            }
            if (! empty($proxy['uot'])) {
                $item['udp_over_tcp'] = true;
            }

            return $item;
        }

        if ($type === 'vmess') {
            $item = [
                'type' => 'vmess',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'uuid' => (string) ($proxy['uuid'] ?? ''),
                'security' => (string) ($proxy['cipher'] ?? 'auto'),
                'alter_id' => (int) ($proxy['alter_id'] ?? 0),
            ];
            if (! empty($proxy['tls'])) {
                $item['tls'] = $this->buildSingboxTls($proxy, true);
            }
            $transport = $this->buildSingboxTransport($proxy);
            if ($transport !== null) {
                $item['transport'] = $transport;
            }

            return $item;
        }

        if ($type === 'vless') {
            $item = [
                'type' => 'vless',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'uuid' => (string) ($proxy['uuid'] ?? ''),
            ];
            if (! empty($proxy['flow'])) {
                $item['flow'] = (string) $proxy['flow'];
            }
            if (! empty($proxy['packet_encoding'])) {
                $item['packet_encoding'] = (string) $proxy['packet_encoding'];
            }
            $security = strtolower((string) ($proxy['security'] ?? (($proxy['tls'] ?? false) ? 'tls' : 'none')));
            if (in_array($security, ['tls', 'reality'], true) || ! empty($proxy['tls'])) {
                $item['tls'] = $this->buildSingboxTls($proxy, true, $security === 'reality');
            }
            $transport = $this->buildSingboxTransport($proxy);
            if ($transport !== null) {
                $item['transport'] = $transport;
            }

            return $item;
        }

        if ($type === 'trojan') {
            $item = [
                'type' => 'trojan',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'password' => (string) ($proxy['password'] ?? ''),
            ];
            $security = strtolower((string) ($proxy['security'] ?? 'tls'));
            if ($security !== 'none') {
                $item['tls'] = $this->buildSingboxTls($proxy, true, $security === 'reality');
            }
            $transport = $this->buildSingboxTransport($proxy);
            if ($transport !== null) {
                $item['transport'] = $transport;
            }

            return $item;
        }

        if ($type === 'hysteria2') {
            $item = [
                'type' => 'hysteria2',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'password' => (string) ($proxy['password'] ?? ''),
                'tls' => $this->buildSingboxTls($proxy, true),
            ];
            if (! empty($proxy['up'])) {
                $upMbps = $this->extractMbps($proxy['up']);
                if ($upMbps !== null) {
                    $item['up_mbps'] = $upMbps;
                }
            }
            if (! empty($proxy['down'])) {
                $downMbps = $this->extractMbps($proxy['down']);
                if ($downMbps !== null) {
                    $item['down_mbps'] = $downMbps;
                }
            }
            if (! empty($proxy['obfs'])) {
                $item['obfs'] = [
                    'type' => (string) $proxy['obfs'],
                    'password' => (string) ($proxy['obfs_password'] ?? ''),
                ];
            }

            return $item;
        }

        if ($type === 'tuic') {
            $item = [
                'type' => 'tuic',
                'tag' => $tag,
                'server' => $server,
                'server_port' => $port,
                'uuid' => (string) ($proxy['uuid'] ?? ''),
                'password' => (string) ($proxy['password'] ?? ''),
                'congestion_control' => (string) ($proxy['congestion_control'] ?? 'bbr'),
                'udp_relay_mode' => (string) ($proxy['udp_relay_mode'] ?? 'native'),
                'tls' => $this->buildSingboxTls($proxy, true),
            ];
            if (! empty($proxy['reduce_rtt'])) {
                $item['zero_rtt_handshake'] = true;
            }

            return $item;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>
     */
    private function buildSingboxTls(array $proxy, bool $enabled, bool $isReality = false): array
    {
        $tls = ['enabled' => $enabled];

        if (! empty($proxy['sni']) && empty($proxy['disable_sni'])) {
            $tls['server_name'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['skip_cert_verify']) && ! $isReality) {
            $tls['insecure'] = true;
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $tls['alpn'] = array_values($proxy['alpn']);
        }
        if (! empty($proxy['fingerprint']) || $isReality) {
            $tls['utls'] = [
                'enabled' => true,
                'fingerprint' => (string) (($proxy['fingerprint'] ?? '') ?: 'chrome'),
            ];
        }
        if ($isReality) {
            $reality = [
                'enabled' => true,
                'public_key' => (string) ($proxy['public_key'] ?? ''),
            ];
            if (($proxy['short_id'] ?? '') !== '') {
                $reality['short_id'] = (string) $proxy['short_id'];
            }
            $tls['reality'] = $reality;
        }

        return $tls;
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array<string, mixed>|null
     */
    private function buildSingboxTransport(array $proxy): ?array
    {
        $network = strtolower((string) ($proxy['network'] ?? 'tcp'));

        if ($network === 'ws') {
            [$cleanPath, $earlyData] = $this->extractWsEarlyData((string) (($proxy['ws_path'] ?? '') ?: '/'));
            $transport = [
                'type' => 'ws',
                'path' => $cleanPath,
            ];
            if (! empty($proxy['ws_host'])) {
                $transport['headers'] = ['Host' => (string) $proxy['ws_host']];
            }
            if ($earlyData !== null) {
                $transport['max_early_data'] = $earlyData;
                $transport['early_data_header_name'] = 'Sec-WebSocket-Protocol';
            }

            return $transport;
        }

        if ($network === 'httpupgrade') {
            $transport = [
                'type' => 'httpupgrade',
                'path' => (string) (($proxy['ws_path'] ?? '') ?: '/'),
            ];
            if (! empty($proxy['ws_host'])) {
                $transport['host'] = (string) $proxy['ws_host'];
            }

            return $transport;
        }

        if ($network === 'grpc') {
            return [
                'type' => 'grpc',
                'service_name' => (string) ($proxy['grpc_service_name'] ?? ''),
            ];
        }

        if ($network === 'h2' || $network === 'http') {
            $transport = [
                'type' => 'http',
                'path' => (string) (($proxy['h2_path'] ?? '') ?: '/'),
            ];
            if (! empty($proxy['h2_host']) && is_array($proxy['h2_host'])) {
                $transport['host'] = array_values($proxy['h2_host']);
            }

            return $transport;
        }

        return null;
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
        $skipped = 0;

        foreach ($proxies as $proxy) {
            $line = $this->buildSurgeProxyLine($proxy);
            if ($line === null) {
                $skipped++;

                continue;
            }
            $names[] = $line['name'];
            $lines[] = $line['line'];
        }

        if ($skipped > 0) {
            $lines[] = "# 已自动跳过 {$skipped} 个 Surge 不支持的节点（如 VLESS / SSR）";
        }

        $selectList = $names !== [] ? implode(', ', $names) : 'DIRECT';
        $lines[] = '';
        $lines[] = '[Proxy Group]';
        $lines[] = '节点选择 = select, '.$selectList;
        $lines[] = '绕过选择 = select, DIRECT, 节点选择';
        $lines[] = '漏网之鱼 = select, 节点选择, DIRECT';
        $lines[] = '';
        $lines[] = '[Rule]';
        $lines[] = 'IP-CIDR,192.168.0.0/16,绕过选择,no-resolve';
        $lines[] = 'IP-CIDR,10.0.0.0/8,绕过选择,no-resolve';
        $lines[] = 'IP-CIDR,172.16.0.0/12,绕过选择,no-resolve';
        $lines[] = 'IP-CIDR,127.0.0.0/8,绕过选择,no-resolve';
        $lines[] = 'GEOIP,CN,绕过选择';
        $lines[] = 'FINAL,漏网之鱼';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return array{name: string, line: string}|null
     */
    private function buildSurgeProxyLine(array $proxy): ?array
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        $name = str_replace(['=', ','], '_', (string) $proxy['name']);
        $server = (string) $proxy['server'];
        $port = (string) ((int) $proxy['port']);

        if ($type === 'socks5') {
            $parts = ['socks5', $server, $port];
            if (($proxy['username'] ?? '') !== '') {
                $parts[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $parts[] = 'password='.$proxy['password'];
            }
            $parts[] = 'udp-relay=true';

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'http') {
            $scheme = ! empty($proxy['tls']) ? 'https' : 'http';
            $parts = [$scheme, $server, $port];
            if (($proxy['username'] ?? '') !== '') {
                $parts[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $parts[] = 'password='.$proxy['password'];
            }
            if (! empty($proxy['sni'])) {
                $parts[] = 'sni='.$proxy['sni'];
            }
            if (! empty($proxy['skip_cert_verify'])) {
                $parts[] = 'skip-cert-verify=true';
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'ss') {
            $parts = [
                'ss',
                $server,
                $port,
                'encrypt-method='.($proxy['cipher'] ?? 'aes-256-gcm'),
                'password='.($proxy['password'] ?? ''),
                'udp-relay=true',
            ];
            if (($proxy['plugin'] ?? '') === 'obfs') {
                $opts = (array) ($proxy['plugin_opts'] ?? []);
                $parts[] = 'obfs='.($opts['mode'] ?? 'http');
                if (! empty($opts['host'])) {
                    $parts[] = 'obfs-host='.$opts['host'];
                }
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'vmess') {
            $parts = [
                'vmess',
                $server,
                $port,
                'username='.($proxy['uuid'] ?? ''),
                'vmess-aead='.(((int) ($proxy['alter_id'] ?? 0)) === 0 ? 'true' : 'false'),
            ];
            if (! empty($proxy['tls'])) {
                $parts[] = 'tls=true';
                if (! empty($proxy['sni'])) {
                    $parts[] = 'sni='.$proxy['sni'];
                }
                if (! empty($proxy['skip_cert_verify'])) {
                    $parts[] = 'skip-cert-verify=true';
                }
            }
            if (($proxy['network'] ?? 'tcp') === 'ws') {
                $parts[] = 'ws=true';
                $parts[] = 'ws-path='.(($proxy['ws_path'] ?? '') ?: '/');
                if (! empty($proxy['ws_host'])) {
                    $parts[] = 'ws-headers=Host:'.$proxy['ws_host'];
                }
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'trojan') {
            $parts = [
                'trojan',
                $server,
                $port,
                'password='.($proxy['password'] ?? ''),
            ];
            if (! empty($proxy['sni'])) {
                $parts[] = 'sni='.$proxy['sni'];
            }
            if (! empty($proxy['skip_cert_verify'])) {
                $parts[] = 'skip-cert-verify=true';
            }
            if (($proxy['network'] ?? 'tcp') === 'ws') {
                $parts[] = 'ws=true';
                $parts[] = 'ws-path='.(($proxy['ws_path'] ?? '') ?: '/');
                if (! empty($proxy['ws_host'])) {
                    $parts[] = 'ws-headers=Host:'.$proxy['ws_host'];
                }
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'hysteria2') {
            $parts = [
                'hysteria2',
                $server,
                $port,
                'password='.($proxy['password'] ?? ''),
            ];
            if (! empty($proxy['sni'])) {
                $parts[] = 'sni='.$proxy['sni'];
            }
            if (! empty($proxy['skip_cert_verify'])) {
                $parts[] = 'skip-cert-verify=true';
            }
            $down = $this->extractMbps($proxy['down'] ?? null);
            if ($down !== null) {
                $parts[] = 'download-bandwidth='.$down;
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        if ($type === 'tuic') {
            $parts = [
                'tuic-v5',
                $server,
                $port,
                'uuid='.($proxy['uuid'] ?? ''),
                'password='.($proxy['password'] ?? ''),
            ];
            if (! empty($proxy['sni'])) {
                $parts[] = 'sni='.$proxy['sni'];
            }
            if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
                $parts[] = 'alpn='.implode('/', $proxy['alpn']);
            }
            if (! empty($proxy['skip_cert_verify'])) {
                $parts[] = 'skip-cert-verify=true';
            }

            return ['name' => $name, 'line' => $name.' = '.implode(', ', $parts)];
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function generateQuanx(array $proxies): string
    {
        $lines = [];
        $skipped = 0;

        foreach ($proxies as $proxy) {
            $line = $this->buildQuanxLine($proxy);
            if ($line === null) {
                $skipped++;

                continue;
            }
            $lines[] = $line;
        }

        if ($lines === [] && $skipped > 0) {
            return "; 当前批次中的 {$skipped} 个节点均不被 Quantumult X 原生支持（如 Hysteria2 / TUIC / VLESS Reality）\n";
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function buildQuanxLine(array $proxy): ?string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $tag = str_replace([',', '='], '_', (string) $proxy['name']);

        if ($type === 'socks5') {
            $fields = ["socks5={$host}:{$port}"];
            if (($proxy['username'] ?? '') !== '') {
                $fields[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $fields[] = 'password='.$proxy['password'];
            }
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'http') {
            $fields = ["http={$host}:{$port}"];
            if (($proxy['username'] ?? '') !== '') {
                $fields[] = 'username='.$proxy['username'];
            }
            if (($proxy['password'] ?? '') !== '') {
                $fields[] = 'password='.$proxy['password'];
            }
            if (! empty($proxy['tls'])) {
                $fields[] = 'over-tls=true';
                if (! empty($proxy['sni'])) {
                    $fields[] = 'tls-host='.$proxy['sni'];
                }
                if (! empty($proxy['skip_cert_verify'])) {
                    $fields[] = 'tls-verification=false';
                }
            }
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'ss') {
            $fields = [
                "shadowsocks={$host}:{$port}",
                'method='.($proxy['cipher'] ?? 'aes-256-gcm'),
                'password='.($proxy['password'] ?? ''),
            ];
            if (($proxy['plugin'] ?? '') === 'obfs') {
                $opts = (array) ($proxy['plugin_opts'] ?? []);
                $fields[] = 'obfs='.($opts['mode'] ?? 'http');
                if (! empty($opts['host'])) {
                    $fields[] = 'obfs-host='.$opts['host'];
                }
            } elseif (($proxy['plugin'] ?? '') === 'v2ray-plugin') {
                $opts = (array) ($proxy['plugin_opts'] ?? []);
                $fields[] = 'obfs='.(! empty($opts['tls']) ? 'wss' : 'ws');
                if (! empty($opts['host'])) {
                    $fields[] = 'obfs-host='.$opts['host'];
                }
                if (! empty($opts['path'])) {
                    $fields[] = 'obfs-uri='.$opts['path'];
                }
            }
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'ssr') {
            $fields = [
                "shadowsocks={$host}:{$port}",
                'method='.($proxy['cipher'] ?? 'aes-256-cfb'),
                'password='.($proxy['password'] ?? ''),
                'ssr-protocol='.($proxy['protocol'] ?? 'origin'),
            ];
            if (! empty($proxy['protocol_param'])) {
                $fields[] = 'ssr-protocol-param='.$proxy['protocol_param'];
            }
            $fields[] = 'obfs='.($proxy['obfs'] ?? 'plain');
            if (! empty($proxy['obfs_param'])) {
                $fields[] = 'obfs-host='.$proxy['obfs_param'];
            }
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'vmess') {
            $fields = [
                "vmess={$host}:{$port}",
                'method='.($proxy['cipher'] ?? 'auto'),
                'password='.($proxy['uuid'] ?? ''),
            ];
            $tls = ! empty($proxy['tls']);
            $network = strtolower((string) ($proxy['network'] ?? 'tcp'));
            if ($network === 'ws') {
                $fields[] = 'obfs='.($tls ? 'wss' : 'ws');
                if (! empty($proxy['ws_host']) || ! empty($proxy['sni'])) {
                    $fields[] = 'obfs-host='.(string) (($proxy['ws_host'] ?? '') ?: ($proxy['sni'] ?? ''));
                }
                $fields[] = 'obfs-uri='.(($proxy['ws_path'] ?? '') ?: '/');
            } elseif ($tls) {
                $fields[] = 'obfs=over-tls';
                if (! empty($proxy['sni'])) {
                    $fields[] = 'obfs-host='.$proxy['sni'];
                }
            }
            if ($tls && ! empty($proxy['skip_cert_verify'])) {
                $fields[] = 'tls-verification=false';
            }
            $fields[] = 'aead='.(((int) ($proxy['alter_id'] ?? 0)) === 0 ? 'true' : 'false');
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'vless') {
            $security = strtolower((string) ($proxy['security'] ?? (($proxy['tls'] ?? false) ? 'tls' : 'none')));
            $network = strtolower((string) ($proxy['network'] ?? 'tcp'));
            if ($security === 'reality' || ! in_array($network, ['tcp', 'ws'], true)) {
                return null;
            }
            $tls = $security === 'tls' || ! empty($proxy['tls']);
            $fields = [
                "vless={$host}:{$port}",
                'method=none',
                'password='.($proxy['uuid'] ?? ''),
            ];
            if ($network === 'ws') {
                $fields[] = 'obfs='.($tls ? 'wss' : 'ws');
                if (! empty($proxy['ws_host']) || ! empty($proxy['sni'])) {
                    $fields[] = 'obfs-host='.(string) (($proxy['ws_host'] ?? '') ?: ($proxy['sni'] ?? ''));
                }
                $fields[] = 'obfs-uri='.(($proxy['ws_path'] ?? '') ?: '/');
            } elseif ($tls) {
                $fields[] = 'obfs=over-tls';
                if (! empty($proxy['sni'])) {
                    $fields[] = 'obfs-host='.$proxy['sni'];
                }
            }
            if ($tls && ! empty($proxy['skip_cert_verify'])) {
                $fields[] = 'tls-verification=false';
            }
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        if ($type === 'trojan') {
            $fields = [
                "trojan={$host}:{$port}",
                'password='.($proxy['password'] ?? ''),
                'over-tls=true',
            ];
            if (! empty($proxy['sni'])) {
                $fields[] = 'tls-host='.$proxy['sni'];
            }
            if (! empty($proxy['skip_cert_verify'])) {
                $fields[] = 'tls-verification=false';
            }
            if (($proxy['network'] ?? 'tcp') === 'ws') {
                $fields[] = 'obfs=wss';
                if (! empty($proxy['ws_host'])) {
                    $fields[] = 'obfs-host='.$proxy['ws_host'];
                }
                $fields[] = 'obfs-uri='.(($proxy['ws_path'] ?? '') ?: '/');
            }
            $fields[] = 'udp-relay=true';
            $fields[] = 'fast-open=false';
            $fields[] = 'tag='.$tag;

            return implode(', ', $fields);
        }

        return null;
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
     * Format a normalized proxy entry into its standard share URI.
     *
     * @param  array<string, mixed>  $proxy
     */
    private function formatStandardUri(array $proxy): string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));

        return match ($type) {
            'ss' => $this->formatShadowsocksUri($proxy),
            'ssr' => $this->formatShadowsocksRUri($proxy),
            'vmess' => $this->formatVmessUri($proxy),
            'vless' => $this->formatVlessUri($proxy),
            'trojan' => $this->formatTrojanUri($proxy),
            'hysteria2' => $this->formatHysteria2Uri($proxy),
            'tuic' => $this->formatTuicUri($proxy),
            default => $this->formatSocksOrHttpStandardUri($proxy),
        };
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatSocksOrHttpStandardUri(array $proxy): string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        $scheme = $type === 'http'
            ? (! empty($proxy['tls']) ? 'https' : 'http')
            : 'socks5';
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
     * Shadowrocket native URI (uses socks://base64 for SOCKS5/HTTP; standard URIs for modern protocols).
     *
     * @param  array<string, mixed>  $proxy
     */
    private function formatShadowrocketUri(array $proxy): string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        if (! in_array($type, ['socks5', 'http'], true)) {
            return $this->formatStandardUri($proxy);
        }

        $scheme = $type === 'http' ? 'http' : 'socks';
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
     * V2Ray/v2rayNG compatible URI.
     *
     * @param  array<string, mixed>  $proxy
     */
    private function formatV2rayUri(array $proxy): string
    {
        $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
        if (! in_array($type, ['socks5', 'http'], true)) {
            return $this->formatStandardUri($proxy);
        }

        $scheme = $type === 'http' ? 'http' : 'socks';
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

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatShadowsocksUri(array $proxy): string
    {
        $cipher = (string) ($proxy['cipher'] ?? 'aes-256-gcm');
        $password = (string) ($proxy['password'] ?? '');
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $name = rawurlencode((string) $proxy['name']);

        $userinfo = str_starts_with($cipher, '2022-')
            ? rawurlencode($cipher).':'.rawurlencode($password)
            : $this->base64UrlEncode("{$cipher}:{$password}");

        $query = [];
        if (! empty($proxy['plugin'])) {
            $pluginStr = $this->formatSsPluginForUri((string) $proxy['plugin'], (array) ($proxy['plugin_opts'] ?? []));
            if ($pluginStr !== '') {
                $query['plugin'] = $pluginStr;
            }
        }
        if (! empty($proxy['tfo'])) {
            $query['tfo'] = '1';
        }
        if (! empty($proxy['uot'])) {
            $query['uot'] = '1';
        }

        $qs = $this->buildQueryString($query);

        return "ss://{$userinfo}@{$host}:{$port}{$qs}#{$name}";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatShadowsocksRUri(array $proxy): string
    {
        $server = (string) $proxy['server'];
        $port = (int) $proxy['port'];
        $protocol = (string) ($proxy['protocol'] ?? 'origin');
        $cipher = (string) ($proxy['cipher'] ?? 'aes-256-cfb');
        $obfs = (string) ($proxy['obfs'] ?? 'plain');
        $passwordB64 = $this->base64UrlEncode((string) ($proxy['password'] ?? ''));

        $params = [];
        if (! empty($proxy['obfs_param'])) {
            $params[] = 'obfsparam='.$this->base64UrlEncode((string) $proxy['obfs_param']);
        }
        if (! empty($proxy['protocol_param'])) {
            $params[] = 'protoparam='.$this->base64UrlEncode((string) $proxy['protocol_param']);
        }
        if (! empty($proxy['name'])) {
            $params[] = 'remarks='.$this->base64UrlEncode((string) $proxy['name']);
        }

        $payload = "{$server}:{$port}:{$protocol}:{$cipher}:{$obfs}:{$passwordB64}";
        if ($params !== []) {
            $payload .= '/?'.implode('&', $params);
        }

        return 'ssr://'.$this->base64UrlEncode($payload);
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatVmessUri(array $proxy): string
    {
        $network = strtolower((string) ($proxy['network'] ?? 'tcp'));
        $host = '';
        $path = '';

        if ($network === 'ws' || $network === 'httpupgrade') {
            $host = (string) ($proxy['ws_host'] ?? '');
            $path = (string) (($proxy['ws_path'] ?? '') ?: '/');
        } elseif ($network === 'grpc') {
            $path = (string) ($proxy['grpc_service_name'] ?? '');
        } elseif ($network === 'h2' || $network === 'http') {
            $host = implode(',', (array) ($proxy['h2_host'] ?? []));
            $path = (string) (($proxy['h2_path'] ?? '') ?: '/');
        }

        $payload = [
            'v' => '2',
            'ps' => (string) $proxy['name'],
            'add' => (string) $proxy['server'],
            'port' => (string) ((int) $proxy['port']),
            'id' => (string) ($proxy['uuid'] ?? ''),
            'aid' => (string) ((int) ($proxy['alter_id'] ?? 0)),
            'scy' => (string) ($proxy['cipher'] ?? 'auto'),
            'net' => $network,
            'type' => (string) ($proxy['header_type'] ?? 'none'),
            'host' => $host,
            'path' => $path,
            'tls' => ! empty($proxy['tls']) ? 'tls' : '',
            'sni' => (string) ($proxy['sni'] ?? ''),
            'alpn' => implode(',', (array) ($proxy['alpn'] ?? [])),
            'fp' => (string) ($proxy['fingerprint'] ?? ''),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return 'vmess://'.base64_encode($json);
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatVlessUri(array $proxy): string
    {
        $uuid = rawurlencode((string) ($proxy['uuid'] ?? ''));
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $name = rawurlencode((string) $proxy['name']);

        $security = strtolower((string) ($proxy['security'] ?? (($proxy['tls'] ?? false) ? 'tls' : 'none')));
        $network = strtolower((string) ($proxy['network'] ?? 'tcp'));

        $params = [
            'encryption' => (string) ($proxy['encryption'] ?? 'none'),
            'security' => $security,
            'type' => $network,
        ];

        if (! empty($proxy['flow'])) {
            $params['flow'] = (string) $proxy['flow'];
        }
        if (! empty($proxy['sni'])) {
            $params['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['fingerprint'])) {
            $params['fp'] = (string) $proxy['fingerprint'];
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $params['alpn'] = implode(',', $proxy['alpn']);
        }
        if (! empty($proxy['skip_cert_verify']) && $security !== 'reality') {
            $params['allowInsecure'] = '1';
        }
        if ($security === 'reality') {
            if (! empty($proxy['public_key'])) {
                $params['pbk'] = (string) $proxy['public_key'];
            }
            if (($proxy['short_id'] ?? '') !== '') {
                $params['sid'] = (string) $proxy['short_id'];
            }
            if (! empty($proxy['spider_x'])) {
                $params['spx'] = (string) $proxy['spider_x'];
            }
        }
        if ($network === 'ws' || $network === 'httpupgrade' || $network === 'xhttp') {
            $params['path'] = (string) (($proxy['ws_path'] ?? '') ?: '/');
            if (! empty($proxy['ws_host'])) {
                $params['host'] = (string) $proxy['ws_host'];
            }
        } elseif ($network === 'grpc') {
            if (! empty($proxy['grpc_service_name'])) {
                $params['serviceName'] = (string) $proxy['grpc_service_name'];
            }
            if (! empty($proxy['grpc_mode'])) {
                $params['mode'] = (string) $proxy['grpc_mode'];
            }
        } elseif ($network === 'h2' || $network === 'http') {
            $params['path'] = (string) (($proxy['h2_path'] ?? '') ?: '/');
            if (! empty($proxy['h2_host']) && is_array($proxy['h2_host'])) {
                $params['host'] = implode(',', $proxy['h2_host']);
            }
        }
        if (! empty($proxy['packet_encoding'])) {
            $params['packetEncoding'] = (string) $proxy['packet_encoding'];
        }

        $qs = $this->buildQueryString($params);

        return "vless://{$uuid}@{$host}:{$port}{$qs}#{$name}";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatTrojanUri(array $proxy): string
    {
        $password = rawurlencode((string) ($proxy['password'] ?? ''));
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $name = rawurlencode((string) $proxy['name']);

        $security = strtolower((string) ($proxy['security'] ?? 'tls'));
        $network = strtolower((string) ($proxy['network'] ?? 'tcp'));

        $params = [
            'security' => $security,
            'type' => $network,
        ];

        if (! empty($proxy['sni'])) {
            $params['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['fingerprint'])) {
            $params['fp'] = (string) $proxy['fingerprint'];
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $params['alpn'] = implode(',', $proxy['alpn']);
        }
        if (! empty($proxy['skip_cert_verify'])) {
            $params['allowInsecure'] = '1';
        }
        if ($security === 'reality') {
            if (! empty($proxy['public_key'])) {
                $params['pbk'] = (string) $proxy['public_key'];
            }
            if (($proxy['short_id'] ?? '') !== '') {
                $params['sid'] = (string) $proxy['short_id'];
            }
        }
        if ($network === 'ws') {
            $params['path'] = (string) (($proxy['ws_path'] ?? '') ?: '/');
            if (! empty($proxy['ws_host'])) {
                $params['host'] = (string) $proxy['ws_host'];
            }
        } elseif ($network === 'grpc' && ! empty($proxy['grpc_service_name'])) {
            $params['serviceName'] = (string) $proxy['grpc_service_name'];
        }

        $qs = $this->buildQueryString($params);

        return "trojan://{$password}@{$host}:{$port}{$qs}#{$name}";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatHysteria2Uri(array $proxy): string
    {
        $password = rawurlencode((string) ($proxy['password'] ?? ''));
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $name = rawurlencode((string) $proxy['name']);

        $params = [];
        if (! empty($proxy['sni'])) {
            $params['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['skip_cert_verify'])) {
            $params['insecure'] = '1';
        }
        if (! empty($proxy['obfs'])) {
            $params['obfs'] = (string) $proxy['obfs'];
            if (! empty($proxy['obfs_password'])) {
                $params['obfs-password'] = (string) $proxy['obfs_password'];
            }
        }
        if (! empty($proxy['ports'])) {
            $params['mport'] = (string) $proxy['ports'];
        }
        if (! empty($proxy['up'])) {
            $params['up'] = (string) $proxy['up'];
        }
        if (! empty($proxy['down'])) {
            $params['down'] = (string) $proxy['down'];
        }
        if (! empty($proxy['fingerprint'])) {
            $params['pinSHA256'] = (string) $proxy['fingerprint'];
        }
        if (! empty($proxy['fast_open'])) {
            $params['fastopen'] = '1';
        }

        $qs = $this->buildQueryString($params);

        return "hysteria2://{$password}@{$host}:{$port}{$qs}#{$name}";
    }

    /**
     * @param  array<string, mixed>  $proxy
     */
    private function formatTuicUri(array $proxy): string
    {
        $uuid = rawurlencode((string) ($proxy['uuid'] ?? ''));
        $password = rawurlencode((string) ($proxy['password'] ?? ''));
        $host = $this->formatHostForUri((string) $proxy['server']);
        $port = (int) $proxy['port'];
        $name = rawurlencode((string) $proxy['name']);

        $params = [
            'congestion_control' => (string) ($proxy['congestion_control'] ?? 'bbr'),
            'udp_relay_mode' => (string) ($proxy['udp_relay_mode'] ?? 'native'),
        ];

        if (! empty($proxy['sni'])) {
            $params['sni'] = (string) $proxy['sni'];
        }
        if (! empty($proxy['alpn']) && is_array($proxy['alpn'])) {
            $params['alpn'] = implode(',', $proxy['alpn']);
        }
        if (! empty($proxy['skip_cert_verify'])) {
            $params['allow_insecure'] = '1';
        }
        if (! empty($proxy['disable_sni'])) {
            $params['disable_sni'] = '1';
        }
        if (! empty($proxy['reduce_rtt'])) {
            $params['reduce_rtt'] = '1';
        }

        $qs = $this->buildQueryString($params);

        return "tuic://{$uuid}:{$password}@{$host}:{$port}{$qs}#{$name}";
    }

    /**
     * Load the default Clash routing rules from resources/rules/clash-default-rules.txt.
     *
     * @return array<int, string>
     */
    private function loadClashRules(): array
    {
        if (self::$cachedClashRules !== null) {
            return self::$cachedClashRules;
        }

        $path = dirname(__DIR__, 2).'/resources/rules/clash-default-rules.txt';
        if (is_file($path) && is_readable($path)) {
            $rawLines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($rawLines) && $rawLines !== []) {
                self::$cachedClashRules = array_values(array_filter(
                    array_map('trim', $rawLines),
                    fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')
                ));

                return self::$cachedClashRules;
            }
        }

        self::$cachedClashRules = [
            'DOMAIN-SUFFIX,local,绕过选择',
            'IP-CIDR,127.0.0.0/8,绕过选择,no-resolve',
            'IP-CIDR,10.0.0.0/8,绕过选择,no-resolve',
            'IP-CIDR,172.16.0.0/12,绕过选择,no-resolve',
            'IP-CIDR,192.168.0.0/16,绕过选择,no-resolve',
            'GEOIP,CN,绕过选择',
            'MATCH,漏网之鱼',
        ];

        return self::$cachedClashRules;
    }

    /**
     * @param  array<string, mixed>  $opts
     */
    private function formatSsPluginForUri(string $plugin, array $opts): string
    {
        if ($plugin === 'obfs') {
            $parts = ['obfs-local', 'obfs='.($opts['mode'] ?? 'http')];
            if (! empty($opts['host'])) {
                $parts[] = 'obfs-host='.$opts['host'];
            }

            return implode(';', $parts);
        }

        if ($plugin === 'v2ray-plugin') {
            $parts = ['v2ray-plugin', 'mode='.($opts['mode'] ?? 'websocket')];
            if (! empty($opts['tls'])) {
                $parts[] = 'tls';
            }
            if (! empty($opts['host'])) {
                $parts[] = 'host='.$opts['host'];
            }
            if (! empty($opts['path'])) {
                $parts[] = 'path='.$opts['path'];
            }

            return implode(';', $parts);
        }

        $parts = [$plugin];
        foreach ($opts as $k => $v) {
            if ($v === true) {
                $parts[] = (string) $k;
            } elseif ($v !== false && $v !== null && $v !== '') {
                $parts[] = "{$k}={$v}";
            }
        }

        return implode(';', $parts);
    }

    /**
     * @param  array<string, mixed>  $opts
     */
    private function formatSsPluginOptsForSingbox(string $plugin, array $opts): string
    {
        if ($plugin === 'obfs') {
            $parts = ['obfs='.($opts['mode'] ?? 'http')];
            if (! empty($opts['host'])) {
                $parts[] = 'obfs-host='.$opts['host'];
            }

            return implode(';', $parts);
        }

        $parts = [];
        foreach ($opts as $k => $v) {
            if ($v === true) {
                $parts[] = (string) $k;
            } elseif ($v !== false && $v !== null && $v !== '') {
                $parts[] = "{$k}={$v}";
            }
        }

        return implode(';', $parts);
    }

    /**
     * Extract ?ed=N early-data parameter from a WebSocket path for Sing-box compatibility.
     *
     * @return array{0: string, 1: int|null}
     */
    private function extractWsEarlyData(string $path): array
    {
        if (preg_match('/([?&])ed=(\d+)(&|$)/', $path, $m)) {
            $ed = (int) $m[2];
            $cleaned = preg_replace('/([?&])ed=\d+(&?)/', '$1', $path) ?? $path;
            $cleaned = rtrim($cleaned, '?&');
            if ($cleaned === '') {
                $cleaned = '/';
            }

            return [$cleaned, $ed > 0 ? $ed : null];
        }

        return [$path, null];
    }

    private function extractMbps(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/(\d+)/', (string) $value, $m)) {
            $num = (int) $m[1];

            return $num > 0 ? $num : null;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function buildQueryString(array $params): string
    {
        if ($params === []) {
            return '';
        }

        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = rawurlencode($k).'='.rawurlencode($v);
        }

        return '?'.implode('&', $pairs);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function filterEmptyValues(array $data): array
    {
        return array_filter($data, fn (mixed $v): bool => $v !== null && $v !== '');
    }

    /**
     * Render an associative array as a YAML inline flow mapping: { key: value, ... }.
     *
     * @param  array<string, mixed>  $map
     */
    private function yamlFlowMap(array $map): string
    {
        $entries = [];
        foreach ($map as $key => $value) {
            $keyStr = $this->yamlFlowScalar((string) $key);
            $valStr = $this->yamlFlowValue($value, (string) $key);
            $entries[] = "{$keyStr}: {$valStr}";
        }

        return '{ '.implode(', ', $entries).' }';
    }

    /**
     * Render a sequential array as a YAML inline flow sequence: [a, b, c].
     *
     * @param  array<int, mixed>  $list
     */
    private function yamlFlowList(array $list): string
    {
        $items = array_map(fn (mixed $item): string => $this->yamlFlowValue($item), $list);

        return '['.implode(', ', $items).']';
    }

    private function yamlFlowValue(mixed $value, string $key = ''): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return array_is_list($value)
                ? $this->yamlFlowList($value)
                : $this->yamlFlowMap($value);
        }

        $forceQuote = in_array($key, ['short-id', 'secret'], true);

        return $this->yamlFlowScalar((string) $value, $forceQuote);
    }

    private function yamlFlowScalar(string $value, bool $forceQuote = false): string
    {
        if ($value === '') {
            return "''";
        }

        if ($forceQuote || $this->needsYamlFlowQuoting($value)) {
            return $this->yamlSingleQuote($value);
        }

        return $value;
    }

    private function needsYamlFlowQuoting(string $value): bool
    {
        if (trim($value) !== $value) {
            return true;
        }

        // Control chars or newlines
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return true;
        }

        // YAML flow indicators, quotes, comments, anchors, directives, colons, backslashes, wildcards
        if (preg_match('/[:,\[\]{}#&*!|>\'"%@`?\\\\]/', $value) === 1) {
            return true;
        }

        // Leading dash can be ambiguous in YAML
        if (str_starts_with($value, '-')) {
            return true;
        }

        // YAML booleans / nulls / special float literals
        $lower = strtolower($value);
        if (in_array($lower, ['true', 'false', 'yes', 'no', 'on', 'off', 'null', '~', '.inf', '-.inf', '+.inf', '.nan'], true)) {
            return true;
        }

        // Pure numeric / scientific notation / hex / octal strings must stay strings
        if (
            preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/', $value) === 1
            || preg_match('/^0[xXoObB][0-9a-fA-F_]+$/', $value) === 1
        ) {
            return true;
        }

        return false;
    }

    private function yamlSingleQuote(string $value): string
    {
        $sanitized = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;

        return "'".str_replace("'", "''", $sanitized)."'";
    }

    private function formatHostForUri(string $server): string
    {
        if (str_contains($server, ':') && ! str_starts_with($server, '[')) {
            return "[{$server}]";
        }

        return $server;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
