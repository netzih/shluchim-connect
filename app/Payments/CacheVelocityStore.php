<?php

namespace App\Payments;

use Illuminate\Support\Facades\Cache;
use Payarc\VelocityStore;

/**
 * Keeps payarc-php's card-testing counters in Laravel's cache, separately for each organization.
 */
class CacheVelocityStore implements VelocityStore
{
    public function __construct(private string $prefix) {}

    public function get(string $key): ?array
    {
        $value = Cache::get($this->prefix.$key);

        return is_array($value) ? $value : null;
    }

    public function set(string $key, array $value, int $ttl): void
    {
        Cache::put($this->prefix.$key, $value, max(1, $ttl));
    }

    public function delete(string $key): void
    {
        Cache::forget($this->prefix.$key);
    }
}
