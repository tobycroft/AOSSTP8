<?php

namespace app\admin\utils;

use RuntimeException;

class CaptchaDemoStore
{
    private const TTL = 300;

    public static function put(string $id, array $state): void
    {
        self::validateId($id);
        $state['expires'] = time() + self::TTL;
        $directory = app()->getRuntimePath() . 'captcha_demo' . DIRECTORY_SEPARATOR;
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建演示验证码存储目录');
        }

        foreach (glob($directory . '*.json') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - self::TTL) {
                @unlink($file);
            }
        }

        $content = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents(self::path($id), $content, LOCK_EX) === false) {
            throw new RuntimeException('无法保存演示验证码');
        }
    }

    public static function consume(string $id): ?array
    {
        self::validateId($id);
        $path = self::path($id);
        if (!is_file($path)) {
            return null;
        }

        $handle = fopen($path, 'c+');
        if ($handle === false) {
            throw new RuntimeException('无法读取演示验证码');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('无法锁定演示验证码');
            }

            $content = stream_get_contents($handle);
            $state = is_string($content) ? json_decode($content, true) : null;
            $valid = is_array($state) && (int)($state['expires'] ?? 0) >= time();

            ftruncate($handle, 0);
            rewind($handle);
            fflush($handle);

            if ($valid) {
                return $state;
            }
            return null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            @unlink($path);
        }
    }

    private static function path(string $id): string
    {
        return app()->getRuntimePath() . 'captcha_demo' . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private static function validateId(string $id): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new RuntimeException('演示验证码标识无效');
        }
    }
}
