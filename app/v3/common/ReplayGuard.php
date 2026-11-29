<?php

namespace app\v3\common;

use think\facade\Cache;

final class ReplayGuard
{
    public static function consume(string $identifier, int $ttl): bool
    {
        $ttl = max(1, $ttl);
        $lock = fopen(runtime_path() . 'replay.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open replay lock');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to acquire replay lock');
            }
            $cache = Cache::store('limiter');
            $key = 'replay:' . hash('sha256', $identifier);
            if ($cache->get($key) !== null) {
                return false;
            }
            if (!$cache->set($key, 1, $ttl)) {
                throw new \RuntimeException('Unable to store replay marker');
            }
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
