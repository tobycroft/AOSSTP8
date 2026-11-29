<?php

namespace app\admin\utils;

use app\admin\model\AdminUserModel;
use Ret;

class AdminAuth
{
    /**
     * 生成登录令牌。
     *
     * 结构：base64url(用户ID|IP|过期时间|随机串|签名)
     * 签名密钥由该用户当前 password_hash 派生：密码一改，旧 token 立即失效。
     * 数据库 admin_user.token 只保留最后一个 token，天然实现单端登录（后登录踢前登录）。
     */
    public static function generateToken(int $userId, string $ip, string $passwordHash, int $now = 0): string
    {
        $now = $now > 0 ? $now : time();
        $end = $now + self::tokenTtl();
        $nonce = bin2hex(random_bytes(16));
        $payload = implode('|', [(string)$userId, $ip, (string)$end, $nonce]);
        $signature = self::sign($payload, $passwordHash);
        return self::base64UrlEncode($payload . '|' . $signature);
    }

    /**
     * 校验 token 内容是否与当前用户 / 当前 IP / 当前密码匹配。
     * 数据库 token 相等性由 getLoginUser() 的查询负责。
     */
    public static function verifyToken(string $token, array $user, ?string $ip = null): bool
    {
        if ($token === '' || empty($user)) {
            return false;
        }

        $parts = self::decodeToken($token);
        if (count($parts) !== 5) {
            return false;
        }
        [$uid, $tokenIp, $end, $nonce, $signature] = $parts;

        if (!ctype_digit($uid) || (int)$uid !== (int)($user['id'] ?? 0)) {
            return false;
        }

        $ip = $ip ?? self::clientIp();
        if (!hash_equals($ip, $tokenIp)) {
            return false;
        }

        if (!ctype_digit($end) || (int)$end <= time()) {
            return false;
        }

        if (preg_match('/^[a-f0-9]{32}$/i', $nonce) !== 1
            || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return false;
        }

        $payload = implode('|', [$uid, $tokenIp, $end, $nonce]);
        if (!hash_equals(self::sign($payload, (string)($user['password'] ?? '')), $signature)) {
            return false;
        }

        return hash_equals((string)($user['token'] ?? ''), $token);
    }

    /**
     * token 服务端有效期（秒），与浏览器 cookie 保持一致。
     */
    public static function tokenTtl(): int
    {
        $ttl = (int)config('app.admin_token_ttl');
        return $ttl >= 60 ? $ttl : 86400;
    }

    /**
     * 当前请求来源 IP。
     * 直连时只信 REMOTE_ADDR；只有 REMOTE_ADDR 是回环/内网时才采信 X-Forwarded-For，
     * 避免外部客户端伪造 XFF 绕过 IP 绑定。
     */
    public static function clientIp(): string
    {
        $remote = trim((string)request()->ip());
        $behindProxy = $remote === '' || $remote === '127.0.0.1' || $remote === '::1'
            || preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', $remote) === 1;

        if ($behindProxy) {
            $xff = trim((string)request()->header('X-Forwarded-For', ''));
            if ($xff !== '') {
                $candidate = trim(explode(',', $xff)[0]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
            $real = trim((string)request()->header('X-Real-IP', ''));
            if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) {
                return $real;
            }
        }
        return $remote;
    }

    /**
     * 获取当前登录用户（仅从 header / cookie 取 token，不接受 URL 参数）。
     */
    public static function getLoginUser(): array
    {
        $header = request()->header('admin-token', '');
        $token = is_string($header) ? trim($header) : '';
        $cookieAuth = $token === '';
        if ($cookieAuth) {
            $token = trim((string)($_COOKIE['admin_token'] ?? ''));
            if ($token === '' || !self::validCookieOrigin()) {
                return [];
            }
        }

        $model = new AdminUserModel();
        $user = $model->where('token', '=', $token)
            ->where('status', '=', 1)
            ->findOrEmpty();

        if ($user->isEmpty()) {
            return [];
        }

        $userData = $user->toArray();
        if (!self::verifyToken($token, $userData)) {
            return [];
        }

        return $userData;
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

    /**
     * 获取当前登录用户，未登录则直接返回失败
     */
    public static function requireLogin(): array
    {
        $user = self::getLoginUser();
        if (empty($user)) {
            // 页面加载（GET）直接跳转登录页，AJAX（POST/PUT/DELETE）返回 JSON
            if (request()->isGet()) {
                header('Location: /admin/login');
                exit;
            }
            Ret::Fail(-1, null, '登录失效请重新登录');
        }
        return $user;
    }

    /**
     * 要求超级管理员身份，非超管直接 403
     *
     * 用于管理员账号与角色的增删改：这类操作本身就是提权入口，
     * 不能让"任意已登录用户"都能改别人的密码或给谁分配角色。
     */
    public static function requireSuper(): array
    {
        $user = self::requireLogin();
        if ((int)($user['is_super'] ?? 0) !== 1) {
            Ret::Fail(403, null, '该操作仅限超级管理员');
        }
        return $user;
    }

    /**
     * 统计当前仍处于启用状态的超管数量
     */
    public static function countActiveSuper(): int
    {
        $model = new AdminUserModel();
        return (int)$model->where('is_super', '=', 1)
            ->where('status', '=', 1)
            ->count();
    }

    private static function sign(string $payload, string $passwordHash): string
    {
        return hash_hmac('sha256', $payload, hash('sha256', $passwordHash));
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function decodeToken(string $token): array
    {
        if ($token === '' || strlen($token) > 512
            || preg_match('/^[A-Za-z0-9_-]+$/', $token) !== 1) {
            return [];
        }

        $remainder = strlen($token) % 4;
        if ($remainder === 1) {
            return [];
        }

        $padded = strtr($token, '-_', '+/');
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            return [];
        }

        $parts = explode('|', $decoded, 6);
        return count($parts) === 5 ? $parts : [];
    }
}
