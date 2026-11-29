<?php

namespace app\v3\file\service;

/**
 * V3 无状态上传凭证服务
 *
 * 签发时把「来源 IP、过期时间、项目 kid、Bucket id」连同签名一起编进 key，
 * 服务端不再落 ao_attachment_token；上传阶段只做验签，不再读写该表。
 *
 * key 格式（标准 Base64，保留 + / = 填充）：
 *   base64("{ip}|{end_time}|{kid}|{bucket_id}|{md5(sha256({ip}|{end_time}|{kid}|{bucket_id}|{secret}))}")
 *
 * 与 file delivery 取件码（AttachmentDeliveryService）的差异：
 *   - 取件码签名是 md5(end|id|secret)，本服务按约定使用 md5(sha256(...))
 *   - 取件码靠 attachment id 反查 secret；本服务靠 kid 直接定位项目 secret
 *
 * 安全边界：
 *   - secret 只在服务端持有，签名覆盖全部字段，篡改任一字段都会验签失败
 *   - kid ↔ Bucket 归属在签发阶段由 api_resolve() 校验；签名锁定 bucket_id 后，
 *     上传阶段不重复查归属，仅用 api_find_id() 加载落盘配置（自带 status=1 过滤）
 *   - 过期时间在上传阶段强制校验；IP 仅在签发时显式指定（SDK 的 ip 参数）才绑定并校验，
 *     留空则跳过 IP 校验，保持既有 SDK 不传 ip 的调用行为
 *   - secret 重置 / 项目停用后旧 key 因 kid 失效自然作废
 */
final class UploadTokenService
{
    /** 上传凭证有效期（秒），与原 ao_attachment_token 方案一致 */
    public const TTL = 300;

    /**
     * 生成签名：md5(sha256(ip|end|kid|bucket|secret))
     */
    public static function sign(string $ip, int $endTime, string $kid, int $bucketId, string $secret): string
    {
        return md5(hash('sha256', $ip . '|' . $endTime . '|' . $kid . '|' . $bucketId . '|' . $secret));
    }

    /**
     * 签发无状态上传 key
     *
     * @return array{token:string,expired_at:int} expired_at 为 Unix 时间戳
     */
    public static function issue(string $ip, string $kid, int $bucketId, string $secret, ?int $now = null): array
    {
        $now = $now ?? time();
        $end = $now + self::TTL;
        $payload = $ip . '|' . $end . '|' . $kid . '|' . $bucketId . '|'
            . self::sign($ip, $end, $kid, $bucketId, $secret);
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
     */
    public static function verify(array $parsed, string $secret): bool
    {
        $expected = self::sign(
            $parsed['ip'],
            $parsed['end'],
            $parsed['kid'],
            $parsed['bucket_id'],
            $secret
        );
        return hash_equals($expected, $parsed['sign']);
    }
}
