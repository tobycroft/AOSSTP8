<?php

namespace app\index\utils;

use app\index\model\UserModel;
use Ret;

class UserAuth
{
    public static function generateToken(int $userId, string $passwordHash, int $now = 0): string
    {
        $now = $now > 0 ? $now : time();
        $end = sprintf('%08x', $now + self::tokenTtl());
        $nonce = self::base64UrlEncode(random_bytes(12));
        $signature = self::base64UrlEncode(substr(hash_hmac(
            'sha256',
            $userId . '|' . $end . '|' . $nonce,
            hash('sha256', $passwordHash),
            true
        ), 0, 16));
        return $end . $nonce . $signature;
    }

    public static function verifyToken(string $token, array $user, int $now = 0): bool
    {
        if ($token === '' || empty($user)) {
            return false;
        }

        $parts = self::decodeToken($token);
        if ($parts === null) {
            return false;
        }
        [$end, $nonce, $signature] = $parts;
        $now = $now > 0 ? $now : time();
        if ($end <= $now) {
            return false;
        }

        $expected = self::base64UrlEncode(substr(hash_hmac(
            'sha256',
            (int)($user['id'] ?? 0) . '|' . sprintf('%08x', $end) . '|' . $nonce,
            hash('sha256', (string)($user['password'] ?? '')),
            true
        ), 0, 16));
        return hash_equals($expected, $signature)
            && hash_equals((string)($user['token'] ?? ''), $token);
    }

    public static function tokenTtl(): int
    {
        $ttl = (int)config('app.user_token_ttl');
        return $ttl >= 60 ? $ttl : 86400;
    }

    public static function getLoginUser(): array
    {
        $header = request()->header('user-token', '');
        $headerToken = is_string($header) ? trim($header) : '';
        $token = $headerToken !== '' ? $headerToken : trim((string)($_COOKIE['user_token'] ?? ''));
        if ($token === '' || ($headerToken === '' && !self::validCookieOrigin())) {
            return [];
        }

        $user = (new UserModel())->where('token', '=', $token)
            ->where('status', '=', 1)
            ->findOrEmpty();
        if ($user->isEmpty()) {
            return [];
        }

        $userData = $user->toArray();
        return self::verifyToken($token, $userData) ? $userData : [];
    }

    public static function requireLogin(): array
    {
        $user = self::getLoginUser();
        if (empty($user)) {
            if (request()->isGet()) {
                header('Location: /login');
                exit;
            }
            Ret::Fail(-1, null, '登录失效请重新登录');
        }
        return $user;
    }

    private static function validCookieOrigin(): bool
    {
        if (request()->isGet() || request()->isOptions() || request()->method(true) === 'HEAD') {
            return true;
        }
        $origin = trim((string)request()->header('Origin', ''));
        if ($origin === '') {
            return false;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = request()->isSsl() ? 'https' : 'http';
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $requestPort = request()->port() ?: ($scheme === 'https' ? 443 : 80);
        return strtolower((string)$parts['scheme']) === $scheme
            && strtolower((string)$parts['host']) === strtolower(request()->host(true))
            && $port === $requestPort;
    }

    private static function decodeToken(string $token): ?array
    {
        if (preg_match('/^([0-9a-f]{8})([A-Za-z0-9_-]{16})([A-Za-z0-9_-]{22})$/', $token) !== 1) {
            return null;
        }
        return [hexdec(substr($token, 0, 8)), substr($token, 8, 16), substr($token, 24, 22)];
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
