<?php

namespace App\Services;

class ProxyParser
{
    private const KNOWN_URI_PATTERN = '/^(ss|ssr|vmess|vless|trojan|hysteria2|hy2|tuic|socks5h?|socks4a?|socks|https?):\/\/(.+)$/i';

    /**
     * Parse raw multi-line proxy input (or whole Base64 subscription payloads) into normalized proxy entries.
     *
     * Supported protocols & formats:
     * - ss:// (SIP002, legacy Base64, SS-2022, SIP003 plugins)
     * - ssr:// (ShadowsocksR Base64URL)
     * - vmess:// (V2RayN Base64 JSON & Shadowrocket URI)
     * - vless:// (Standard XTLS/Reality/WS/gRPC/H2/HTTPUpgrade & Shadowrocket URI)
     * - trojan:// (TLS/Reality/WS/gRPC/H2)
     * - hysteria2://, hy2:// (Salamander obfs, port hopping, fast-open)
     * - tuic:// (TUIC v5)
     * - socks5://, socks5h://, socks4://, socks4a://, socks:// (incl. Shadowrocket & V2Ray Base64)
     * - http://, https://
     * - Plain SOCKS5 text: ip:port, ip:port:user:pass, user:pass@ip:port, [ipv6]:port:user:pass, whitespace/comma separated
     * - Raw Base64 subscription blocks containing any of the above URI schemes
     *
     * @return array{
     *     proxies: array<int, array<string, mixed>>,
     *     invalid: array<int, array{line: int, raw: string, reason: string}>
     * }
     */
    public function parse(string $input, ?int $maxProxies = null): array
    {
        if ($maxProxies === null) {
            $maxProxies = function_exists('app') && app()->bound('config')
                ? max(1, (int) config('converter.max_proxies', 2000))
                : 2000;
        }

        // Strip UTF-8 BOM if present
        $input = preg_replace('/^\xEF\xBB\xBF/', '', $input) ?? $input;
        $expandedLines = $this->expandInputLines($input);

        $proxies = [];
        $invalid = [];
        $usedNames = [];

        foreach ($expandedLines as $entry) {
            $lineNo = $entry['line'];
            $line = trim($entry['text']);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '//')) {
                continue;
            }

            if (count($proxies) >= $maxProxies) {
                $invalid[] = [
                    'line' => $lineNo,
                    'raw' => mb_strimwidth($line, 0, 120, '...'),
                    'reason' => "超出单次最大节点数限制（{$maxProxies} 条）",
                ];

                continue;
            }

            $parsed = $this->parseLine($line);

            if ($parsed === null) {
                $invalid[] = [
                    'line' => $lineNo,
                    'raw' => mb_strimwidth($line, 0, 120, '...'),
                    'reason' => '格式无法识别、协议参数缺失或端口无效（端口需在 1-65535 之间）',
                ];

                continue;
            }

            $seq = count($proxies) + 1;
            $baseName = $this->sanitizeName((string) ($parsed['name'] ?? ''));
            if ($baseName === '') {
                $prefix = match ($parsed['type']) {
                    'hysteria2' => 'HY2',
                    default => strtoupper((string) $parsed['type']),
                };
                $baseName = sprintf('%s-%02d', $prefix, $seq);
            }

            $uniqueName = $this->makeUniqueName($baseName, $usedNames);
            $usedNames[$uniqueName] = true;

            $parsed['name'] = $uniqueName;
            $parsed['udp'] = (bool) ($parsed['udp'] ?? true);

