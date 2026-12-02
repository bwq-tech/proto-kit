<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $client_uuid
 * @property string $token
 * @property string $title
 * @property string $raw_input
 * @property array<int, array<string, mixed>> $parsed_proxies
 * @property array<int, array<string, mixed>>|null $invalid_lines
 * @property int $proxy_count
 * @property int $hit_count
 * @property Carbon|null $last_accessed_at
 * @property Carbon $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class ProxyConversion extends Model
{
    use SoftDeletes;

    protected $table = 'proxy_conversions';

    protected $fillable = [
        'client_uuid',
        'token',
        'title',
        'raw_input',
        'parsed_proxies',
        'invalid_lines',
        'proxy_count',
        'hit_count',
        'last_accessed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'parsed_proxies' => 'array',
            'invalid_lines' => 'array',
            'proxy_count' => 'integer',
            'hit_count' => 'integer',
            'last_accessed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('expires_at', '<=', now());
    }

    public function scopeForClient(Builder $query, string $clientUuid): Builder
    {
        return $query->where('client_uuid', $clientUuid);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }

    public function remainingHuman(): string
    {
        if ($this->isExpired()) {
            return '已过期';
        }

        $totalMinutes = (int) now()->diffInMinutes($this->expires_at);
        $days = intdiv($totalMinutes, 1440);
        $hours = intdiv($totalMinutes % 1440, 60);
        $minutes = $totalMinutes % 60;

        if ($days > 0) {
            return sprintf('剩余 %d 天 %d 小时', $days, $hours);
        }

        if ($hours > 0) {
            return sprintf('剩余 %d 小时 %d 分钟', $hours, $minutes);
        }

        return $minutes > 0 ? sprintf('剩余 %d 分钟', $minutes) : '不足 1 分钟';
    }

    public static function pruneExpired(?string $clientUuid = null): int
    {
        $query = static::query()->expired();

        if ($clientUuid !== null && $clientUuid !== '') {
            $query->where('client_uuid', $clientUuid);
        }

        return (int) $query->delete();
    }

    public static function findActiveByToken(string $token): ?self
    {
        /** @var self|null $record */
        $record = static::query()->where('token', $token)->first();

        if ($record === null) {
            return null;
        }

        if ($record->isExpired()) {
            $record->delete();

            return null;
        }

        return $record;
    }

    public static function retentionDays(): int
    {
        return max(1, (int) config('converter.retention_days', 7));
    }
}
