<?php

namespace App\Http\Controllers;

use App\Models\ProxyConversion;
use App\Services\ClientConfigGenerator;
use App\Services\ProxyParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ConverterController extends Controller
{
    public function __construct(
        private readonly ProxyParser $parser,
        private readonly ClientConfigGenerator $generator,
    ) {}

    public function index(Request $request, ?string $token = null): View|RedirectResponse
    {
        $clientUuid = $this->resolveClientUuid($request);
        $history = [];
        $activePayload = null;
        $notice = null;

        if ($clientUuid !== null) {
            ProxyConversion::pruneExpired($clientUuid);
            $history = $this->fetchHistoryList($clientUuid);
        }

        if ($token !== null && $clientUuid !== null) {
            $record = ProxyConversion::findActiveByToken($token);
            if ($record !== null && $record->client_uuid === $clientUuid) {
                $activePayload = $this->formatRecordDetail($record);
            } else {
                $notice = '该历史记录不存在、无权查看，或已超过 7 天保留期自动失效。';
            }
        }

        return view('converter.index', [
            'initialClientUuid' => $clientUuid,
            'initialHistory' => $history,
            'initialRecord' => $activePayload,
            'requestedToken' => $activePayload === null ? $token : null,
            'clientsMeta' => $this->generator->clients(),
            'retentionDays' => ProxyConversion::retentionDays(),
            'maxProxies' => (int) config('converter.max_proxies', 2000),
            'notice' => $notice,
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $maxBytes = (int) config('converter.max_input_bytes', 524288);

        $validated = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:100'],
            'raw_input' => ['required', 'string', 'max:'.$maxBytes],
        ], [
            'client_uuid.required' => '缺少浏览器用户标识 UUID，请刷新页面重试。',
            'client_uuid.uuid' => '用户标识 UUID 格式无效。',
            'raw_input.required' => '请先输入至少一条代理节点（支持 SS / SSR / VLESS / VMess / Trojan / Hysteria2 / TUIC / SOCKS5 / HTTP 或 Base64 订阅）。',
            'raw_input.max' => '输入内容超出单次最大长度限制。',
        ]);

        $clientUuid = strtolower($validated['client_uuid']);
        ProxyConversion::pruneExpired($clientUuid);

        $parsed = $this->parser->parse($validated['raw_input']);

        if (count($parsed['proxies']) === 0) {
            $message = '未能解析出任何有效节点，请检查格式（支持 ss://、vless://、vmess://、trojan://、hy2://、socks5://、ip:port:user:pass 或 Base64 订阅）。';

            if ($request->expectsJson()) {
                return $this->jsonResponse([
                    'message' => $message,
                    'invalid_lines' => $parsed['invalid'],
                ], 422);
            }

            return back()->withErrors(['raw_input' => $message])->withInput();
        }

        $proxyCount = count($parsed['proxies']);
        $title = trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            $title = $this->buildDefaultTitle($parsed['proxies']);
        }

        $token = $this->generateUniqueToken();
        $retentionDays = ProxyConversion::retentionDays();

        $record = ProxyConversion::create([
            'client_uuid' => $clientUuid,
            'token' => $token,
            'title' => mb_strimwidth($title, 0, 120, ''),
            'raw_input' => $validated['raw_input'],
            'parsed_proxies' => $parsed['proxies'],
            'invalid_lines' => $parsed['invalid'],
            'proxy_count' => $proxyCount,
            'hit_count' => 0,
            'expires_at' => now()->addDays($retentionDays),
        ]);

        $cookie = cookie(
            name: 'tp_client_uuid',
            value: $clientUuid,
            minutes: 60 * 24 * 365 * 10,
            path: '/',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: false,
            raw: false,
            sameSite: 'Lax',
        );

        if ($request->expectsJson()) {
            return $this->jsonResponse([
                'message' => "成功解析 {$proxyCount} 个节点，链接与二维码已生成（最长保留 {$retentionDays} 天）。",
                'record' => $this->formatRecordDetail($record),
                'history' => $this->fetchHistoryList($clientUuid),
            ], 201)->withCookie($cookie);
        }

        return redirect()
            ->route('converter.show', ['token' => $record->token])
            ->withCookie($cookie);
    }

    public function history(Request $request): JsonResponse
    {
        $clientUuid = $this->resolveClientUuid($request);
        if ($clientUuid === null) {
            return $this->jsonResponse(['history' => []]);
        }

        ProxyConversion::pruneExpired($clientUuid);

        return $this->jsonResponse([
            'history' => $this->fetchHistoryList($clientUuid),
        ]);
    }

    public function showRecord(Request $request, string $token): JsonResponse
    {
        $clientUuid = $this->resolveClientUuid($request);
        if ($clientUuid === null) {
            return $this->jsonResponse(['message' => '缺少用户标识 UUID。'], 400);
        }

        $record = ProxyConversion::findActiveByToken($token);

        if ($record === null || $record->client_uuid !== $clientUuid) {
            return $this->jsonResponse([
                'message' => '记录不存在或已超过 7 天保留期自动失效。',
            ], 404);
        }

        return $this->jsonResponse([
            'record' => $this->formatRecordDetail($record),
        ]);
    }

    public function destroy(Request $request, string $token): JsonResponse
    {
        $clientUuid = $this->resolveClientUuid($request);
        if ($clientUuid === null) {
            return $this->jsonResponse(['message' => '缺少用户标识 UUID。'], 400);
        }

        $record = ProxyConversion::query()
            ->forClient($clientUuid)
            ->where('token', $token)
            ->first();

        if ($record === null) {
            return $this->jsonResponse(['message' => '记录不存在或已删除。'], 404);
        }

        $record->delete();

        return $this->jsonResponse([
            'message' => '已删除该记录，相关订阅链接已立即失效。',
            'history' => $this->fetchHistoryList($clientUuid),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonResponse(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function resolveClientUuid(Request $request): ?string
    {
        $candidates = [
            $request->header('X-Client-UUID'),
            $request->input('client_uuid'),
            $request->cookie('tp_client_uuid'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && Str::isUuid(trim($candidate))) {
                return strtolower(trim($candidate));
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $proxies
     */
    private function buildDefaultTitle(array $proxies): string
    {
        $types = [];
        foreach ($proxies as $proxy) {
            $type = strtolower((string) ($proxy['type'] ?? 'socks5'));
            $label = match ($type) {
                'hysteria2' => 'HY2',
                default => strtoupper($type),
            };
            $types[$label] = true;
        }

        $labels = array_keys($types);
        $prefix = match (true) {
            count($labels) === 1 => $labels[0].' 转换',
            count($labels) <= 3 => implode('/', $labels).' 混合转换',
            default => '多协议转换',
        };

        return sprintf('%s · %d 个节点 (%s)', $prefix, count($proxies), now()->format('m-d H:i'));
    }

    private function generateUniqueToken(): string
    {
        do {
            $token = bin2hex(random_bytes(12));
        } while (ProxyConversion::withTrashed()->where('token', $token)->exists());

        return $token;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchHistoryList(string $clientUuid): array
    {
        return ProxyConversion::query()
            ->forClient($clientUuid)
            ->active()
            ->latest('created_at')
            ->limit(100)
            ->get([
                'token',
                'title',
                'proxy_count',
                'hit_count',
                'created_at',
                'expires_at',
            ])
            ->map(fn (ProxyConversion $item): array => [
                'token' => $item->token,
                'title' => $item->title,
                'proxy_count' => $item->proxy_count,
                'hit_count' => $item->hit_count,
                'created_at' => $item->created_at->format('Y-m-d H:i:s'),
                'created_at_short' => $item->created_at->format('m-d H:i'),
                'expires_at' => $item->expires_at->format('Y-m-d H:i'),
                'remaining_human' => $item->remainingHuman(),
                'page_url' => route('converter.show', ['token' => $item->token]),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRecordDetail(ProxyConversion $record): array
    {
        $nodes = array_map(function (array $proxy): array {
            $uris = $this->generator->buildSingleNodeUris($proxy);

            return [
                ...$proxy,
                'summary' => $this->generator->summarizeProxy($proxy),
                'uri_standard' => $uris['standard'],
                'uri_shadowrocket' => $uris['shadowrocket'],
                'has_distinct_shadowrocket' => $uris['has_distinct_shadowrocket'],
            ];
        }, $record->parsed_proxies ?? []);

        return [
            'token' => $record->token,
            'title' => $record->title,
            'raw_input' => $record->raw_input,
            'proxy_count' => $record->proxy_count,
            'hit_count' => $record->hit_count,
            'invalid_lines' => $record->invalid_lines ?? [],
            'nodes' => $nodes,
            'created_at' => $record->created_at->format('Y-m-d H:i:s'),
            'expires_at' => $record->expires_at->format('Y-m-d H:i:s'),
            'remaining_human' => $record->remainingHuman(),
            'page_url' => route('converter.show', ['token' => $record->token]),
            'clients' => $this->generator->buildAllClientPayloads($record),
        ];
    }
}
