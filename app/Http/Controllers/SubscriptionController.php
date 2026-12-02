<?php

namespace App\Http\Controllers;

use App\Models\ProxyConversion;
use App\Services\ClientConfigGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly ClientConfigGenerator $generator,
    ) {}

    public function show(Request $request, string $token, string $format = 'clash'): Response
    {
        $normalizedFormat = $this->normalizeFormat($format);

        if (! $this->generator->supports($normalizedFormat)) {
            return response("Unsupported client format: {$format}\n", 404, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        $record = ProxyConversion::findActiveByToken($token);

        if ($record === null) {
            return response("Subscription not found or expired (records are kept for up to 7 days).\n", 404, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        // Update hit stats safely without changing updated_at semantics excessively
        ProxyConversion::query()
            ->whereKey($record->getKey())
            ->update([
                'hit_count' => $record->hit_count + 1,
                'last_accessed_at' => now(),
            ]);

        $subUrl = route('subscription.show', [
            'token' => $record->token,
            'format' => $normalizedFormat,
        ]);

        $content = $this->generator->generate($record, $normalizedFormat, $subUrl, false);
        $meta = $this->generator->clients()[$normalizedFormat];

        $isDownload = $request->boolean('download');
        $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $record->token) ?: 'config';
        $asciiFilename = "{$safeBase}-{$normalizedFormat}.{$meta['extension']}";
        $utf8Filename = rawurlencode(trim($record->title)."-{$normalizedFormat}.{$meta['extension']}");
        $dispositionType = $isDownload ? 'attachment' : 'inline';

        return response($content, 200, [
            'Content-Type' => $meta['content_type'],
            'Content-Disposition' => "{$dispositionType}; filename=\"{$asciiFilename}\"; filename*=UTF-8''{$utf8Filename}",
            'Profile-Update-Interval' => '24',
            'Profile-Title' => 'base64:'.base64_encode($record->title),
            'X-Expires-At' => $record->expires_at->toIso8601String(),
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function normalizeFormat(string $format): string
    {
        $clean = strtolower(trim($format));
        $clean = preg_replace('/\.(ya?ml|txt|json|conf)$/', '', $clean) ?? $clean;

        return match ($clean) {
            'mihomo', 'meta', 'stash' => 'clash',
            'rocket', 'sr' => 'shadowrocket',
            'v2rayng', 'v2rayn', 'nekobox', 'base64' => 'v2ray',
            'sing-box', 'sfi', 'sfa' => 'singbox',
            'quantumultx', 'quantumult-x', 'qx' => 'quanx',
            'raw', 'plain', 'links' => 'uri',
            default => $clean,
        };
    }
}
