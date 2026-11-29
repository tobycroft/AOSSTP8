<?php

namespace app\v3\file\service;

use app\v3\common\ReplayGuard;

final class UploadTokenService
{
    public const DEFAULT_TTL = 300;
    public const MIN_TTL = 30;
    public const MAX_TTL = 86400;

    public static function normalizeTtl(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_TTL;
        }
        $ttl = (int)$value;
        if ($ttl <= 0) {
            return self::DEFAULT_TTL;
        }
        return max(self::MIN_TTL, min($ttl, self::MAX_TTL));
    }

    public static function randomSalt(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function sign(
        string $ip,
        int $endTime,
        string $kid,
        int $bucketId,
        string $nonce,
        string $secret,
        string $salt = ''
    ): string {
        return md5(hash(
            'sha256',
            $ip . '|' . $endTime . '|' . $kid . '|' . $bucketId . '|' . $nonce . '|' . $secret . '|' . $salt
        ));
    }

    public static function issue(
        string $ip,
        string $kid,
        int $bucketId,
        string $secret,
        int $ttl = self::DEFAULT_TTL,
        string $salt = '',
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $end = $now + self::normalizeTtl($ttl);
        $nonce = bin2hex(random_bytes(16));
        $payload = $ip . '|' . $end . '|' . $kid . '|' . $bucketId . '|' . $nonce . '|'
            . self::sign($ip, $end, $kid, $bucketId, $nonce, $secret, $salt);
        return [
            'token' => base64_encode($payload),
            'expired_at' => $end,
        ];
    }

    public static function decode(string $token): ?array
    {
        $token = str_replace(' ', '+', trim($token));
        if ($token === '' || strlen($token) > 512) {
            return null;
        }
        $normal = strtr($token, '-_', '+/');
        $normal .= str_repeat('=', (4 - strlen($normal) % 4) % 4);
        $raw = base64_decode($normal, true);
        if ($raw === false) {
            return null;
        }
        if (preg_match('/^([^|]{0,64})\|(\d{1,12})\|([0-9a-f]{8})\|(\d{1,12})\|([0-9a-f]{32})\|([0-9a-f]{32})$/', $raw, $m) !== 1) {
            return null;
        }
        return [
            'ip' => $m[1],
            'end' => (int)$m[2],
            'kid' => $m[3],
            'bucket_id' => (int)$m[4],
            'nonce' => $m[5],
            'sign' => $m[6],
        ];
    }

    public static function verify(array $parsed, string $secret, string $salt = ''): bool
    {
        $expected = self::sign(
            $parsed['ip'],
            $parsed['end'],
            $parsed['kid'],
            $parsed['bucket_id'],
            $parsed['nonce'],
            $secret,
            $salt
        );
        return hash_equals($expected, $parsed['sign']);
    }

    public static function consume(string $token, int $end): bool
    {
        return ReplayGuard::consume('upload:' . hash('sha256', $token), max(1, $end - time()));
    }
}
