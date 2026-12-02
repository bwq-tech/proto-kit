<?php

namespace App\Services;

class ProxyParser
{
    /**
     * Parse raw multi-line proxy input into normalized proxy entries.
     *
     * Supported formats:
     * - socks5://user:pass@host:port#remark
     * - socks5://host:port#remark
     * - socks://base64(user:pass@host:port)#remark
     * - socks://base64(user:pass)@host:port#remark
     * - http://user:pass@host:port#remark
     * - ip:port
     * - ip:port:user:pass
     * - ip:port:user:pass#remark (or |remark)
     * - user:pass@ip:port#remark
     * - [ipv6]:port:user:pass
     * - ip port user pass (whitespace/comma separated)
     *
     * @return array{
     *     proxies: array<int, array{
     *         name: string,
     *         type: string,
     *         server: string,
     *         port: int,
     *         username: string,
     *         password: string,
     *         udp: bool
     *     }>,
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
        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];

        $proxies = [];
        $invalid = [];
        $usedNames = [];

        foreach ($lines as $index => $rawLine) {
            $lineNo = $index + 1;
            $line = trim($rawLine);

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
                    'reason' => '格式无法识别或端口无效（端口需在 1-65535 之间）',
                ];

                continue;
            }

            $seq = count($proxies) + 1;
            $baseName = $this->sanitizeName($parsed['name'] ?? '');
            if ($baseName === '') {
                $prefix = strtoupper($parsed['type']);
                $baseName = sprintf('%s-%02d', $prefix, $seq);
            }

            $uniqueName = $this->makeUniqueName($baseName, $usedNames);
            $usedNames[$uniqueName] = true;

            $proxies[] = [
                'name' => $uniqueName,
                'type' => $parsed['type'],
                'server' => $parsed['server'],
                'port' => $parsed['port'],
                'username' => $parsed['username'],
                'password' => $parsed['password'],
                'udp' => true,
            ];
        }

        return [
            'proxies' => $proxies,
            'invalid' => $invalid,
        ];
    }

    /**
     * @return array{type: string, server: string, port: int, username: string, password: string, name: string}|null
     */
    private function parseLine(string $line): ?array
    {
        // 1. URI schemes: socks5://, socks5h://, socks://, http://, https://
        if (preg_match('/^(socks5h?|socks4a?|socks|https?):\/\/(.+)$/i', $line, $m)) {
            return $this->parseUri(strtolower($m[1]), $m[2]);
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
            ];
        }

        return null;
    }

    /**
     * @return array{type: string, server: string, port: int, username: string, password: string, name: string}|null
     */
    private function parseUri(string $scheme, string $rest): ?array
    {
        $type = str_starts_with($scheme, 'http') ? 'http' : 'socks5';

        $remark = '';
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $remark = trim(rawurldecode(substr($rest, $hashPos + 1)));
            $rest = substr($rest, 0, $hashPos);
        }

        // Extract query parameters (?remarks=...)
        $queryPos = strpos($rest, '?');
        if ($queryPos !== false) {
            $queryStr = substr($rest, $queryPos + 1);
            $rest = substr($rest, 0, $queryPos);
            parse_str($queryStr, $queryParams);
            if ($remark === '') {
                $remark = (string) ($queryParams['remarks'] ?? $queryParams['remark'] ?? $queryParams['name'] ?? '');
            }
        }

        $rest = rtrim($rest, '/');

        // Shadowrocket-style full base64 payload: socks://BASE64(user:pass@host:port)
        if (! str_contains($rest, ':') && ! str_contains($rest, '@')) {
            $decoded = $this->tryBase64Decode($rest);
            if ($decoded !== null && (str_contains($decoded, ':') || str_contains($decoded, '@'))) {
                $rest = $decoded;
            }
        }

        $user = '';
        $pass = '';
        $hostPortStr = $rest;

        $atPos = strrpos($rest, '@');
        if ($atPos !== false) {
            $authPart = substr($rest, 0, $atPos);
            $hostPortStr = substr($rest, $atPos + 1);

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

        return [
            'type' => $type,
            'server' => $hostPort['server'],
            'port' => $hostPort['port'],
            'username' => $user,
            'password' => $pass,
            'name' => $remark,
        ];
    }

    /**
     * @return array{server: string, port: int}|null
     */
    private function parseHostPort(string $value): ?array
    {
        $value = trim($value);

        // IPv6: [::1]:1080
        if (preg_match('/^\[([^\]]+)\]:(\d{1,5})$/', $value, $m)) {
            if ($this->isValidHost($m[1]) && $this->isValidPort($m[2])) {
                return ['server' => $m[1], 'port' => (int) $m[2]];
            }

            return null;
        }

        // IPv4 / Domain: host:port
        $lastColon = strrpos($value, ':');
        if ($lastColon === false) {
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
        $name = preg_replace('/[\r\n\t]+/', ' ', trim($name)) ?? '';
        $name = preg_replace('/[,\[\]{}]/', '_', $name) ?? '';

        return mb_strimwidth($name, 0, 64, '');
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