            $proxies[] = $parsed;
        }

        return [
            'proxies' => $proxies,
            'invalid' => $invalid,
        ];
    }

    /**
     * Expand raw input lines, automatically decoding whole-block or single-line Base64 subscriptions.
     *
     * @return array<int, array{line: int, text: string}>
     */
    private function expandInputLines(string $input): array
    {
        $trimmedAll = trim($input);
        if ($trimmedAll !== '' && ! str_contains($trimmedAll, '://') && ! str_contains($trimmedAll, ':')) {
            $compact = preg_replace('/\s+/', '', $trimmedAll) ?? '';
            if (strlen($compact) >= 16) {
                $decoded = $this->tryBase64Decode($compact);
                if ($decoded !== null && $this->looksLikeProxyUriList($decoded)) {
                    $decodedLines = preg_split('/\r\n|\r|\n/', $decoded) ?: [];
                    $result = [];
                    foreach ($decodedLines as $idx => $decodedLine) {
                        $result[] = ['line' => $idx + 1, 'text' => $decodedLine];
                    }

                    return $result;
                }
            }
        }

        $rawLines = preg_split('/\r\n|\r|\n/', $input) ?: [];
        $expanded = [];

        foreach ($rawLines as $idx => $rawLine) {
            $lineNo = $idx + 1;
            $trimmed = trim($rawLine);

            if (
                $trimmed !== ''
                && ! str_starts_with($trimmed, '#')
                && ! str_starts_with($trimmed, '//')
                && ! str_contains($trimmed, '://')
                && ! str_contains($trimmed, ':')
                && ! str_contains($trimmed, '@')
                && ! preg_match('/\s/', $trimmed)
                && strlen($trimmed) >= 16
            ) {
                $decoded = $this->tryBase64Decode($trimmed);
                if ($decoded !== null && $this->looksLikeProxyUriList($decoded)) {
                    $subLines = preg_split('/\r\n|\r|\n/', $decoded) ?: [];
                    foreach ($subLines as $subLine) {
                        $expanded[] = ['line' => $lineNo, 'text' => $subLine];
                    }

                    continue;
                }
            }

            $expanded[] = ['line' => $lineNo, 'text' => $rawLine];
        }

        return $expanded;
    }

    private function looksLikeProxyUriList(string $content): bool
    {
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        foreach ($lines as $line) {
            if (preg_match(self::KNOWN_URI_PATTERN, trim($line))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseLine(string $line): ?array
    {
        // 1. URI schemes
        if (preg_match(self::KNOWN_URI_PATTERN, $line, $m)) {
            $scheme = strtolower($m[1]);
            $rest = $m[2];

            return match ($scheme) {
                'ss' => $this->parseShadowsocksUri($rest),
                'ssr' => $this->parseShadowsocksRUri($rest),
                'vmess' => $this->parseVmessUri($rest),
                'vless' => $this->parseVlessUri($rest),
                'trojan' => $this->parseTrojanUri($rest),
                'hysteria2', 'hy2' => $this->parseHysteria2Uri($rest),
                'tuic' => $this->parseTuicUri($rest),
                default => $this->parseSocksOrHttpUri($scheme, $rest),
            };
        }

        // Reject other unknown URI schemes (e.g. ftp://, mailto://) so they aren't misread as host:port
        if (preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $line)) {
            return null;
        }

        // Extract optional #remark or |remark suffix for non-URI lines
        $remark = '';
        $body = $line;

        $hashPos = strpos($body, '#');
        if ($hashPos !== false) {
            $remark = trim(rawurldecode(substr($body, $hashPos + 1)));
            $body = trim(substr($body, 0, $hashPos));
        } elseif (str_contains($body, '|')) {
            [$left, $right] = explode('|', $body, 2);
            $body = trim($left);
            $remark = trim($right);
        }

        // 2. Whitespace or comma separated: "host port" or "host port user pass"
        if (preg_match('/[\s,;\t]/', $body)) {
            $tokens = preg_split('/[\s,;\t]+/', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($tokens) === 2 && $this->isValidHost($tokens[0]) && $this->isValidPort($tokens[1])) {
                return [
                    'type' => 'socks5',
                    'server' => $this->stripBrackets($tokens[0]),
                    'port' => (int) $tokens[1],
                    'username' => '',
                    'password' => '',
                    'name' => $remark,
                    'udp' => true,
                ];
            }
            if (count($tokens) >= 4 && $this->isValidHost($tokens[0]) && $this->isValidPort($tokens[1])) {
                return [
                    'type' => 'socks5',
                    'server' => $this->stripBrackets($tokens[0]),
                    'port' => (int) $tokens[1],
                    'username' => $tokens[2],
                    'password' => $tokens[3],
                    'name' => $remark !== '' ? $remark : ($tokens[4] ?? ''),
                    'udp' => true,
                ];
            }
        }

        // 3. Contains "@": either user:pass@host:port or host:port@user:pass
        if (str_contains($body, '@')) {
            $atPos = strrpos($body, '@');
            if ($atPos !== false) {
                $left = substr($body, 0, $atPos);
                $right = substr($body, $atPos + 1);

                $rightHostPort = $this->parseHostPort($right);
                if ($rightHostPort !== null) {
                    [$user, $pass] = $this->splitCredentials($left);

                    return [
                        'type' => 'socks5',
                        'server' => $rightHostPort['server'],
                        'port' => $rightHostPort['port'],
                        'username' => $user,
                        'password' => $pass,
                        'name' => $remark,
                        'udp' => true,
                    ];
                }

                // Fallback: host:port@user:pass
                $leftHostPort = $this->parseHostPort($left);
                if ($leftHostPort !== null) {
                    [$user, $pass] = $this->splitCredentials($right);

                    return [
                        'type' => 'socks5',
                        'server' => $leftHostPort['server'],
                        'port' => $leftHostPort['port'],
                        'username' => $user,
                        'password' => $pass,
                        'name' => $remark,
                        'udp' => true,
                    ];
                }
            }
        }

        // 4. Bracketed IPv6 colon format: [ipv6]:port or [ipv6]:port:user:pass
        if (str_starts_with($body, '[')) {
            if (preg_match('/^\[([^\]]+)\]:(\d{1,5})(?::(.*))?$/', $body, $m)) {
                $host = $m[1];
                $port = $m[2];
                $rest = $m[3] ?? null;

                if ($this->isValidHost($host) && $this->isValidPort($port)) {
                    $user = '';
                    $pass = '';
                    if ($rest !== null && $rest !== '') {
                        [$user, $pass] = $this->splitCredentials($rest);
                    }

                    return [
                        'type' => 'socks5',
                        'server' => $host,
                        'port' => (int) $port,
                        'username' => $user,
                        'password' => $pass,
                        'name' => $remark,
                        'udp' => true,
                    ];
                }
            }

            return null;
        }

        // 5. Colon separated: host:port or host:port:user:pass
        $parts = explode(':', $body, 4);
        if (count($parts) === 2 && $this->isValidHost($parts[0]) && $this->isValidPort($parts[1])) {
            return [
                'type' => 'socks5',
                'server' => $parts[0],
                'port' => (int) $parts[1],
                'username' => '',
                'password' => '',
                'name' => $remark,
                'udp' => true,
            ];
        }

        if (count($parts) >= 3 && $this->isValidHost($parts[0]) && $this->isValidPort($parts[1])) {
            return [
                'type' => 'socks5',
                'server' => $parts[0],
                'port' => (int) $parts[1],
                'username' => $parts[2],
                'password' => $parts[3] ?? '',
                'name' => $remark,
                'udp' => true,
            ];
        }

        return null;
    }

    /**
     * Parse socks5://, socks://, http://, https:// URIs.
     *
     * @return array<string, mixed>|null
     */
    private function parseSocksOrHttpUri(string $scheme, string $rest): ?array
    {
        $isHttp = str_starts_with($scheme, 'http');
        $type = $isHttp ? 'http' : 'socks5';
        $isTls = $scheme === 'https';

        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        // Shadowrocket-style full base64 payload: socks://BASE64(user:pass@host:port)
        if (! str_contains($body, ':') && ! str_contains($body, '@')) {
            $decoded = $this->tryBase64Decode($body);
            if ($decoded !== null && (str_contains($decoded, ':') || str_contains($decoded, '@'))) {
                $body = $decoded;
            }
        }

        $user = '';
        $pass = '';
        $hostPortStr = $body;

        $atPos = strrpos($body, '@');
        if ($atPos !== false) {
            $authPart = substr($body, 0, $atPos);
            $hostPortStr = substr($body, $atPos + 1);

            // Handle base64(user:pass)@host:port
            if (! str_contains($authPart, ':')) {
                $decodedAuth = $this->tryBase64Decode($authPart);
                if ($decodedAuth !== null && str_contains($decodedAuth, ':')) {
                    $authPart = $decodedAuth;
                }
            }

            [$rawUser, $rawPass] = $this->splitCredentials($authPart);
            $user = rawurldecode($rawUser);
            $pass = rawurldecode($rawPass);
        }

        $hostPort = $this->parseHostPort($hostPortStr);
        if ($hostPort === null) {
            return null;
        }

        $entry = [
            'type' => $type,
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'username' => $user,
            'password' => $pass,
            'name' => $remark,
            'udp' => true,
        ];

        if ($isTls) {
            $entry['tls'] = true;
            if (! empty($queryParams['sni']) || ! empty($queryParams['peer'])) {
                $entry['sni'] = (string) ($queryParams['sni'] ?? $queryParams['peer']);
            }
            if ($this->parseBool($queryParams['allowInsecure'] ?? $queryParams['insecure'] ?? null)) {
                $entry['skip_cert_verify'] = true;
            }
        }

        return $entry;
    }

    /**
     * Parse Shadowsocks (ss://) URIs: SIP002, plaintext, SS-2022, legacy full Base64, and SIP003 plugins.
     *
     * @return array<string, mixed>|null
     */
    private function parseShadowsocksUri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        // Legacy full Base64 format: ss://BASE64(method:password@host:port[/?plugin=...])
        if (! str_contains($body, '@')) {
            $decoded = $this->tryBase64Decode($body);
            if ($decoded === null || ! str_contains($decoded, '@')) {
                return null;
            }

            // Legacy Base64 payloads can sometimes include /?plugin=... inside the encoded body
            $qPos = strpos($decoded, '?');
            if ($qPos !== false) {
                $innerQuery = $this->parseQueryString(substr($decoded, $qPos + 1));
                $queryParams = array_merge($innerQuery, $queryParams);
                $decoded = rtrim(substr($decoded, 0, $qPos), '/');
            }

            $body = $decoded;
        }

        $atPos = strrpos($body, '@');
        if ($atPos === false) {
            return null;
        }

        $authPart = substr($body, 0, $atPos);
        $hostPortStr = rtrim(substr($body, $atPos + 1), '/');

        $hostPort = $this->parseHostPort($hostPortStr);
        if ($hostPort === null) {
            return null;
        }

        // Resolve method:password (supports URL-encoded plaintext, SS-2022 plaintext, and Base64 userinfo)
        $cipher = '';
        $password = '';
        $urlDecodedAuth = rawurldecode($authPart);

        if (str_contains($urlDecodedAuth, ':')) {
            [$candidateCipher, $candidatePass] = explode(':', $urlDecodedAuth, 2);
            if ($this->isValidCipher($candidateCipher)) {
                $cipher = $candidateCipher;
                $password = $candidatePass;
            }
        }

        if ($cipher === '') {
            $decodedAuth = $this->tryBase64Decode($urlDecodedAuth) ?? $this->tryBase64Decode($authPart);
            if ($decodedAuth === null || ! str_contains($decodedAuth, ':')) {
                return null;
            }
            [$candidateCipher, $candidatePass] = explode(':', $decodedAuth, 2);
            if (! $this->isValidCipher($candidateCipher)) {
                return null;
            }
            $cipher = $candidateCipher;
            $password = $candidatePass;
        }

        $entry = [
            'type' => 'ss',
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'cipher' => $cipher,
            'password' => $password,
            'name' => $remark,
            'udp' => true,
        ];

        $pluginRaw = (string) ($queryParams['plugin'] ?? '');
        if ($pluginRaw !== '') {
            $pluginData = $this->parseSsPlugin($pluginRaw);
            if ($pluginData !== null) {
                $entry['plugin'] = $pluginData['plugin'];
                $entry['plugin_opts'] = $pluginData['plugin_opts'];
            }
        }

        if ($this->parseBool($queryParams['tfo'] ?? $queryParams['fast-open'] ?? null)) {
            $entry['tfo'] = true;
        }
        if ($this->parseBool($queryParams['uot'] ?? $queryParams['udp-over-tcp'] ?? null)) {
            $entry['uot'] = true;
        }

        return $entry;
    }

    /**
     * Parse ShadowsocksR (ssr://) URIs.
     *
     * @return array<string, mixed>|null
     */
    private function parseShadowsocksRUri(string $rest): ?array
    {
        $remark = '';
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $remark = trim(rawurldecode(substr($rest, $hashPos + 1)));
            $rest = substr($rest, 0, $hashPos);
        }

        $decoded = $this->tryBase64Decode(trim($rest));
        if ($decoded === null) {
            return null;
        }

        $mainPart = $decoded;
        $queryParams = [];
        $qPos = strpos($decoded, '?');
        if ($qPos !== false) {
            $mainPart = rtrim(substr($decoded, 0, $qPos), '/');
            $queryParams = $this->parseQueryString(substr($decoded, $qPos + 1));
        } else {
            $mainPart = rtrim($mainPart, '/');
        }

        if (! preg_match('/^(.+):(\d{1,5}):([^:]+):([^:]+):([^:]+):([^:\/]+)$/', $mainPart, $m)) {
            return null;
        }

        $host = $this->stripBrackets(trim($m[1]));
        $port = $m[2];
        if (! $this->isValidHost($host) || ! $this->isValidPort($port)) {
            return null;
        }

        $protocol = trim($m[3]);
        $cipher = trim($m[4]);
        $obfs = trim($m[5]);
        $password = $this->tryBase64Decode($m[6]);
        if ($password === null || ! $this->isValidCipher($cipher)) {
            return null;
        }

        $obfsParam = isset($queryParams['obfsparam']) && $queryParams['obfsparam'] !== ''
            ? ($this->tryBase64Decode($queryParams['obfsparam']) ?? '')
            : '';
        $protocolParam = isset($queryParams['protoparam']) && $queryParams['protoparam'] !== ''
            ? ($this->tryBase64Decode($queryParams['protoparam']) ?? '')
            : '';

        if ($remark === '' && ! empty($queryParams['remarks'])) {
            $remark = trim($this->tryBase64Decode($queryParams['remarks']) ?? '');
        }

        return [
            'type' => 'ssr',
            'server' => $host,
            'port' => (int) $port,
            'cipher' => $cipher,
            'password' => $password,
            'protocol' => $protocol,
            'protocol_param' => $protocolParam,
            'obfs' => $obfs,
            'obfs_param' => $obfsParam,
            'name' => $remark,
            'udp' => true,
        ];
    }

    /**
     * Parse VMess (vmess://) URIs: standard V2RayN Base64 JSON and Shadowrocket URI format.
     *
     * @return array<string, mixed>|null
     */
    private function parseVmessUri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $decoded = $this->tryBase64Decode(trim($body));
        if ($decoded === null) {
            return null;
        }

        // Variant A: V2RayN JSON payload
        $trimmedDecoded = ltrim($decoded);
        if (str_starts_with($trimmedDecoded, '{')) {
            $json = json_decode($trimmedDecoded, true);
            if (! is_array($json)) {
                return null;
            }

            $server = $this->stripBrackets(trim((string) ($json['add'] ?? $json['server'] ?? '')));
            $portStr = (string) ($json['port'] ?? '');
            $uuid = trim((string) ($json['id'] ?? $json['uuid'] ?? ''));

            if ($uuid === '' || ! $this->isValidHost($server) || ! $this->isValidPort($portStr)) {
                return null;
            }

            $network = $this->normalizeNetwork((string) ($json['net'] ?? 'tcp'));
            $headerType = strtolower(trim((string) ($json['type'] ?? 'none')));
            $rawTls = strtolower(trim((string) ($json['tls'] ?? '')));
            $tls = in_array($rawTls, ['tls', '1', 'true', 'yes'], true);
            $host = trim((string) ($json['host'] ?? ''));
            $path = (string) ($json['path'] ?? '');
            $sni = trim((string) ($json['sni'] ?? ''));
            if ($sni === '' && $tls && $host !== '' && ! str_contains($host, ',')) {
                $sni = $host;
            }

            $alpn = $this->parseCsvList((string) ($json['alpn'] ?? ''));
            $fp = trim((string) ($json['fp'] ?? ''));
            $skipCert = $this->parseBool($json['skip-cert-verify'] ?? $json['allowInsecure'] ?? $json['insecure'] ?? null);

            $name = $remark !== '' ? $remark : trim((string) ($json['ps'] ?? ''));

            $entry = [
                'type' => 'vmess',
                'server' => $server,
                'port' => (int) $portStr,
                'uuid' => $uuid,
                'alter_id' => max(0, (int) ($json['aid'] ?? 0)),
                'cipher' => trim((string) ($json['scy'] ?? $json['cipher'] ?? $json['security'] ?? 'auto')) ?: 'auto',
                'network' => $network,
                'tls' => $tls,
                'sni' => $sni,
                'alpn' => $alpn,
                'fingerprint' => $fp,
                'skip_cert_verify' => $skipCert,
                'name' => $name,
                'udp' => true,
            ];

            $this->attachTransportOptions($entry, $network, $path, $host, '', $headerType);

            return $entry;
        }

        // Variant B: Shadowrocket VMess URI: vmess://BASE64(method:uuid@host:port)?remarks=...&obfs=...
        if (str_contains($decoded, '@')) {
            $atPos = strrpos($decoded, '@');
            if ($atPos === false) {
                return null;
            }
            $authPart = substr($decoded, 0, $atPos);
            $hostPort = $this->parseHostPort(substr($decoded, $atPos + 1));
            if ($hostPort === null) {
                return null;
            }

            if (str_contains($authPart, ':')) {
                [$cipher, $uuid] = explode(':', $authPart, 2);
            } else {
                $cipher = 'auto';
                $uuid = $authPart;
            }

            $uuid = trim($uuid);
            if ($uuid === '') {
                return null;
            }

            $obfs = strtolower((string) ($queryParams['obfs'] ?? 'none'));
            $network = match ($obfs) {
                'websocket', 'ws' => 'ws',
                'grpc' => 'grpc',
                'h2', 'http2' => 'h2',
                'http' => 'http',
                default => 'tcp',
            };
            $tls = $this->parseBool($queryParams['tls'] ?? null);
            $host = (string) ($queryParams['obfsParam'] ?? $queryParams['host'] ?? '');
            $path = (string) ($queryParams['path'] ?? '');
            $sni = (string) ($queryParams['peer'] ?? $queryParams['sni'] ?? ($tls ? $host : ''));

            $entry = [
                'type' => 'vmess',
                'server' => $hostPort['server'],
                'port' => $hostPort['port'],
                'uuid' => $uuid,
                'alter_id' => max(0, (int) ($queryParams['alterId'] ?? 0)),
                'cipher' => trim($cipher) ?: 'auto',
                'network' => $network,
                'tls' => $tls,
                'sni' => $sni,
                'alpn' => $this->parseCsvList((string) ($queryParams['alpn'] ?? '')),
                'fingerprint' => (string) ($queryParams['fp'] ?? ''),
                'skip_cert_verify' => $this->parseBool($queryParams['allowInsecure'] ?? $queryParams['insecure'] ?? null),
                'name' => $remark,
                'udp' => true,
            ];

            $this->attachTransportOptions($entry, $network, $path, $host, $path, '');

            return $entry;
        }

        return null;
    }

    /**
     * Parse VLESS (vless://) URIs: standard XTLS/Reality/WS/gRPC/H2/HTTPUpgrade and Shadowrocket format.
     *
     * @return array<string, mixed>|null
     */
    private function parseVlessUri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        // Shadowrocket-style base64 payload: vless://BASE64(auto:uuid@host:port)?...
        if (! str_contains($body, '@')) {
            $decoded = $this->tryBase64Decode($body);
            if ($decoded === null || ! str_contains($decoded, '@')) {
                return null;
            }
            $body = $decoded;
        }

        $atPos = strrpos($body, '@');
        if ($atPos === false) {
            return null;
        }

        $userPart = rawurldecode(substr($body, 0, $atPos));
        $hostPortStr = rtrim(substr($body, $atPos + 1), '/');

        // Handle Shadowrocket "auto:uuid" userinfo
        if (str_contains($userPart, ':')) {
            [, $uuid] = explode(':', $userPart, 2);
        } else {
            $uuid = $userPart;
        }

        $uuid = trim($uuid);
        $hostPort = $this->parseHostPort($hostPortStr);
        if ($uuid === '' || $hostPort === null) {
            return null;
        }

        $rawType = (string) ($queryParams['type'] ?? $queryParams['obfs'] ?? 'tcp');
        $network = $this->normalizeNetwork($rawType);
        $headerType = strtolower((string) ($queryParams['headerType'] ?? ''));

        $security = strtolower((string) ($queryParams['security'] ?? ''));
        if ($security === '') {
            if (! empty($queryParams['pbk'])) {
                $security = 'reality';
            } elseif ($this->parseBool($queryParams['tls'] ?? null)) {
                $security = 'tls';
            } else {
                $security = 'none';
            }
        } elseif ($security === 'xtls') {
            $security = 'tls';
        }

        $tls = in_array($security, ['tls', 'reality'], true);
        $host = (string) ($queryParams['host'] ?? $queryParams['obfsParam'] ?? '');
        $path = (string) ($queryParams['path'] ?? '');
        $serviceName = (string) ($queryParams['serviceName'] ?? $queryParams['service_name'] ?? '');
        $grpcMode = (string) ($queryParams['mode'] ?? '');
        $sni = (string) ($queryParams['sni'] ?? $queryParams['peer'] ?? '');
        if ($sni === '' && $tls && $host !== '' && ! str_contains($host, ',')) {
            $sni = $host;
        }

        $entry = [
            'type' => 'vless',
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'uuid' => $uuid,
            'encryption' => (string) ($queryParams['encryption'] ?? 'none') ?: 'none',
            'flow' => (string) ($queryParams['flow'] ?? ''),
            'network' => $network,
            'security' => $security,
            'tls' => $tls,
            'sni' => $sni,
            'alpn' => $this->parseCsvList((string) ($queryParams['alpn'] ?? '')),
            'fingerprint' => (string) ($queryParams['fp'] ?? $queryParams['fingerprint'] ?? ''),
            'skip_cert_verify' => $this->parseBool($queryParams['allowInsecure'] ?? $queryParams['insecure'] ?? null),
            'name' => $remark,
            'udp' => true,
        ];

        if ($security === 'reality') {
            $entry['public_key'] = (string) ($queryParams['pbk'] ?? '');
            $entry['short_id'] = (string) ($queryParams['sid'] ?? '');
            if (! empty($queryParams['spx'])) {
                $entry['spider_x'] = (string) $queryParams['spx'];
            }
        }

        if (! empty($queryParams['packetEncoding'])) {
            $entry['packet_encoding'] = (string) $queryParams['packetEncoding'];
        }

        $this->attachTransportOptions($entry, $network, $path, $host, $serviceName, $headerType, $grpcMode);

        return $entry;
    }

    /**
     * Parse Trojan (trojan://) URIs.
     *
     * @return array<string, mixed>|null
     */
    private function parseTrojanUri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        $atPos = strrpos($body, '@');
        if ($atPos === false) {
            return null;
        }

        $password = rawurldecode(substr($body, 0, $atPos));
        $hostPortStr = rtrim(substr($body, $atPos + 1), '/');
        $hostPort = $this->parseHostPort($hostPortStr, 443);

        if ($password === '' || $hostPort === null) {
            return null;
        }

        $network = $this->normalizeNetwork((string) ($queryParams['type'] ?? 'tcp'));
        $security = strtolower((string) ($queryParams['security'] ?? 'tls'));
        if (! empty($queryParams['pbk'])) {
            $security = 'reality';
        }
        $tls = $security !== 'none';

        $host = (string) ($queryParams['host'] ?? '');
        $path = (string) ($queryParams['path'] ?? '');
        $serviceName = (string) ($queryParams['serviceName'] ?? $queryParams['service_name'] ?? '');
        $sni = (string) ($queryParams['sni'] ?? $queryParams['peer'] ?? '');

        $entry = [
            'type' => 'trojan',
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'password' => $password,
            'network' => $network,
            'security' => $security,
            'tls' => $tls,
            'sni' => $sni,
            'alpn' => $this->parseCsvList((string) ($queryParams['alpn'] ?? '')),
            'fingerprint' => (string) ($queryParams['fp'] ?? $queryParams['fingerprint'] ?? ''),
            'skip_cert_verify' => $this->parseBool($queryParams['allowInsecure'] ?? $queryParams['insecure'] ?? null),
            'name' => $remark,
            'udp' => true,
        ];

        if ($security === 'reality') {
            $entry['public_key'] = (string) ($queryParams['pbk'] ?? '');
            $entry['short_id'] = (string) ($queryParams['sid'] ?? '');
        }

        if (! empty($queryParams['flow'])) {
            $entry['flow'] = (string) $queryParams['flow'];
        }

        $this->attachTransportOptions($entry, $network, $path, $host, $serviceName, (string) ($queryParams['headerType'] ?? ''));

        return $entry;
    }

    /**
     * Parse Hysteria2 (hysteria2:// or hy2://) URIs.
     *
     * @return array<string, mixed>|null
     */
    private function parseHysteria2Uri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        $atPos = strrpos($body, '@');
        if ($atPos === false) {
            return null;
        }

        // Hysteria2 auth may contain ":" (e.g. "user:pass"); keep the full decoded string intact.
        $password = rawurldecode(substr($body, 0, $atPos));
        $hostPortStr = rtrim(substr($body, $atPos + 1), '/');
        $hostPort = $this->parseHostPort($hostPortStr, 443);

        if ($password === '' || $hostPort === null) {
            return null;
        }

        $entry = [
            'type' => 'hysteria2',
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'password' => $password,
            'sni' => (string) ($queryParams['sni'] ?? $queryParams['peer'] ?? ''),
            'alpn' => $this->parseCsvList((string) ($queryParams['alpn'] ?? '')),
            'skip_cert_verify' => $this->parseBool($queryParams['insecure'] ?? $queryParams['allowInsecure'] ?? null),
            'fast_open' => $this->parseBool($queryParams['fastopen'] ?? $queryParams['fast-open'] ?? $queryParams['tfo'] ?? null),
            'name' => $remark,
            'udp' => true,
        ];

        if (! empty($queryParams['obfs']) && strtolower((string) $queryParams['obfs']) !== 'none') {
            $entry['obfs'] = (string) $queryParams['obfs'];
            if (isset($queryParams['obfs-password'])) {
                $entry['obfs_password'] = (string) $queryParams['obfs-password'];
            }
        }

        $ports = (string) ($queryParams['mport'] ?? $queryParams['ports'] ?? '');
        if ($ports !== '') {
            $entry['ports'] = $ports;
        }

        $up = (string) ($queryParams['up'] ?? $queryParams['upmbps'] ?? '');
        if ($up !== '') {
            $entry['up'] = $up;
        }

        $down = (string) ($queryParams['down'] ?? $queryParams['downmbps'] ?? '');
        if ($down !== '') {
            $entry['down'] = $down;
        }

        $pin = (string) ($queryParams['pinSHA256'] ?? $queryParams['pinsha256'] ?? '');
        if ($pin !== '') {
            $entry['fingerprint'] = $pin;
        }

        return $entry;
    }

    /**
     * Parse TUIC (tuic://) URIs.
     *
     * @return array<string, mixed>|null
     */
    private function parseTuicUri(string $rest): ?array
    {
        [$body, $queryParams, $remark] = $this->splitUriParts($rest);
        $body = rtrim($body, '/');

        $atPos = strrpos($body, '@');
        if ($atPos === false) {
            return null;
        }

        $authPart = substr($body, 0, $atPos);
        $hostPortStr = rtrim(substr($body, $atPos + 1), '/');
        $hostPort = $this->parseHostPort($hostPortStr, 443);

        if ($hostPort === null) {
            return null;
        }

        [$rawUuid, $rawPassword] = $this->splitCredentials($authPart);
        $uuid = rawurldecode($rawUuid);
        $password = rawurldecode($rawPassword);

        if ($uuid === '') {
            return null;
        }

        $alpn = $this->parseCsvList((string) ($queryParams['alpn'] ?? ''));

        return [
            'type' => 'tuic',
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'uuid' => $uuid,
            'password' => $password,
            'sni' => (string) ($queryParams['sni'] ?? $queryParams['peer'] ?? ''),
            'alpn' => $alpn,
            'congestion_control' => (string) ($queryParams['congestion_control'] ?? $queryParams['congestion-control'] ?? 'bbr') ?: 'bbr',
            'udp_relay_mode' => (string) ($queryParams['udp_relay_mode'] ?? $queryParams['udp-relay-mode'] ?? 'native') ?: 'native',
            'skip_cert_verify' => $this->parseBool($queryParams['allow_insecure'] ?? $queryParams['allowInsecure'] ?? $queryParams['insecure'] ?? null),
            'disable_sni' => $this->parseBool($queryParams['disable_sni'] ?? $queryParams['disable-sni'] ?? null),
            'reduce_rtt' => $this->parseBool($queryParams['reduce_rtt'] ?? $queryParams['reduce-rtt'] ?? null),
            'name' => $remark,
            'udp' => true,
        ];
    }

    /**
     * Attach normalized transport options onto a vmess / vless / trojan node array.
     *
     * @param  array<string, mixed>  $entry
     */
    private function attachTransportOptions(
        array &$entry,
        string $network,
        string $path,
        string $host,
        string $serviceName,
        string $headerType,
        string $grpcMode = ''
    ): void {
        if ($network === 'ws' || $network === 'httpupgrade' || $network === 'xhttp') {
            $entry['ws_path'] = $path !== '' ? $path : '/';
            if ($host !== '') {
                $entry['ws_host'] = $host;
            }
            if ($network === 'xhttp' && $grpcMode !== '') {
                $entry['xhttp_mode'] = $grpcMode;
            }

            return;
        }

        if ($network === 'grpc') {
            $entry['grpc_service_name'] = $serviceName !== '' ? $serviceName : ltrim($path, '/');
            if ($grpcMode !== '') {
                $entry['grpc_mode'] = $grpcMode;
            }

            return;
        }

        if ($network === 'h2' || $network === 'http') {
            $entry['h2_path'] = $path !== '' ? $path : '/';
            $hosts = $this->parseCsvList($host);
            if ($hosts !== []) {
                $entry['h2_host'] = $hosts;
            }
            if ($headerType !== '' && $headerType !== 'none') {
                $entry['header_type'] = $headerType;
            }

            return;
        }

        // TCP with HTTP header masquerading
        if ($network === 'tcp' && $headerType === 'http') {
            $entry['network'] = 'http';
            $entry['header_type'] = 'http';
            $entry['h2_path'] = $path !== '' ? $path : '/';
            $hosts = $this->parseCsvList($host);
            if ($hosts !== []) {
                $entry['h2_host'] = $hosts;
            }
        }
    }

    /**
     * Parse SIP003 plugin parameter string (e.g. "obfs-local;obfs=http;obfs-host=bing.com").
     *
     * @return array{plugin: string, plugin_opts: array<string, mixed>}|null
     */
    private function parseSsPlugin(string $pluginStr): ?array
    {
        $parts = preg_split('/(?<!\\\\);/', $pluginStr) ?: [];
        if ($parts === []) {
            return null;
        }

        $rawName = strtolower(trim(str_replace(['\\;', '\\\\'], [';', '\\'], array_shift($parts))));
        if ($rawName === '') {
            return null;
        }

        $rawOpts = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $unescaped = str_replace(['\\;', '\\\\'], [';', '\\'], $part);
            if (str_contains($unescaped, '=')) {
                [$k, $v] = explode('=', $unescaped, 2);
                $rawOpts[trim($k)] = trim($v);
            } else {
                $rawOpts[trim($unescaped)] = true;
            }
        }

        if (in_array($rawName, ['obfs-local', 'simple-obfs', 'obfs'], true)) {
            $opts = [
                'mode' => (string) ($rawOpts['obfs'] ?? $rawOpts['mode'] ?? 'http'),
            ];
            if (! empty($rawOpts['obfs-host']) || ! empty($rawOpts['host'])) {
                $opts['host'] = (string) ($rawOpts['obfs-host'] ?? $rawOpts['host']);
            }

            return ['plugin' => 'obfs', 'plugin_opts' => $opts];
        }

        if ($rawName === 'v2ray-plugin') {
            $opts = [
                'mode' => (string) ($rawOpts['mode'] ?? 'websocket'),
            ];
            if (isset($rawOpts['tls'])) {
                $opts['tls'] = $this->parseBool($rawOpts['tls']) || $rawOpts['tls'] === true;
            }
            if (! empty($rawOpts['host'])) {
                $opts['host'] = (string) $rawOpts['host'];
            }
            if (! empty($rawOpts['path'])) {
                $opts['path'] = (string) $rawOpts['path'];
            }
            if (isset($rawOpts['mux'])) {
                $opts['mux'] = $this->parseBool($rawOpts['mux']);
            }
            if (isset($rawOpts['skip-cert-verify'])) {
                $opts['skip-cert-verify'] = $this->parseBool($rawOpts['skip-cert-verify']);
            }

            return ['plugin' => 'v2ray-plugin', 'plugin_opts' => $opts];
        }

        if ($rawName === 'shadow-tls') {
            $opts = [];
            if (! empty($rawOpts['host'])) {
                $opts['host'] = (string) $rawOpts['host'];
            }
            if (! empty($rawOpts['password'])) {
                $opts['password'] = (string) $rawOpts['password'];
            }
            if (! empty($rawOpts['version'])) {
                $opts['version'] = (int) $rawOpts['version'];
            }

            return ['plugin' => 'shadow-tls', 'plugin_opts' => $opts];
        }

        return ['plugin' => $rawName, 'plugin_opts' => $rawOpts];
    }

    /**
     * Split URI remainder into [body, queryParams, remark].
     *
     * @return array{0: string, 1: array<string, string>, 2: string}
     */
    private function splitUriParts(string $rest): array
    {
        $remark = '';
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $remark = trim(rawurldecode(substr($rest, $hashPos + 1)));
            $rest = substr($rest, 0, $hashPos);
        }

        $queryParams = [];
        $queryPos = strpos($rest, '?');
        if ($queryPos !== false) {
            $queryStr = substr($rest, $queryPos + 1);
            $rest = substr($rest, 0, $queryPos);
            $queryParams = $this->parseQueryString($queryStr);
            if ($remark === '') {
                $remark = trim((string) ($queryParams['remarks'] ?? $queryParams['remark'] ?? $queryParams['name'] ?? ''));
            }
        }

        return [$rest, $queryParams, $remark];
    }

    /**
     * Parse query string using rawurldecode so '+' characters in Base64 keys/passwords stay intact.
     *
     * @return array<string, string>
     */
    private function parseQueryString(string $query): array
    {
        $params = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            if (str_contains($pair, '=')) {
                [$k, $v] = explode('=', $pair, 2);
                $params[rawurldecode($k)] = rawurldecode($v);
            } else {
                $params[rawurldecode($pair)] = '1';
            }
        }

        return $params;
    }

    private function normalizeNetwork(string $network): string
    {
        return match (strtolower(trim($network))) {
            '', 'tcp', 'raw', 'none' => 'tcp',
            'ws', 'websocket' => 'ws',
            'grpc' => 'grpc',
            'h2', 'http2' => 'h2',
            'http' => 'http',
            'httpupgrade' => 'httpupgrade',
            'xhttp', 'splithttp' => 'xhttp',
            'quic' => 'quic',
            'kcp', 'mkcp' => 'kcp',
            default => strtolower(trim($network)),
        };
    }

    private function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return array<int, string>
     */
    private function parseCsvList(string $value): array
    {
        $items = array_filter(
            array_map('trim', explode(',', $value)),
            fn (string $v): bool => $v !== ''
        );

        return array_values($items);
    }

    private function isValidCipher(string $cipher): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/i', $cipher) === 1;
    }

    /**
     * @return array{server: string, port: int}|null
     */
    private function parseHostPort(string $value, ?int $defaultPort = null): ?array
    {
        $value = trim($value);

        // IPv6: [::1]:1080
        if (preg_match('/^\[([^\]]+)\]:(\d{1,5})$/', $value, $m)) {
            if ($this->isValidHost($m[1]) && $this->isValidPort($m[2])) {
                return ['server' => $m[1], 'port' => (int) $m[2]];
            }

            return null;
        }

        // Bracketed IPv6 without port (when defaultPort provided)
        if ($defaultPort !== null && preg_match('/^\[([^\]]+)\]$/', $value, $m)) {
            if ($this->isValidHost($m[1])) {
                return ['server' => $m[1], 'port' => $defaultPort];
            }

            return null;
        }

        // IPv4 / Domain: host:port
        $lastColon = strrpos($value, ':');
        if ($lastColon === false) {
            if ($defaultPort !== null && $this->isValidHost($value)) {
                return ['server' => $value, 'port' => $defaultPort];
            }

            return null;
        }

        $host = substr($value, 0, $lastColon);
        $port = substr($value, $lastColon + 1);

        if ($this->isValidHost($host) && $this->isValidPort($port)) {
            return ['server' => $host, 'port' => (int) $port];
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitCredentials(string $value): array
    {
        if (! str_contains($value, ':')) {
            return [$value, ''];
        }

        [$user, $pass] = explode(':', $value, 2);

        return [$user, $pass];
    }

    private function isValidPort(string $port): bool
    {
        if (! ctype_digit($port)) {
            return false;
        }

        $num = (int) $port;

        return $num >= 1 && $num <= 65535;
    }

    private function isValidHost(string $host): bool
    {
        $host = $this->stripBrackets(trim($host));
        if ($host === '' || strlen($host) > 253) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && str_contains($host, '.');
    }

    private function stripBrackets(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }

    private function tryBase64Decode(string $value): ?string
    {
        $normalized = strtr(trim($value), '-_', '+/');
        $padding = strlen($normalized) % 4;
        if ($padding > 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($normalized, true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        if (! mb_check_encoding($decoded, 'UTF-8')) {
            return null;
        }

        return $decoded;
    }

    private function sanitizeName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($name)) ?? '';
        $name = preg_replace('/\s+/', ' ', trim($name)) ?? '';

        return mb_strimwidth($name, 0, 80, '');
    }

    /**
     * @param  array<string, bool>  $usedNames
     */
    private function makeUniqueName(string $baseName, array $usedNames): string
    {
        if (! isset($usedNames[$baseName])) {
            return $baseName;
        }

        $counter = 2;
        while (isset($usedNames["{$baseName}-{$counter}"])) {
            $counter++;
        }

        return "{$baseName}-{$counter}";
    }
}
