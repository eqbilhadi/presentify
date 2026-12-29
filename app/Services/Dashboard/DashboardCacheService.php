<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Closure;
use Illuminate\Support\Facades\Cache;

class DashboardCacheService
{
    public const TTL_SHORT = 60;

    public const TTL_MEDIUM = 120;

    public const TTL_ANALYTICS = 180;

    public const TTL_MULTI_MONTH = 300;

    /**
     * Cache a dashboard payload under a tenant-aware, versioned short-TTL key.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $resolver
     * @return T
     */
    public function remember(
        string $section,
        array $params,
        int $ttlSeconds,
        Closure $resolver,
        bool $forceRefresh = false,
        ?string $contextOverride = null,
    ): mixed {
        $ttl = max(self::TTL_SHORT, min(self::TTL_MULTI_MONTH, $ttlSeconds));
        $key = $this->buildKey($section, $params, $contextOverride);

        if ($forceRefresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, $ttl, $resolver);
    }

    public function invalidate(string $section, ?string $contextOverride = null): void
    {
        $versionKey = $this->versionKey($section, $contextOverride);
        $current = Cache::get($versionKey);
        $next = is_numeric($current) ? ((int) $current) + 1 : 2;

        Cache::forever($versionKey, $next);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function buildKey(string $section, array $params = [], ?string $contextOverride = null): string
    {
        $context = $this->resolveContext($contextOverride);
        $version = $this->currentVersion($section, $contextOverride);
        ksort($params);
        $fingerprint = md5((string) json_encode($params));

        return "dashboard:{$context}:{$section}:v{$version}:{$fingerprint}";
    }

    private function currentVersion(string $section, ?string $contextOverride = null): int
    {
        $version = Cache::get($this->versionKey($section, $contextOverride));

        return is_numeric($version) ? (int) $version : 1;
    }

    private function versionKey(string $section, ?string $contextOverride = null): string
    {
        $context = $this->resolveContext($contextOverride);

        return "dashboard:{$context}:{$section}:version";
    }

    private function resolveContext(?string $contextOverride = null): string
    {
        if (is_string($contextOverride) && $contextOverride !== '') {
            return $contextOverride;
        }

        if (tenancy()->initialized && tenant() !== null) {
            return 'tenant:'.(string) tenant()->getTenantKey();
        }

        return 'central';
    }
}
