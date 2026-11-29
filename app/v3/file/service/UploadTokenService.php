<?php

namespace app\v3\file\service;

/**
 * V3 无状态上传凭证服务
 *
 * 签发时把「来源 IP、过期时间、项目 kid、Bucket id」连同签名一起编进 key，
 * 服务端不再落 ao_attachment_token；上传阶段只做验签，不再读写该表。
 *
 * key 格式（标准 Base64，保留 + / = 填充）：
 *   base64("{ip}|{end_time}|{kid}|{bucket_id}|{md5(sha256({ip}|{end_time}|{kid}|{bucket_id}|{secret}|{salt}))}")
 *
 * secret 与 salt 都不随 key 下发，仅在服务端签发 / 验签时参与签名：
 *   - secret 是每个项目的凭证，变更会导致 SDK 信封鉴权失效；
 *   - salt 与有效期按 Bucket 配置（ao_v3_storage），只影响上传 key；后台改某个
 *     Bucket 的 salt 即可让该 Bucket 所有未过期 key 立即失效，其他 Bucket 与
 *     SDK / 其他 v3 接口完全无感。
 *
 * 与 file delivery 取件码（AttachmentDeliveryService）的差异：
 *   - 取件码签名是 md5(end|id|secret)，本服务按约定使用 md5(sha256(...))
 *   - 取件码靠 attachment id 反查 secret；本服务靠 kid 直接定位项目 secret
 *
 * 安全边界：
 *   - 签名覆盖 payload 全部字段，篡改任一字段都会验签失败
 *   - kid ↔ Bucket 归属在签发阶段由 api_resolve() 校验；签名锁定 bucket_id 后，
 *     上传阶段不重复查归属，仅用 api_find_id() 加载落盘配置（自带 status=1 过滤）
 *   - 过期时间在上传阶段强制校验；IP 仅在签发时显式指定（SDK 的 ip 参数）才绑定并校验，
 *     留空则跳过 IP 校验，保持既有 SDK 不传 ip 的调用行为
 *   - secret 重置 / 项目停用 / 对应 Bucket 的 salt 变更后，旧 key 立即失效
 */
final class UploadTokenService
{
    /** 上传凭证默认有效期（秒），与原 ao_attachment_token 方案一致 */
    public const DEFAULT_TTL = 300;

    /** 后台可配置的有效期下限与上限（秒） */
    public const MIN_TTL = 30;
    public const MAX_TTL = 86400;

    /**
     * 归一化有效期：非法值回退默认值，越界值截断到上下限。
     * 供签发链路与后台保存共用，避免两处口径不一致。
     */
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

    /** 生成新的上传盐值：16 位十六进制（8 字节密码学安全随机） */
    public static function randomSalt(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * 生成签名：md5(sha256(ip|end|kid|bucket|secret|salt))
     *
     * salt 可为空串，兼容尚未执行 DDL / 存量项目未设置盐值的场景。
     */
    public static function sign(
        string $ip,
        int $endTime,
        string $kid,
        int $bucketId,
        string $secret,
        string $salt = ''
    ): string {
        return md5(hash(
            'sha256',
            $ip . '|' . $endTime . '|' . $kid . '|' . $bucketId . '|' . $secret . '|' . $salt
        ));
    }

    /**
     * 签发无状态上传 key
     *
     * @param int $ttl 有效期（秒），内部归一化到 [MIN_TTL, MAX_TTL]
     * @param string $salt 项目上传签名盐值，不随 key 下发
     * @return array{token:string,expired_at:int} expired_at 为 Unix 时间戳
     */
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
        $payload = $ip . '|' . $end . '|' . $kid . '|' . $bucketId . '|'
            . self::sign($ip, $end, $kid, $bucketId, $secret, $salt);
        return [
            'token' => base64_encode($payload),
            'expired_at' => $end,
        ];
    }

    /**
     * 解析 key；兼容 URL-safe 字符，以及 query 中 + 被解码成空格的情况。
     *
     * @return array{ip:string,end:int,kid:string,bucket_id:int,sign:string}|null
     */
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
        // IP 段允许为空：签发时未指定 ip 则不绑定来源 IP（与既有 SDK 行为一致）
        if (preg_match('/^([^|]{0,64})\|(\d{1,12})\|([0-9a-f]{8})\|(\d{1,12})\|([0-9a-f]{32})$/', $raw, $m) !== 1) {
            return null;
        }
        return [
            'ip' => $m[1],
            'end' => (int)$m[2],
            'kid' => $m[3],
            'bucket_id' => (int)$m[4],
            'sign' => $m[5],
        ];
    }

    /**
     * 验签：用恒定时比对，避免时序侧信道
     *
     * salt 必须与签发时一致，否则签名不匹配——这是后台轮换盐值使旧 key
     * 立即失效的实现基础。
     */
    public static function verify(array $parsed, string $secret, string $salt = ''): bool
    {
        $expected = self::sign(
            $parsed['ip'],
            $parsed['end'],
            $parsed['kid'],
            $parsed['bucket_id'],
            $secret,
            $salt
        );
        return hash_equals($expected, $parsed['sign']);
    }
}
