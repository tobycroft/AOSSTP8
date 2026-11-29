<?php

namespace app\v1\captcha\utils;

use think\facade\Db;

/**
 * 验证码存储与原子消费
 *
 * 验证码必须“一次性”生效：并发请求同时校验同一验证码时，只允许一个成功。
 * 实现方式为“先查询、再按查询结果条件删除”：
 *   - 只有 DELETE 影响行数 ≥ 1 的请求才算抢到验证码；
 *   - 其余并发请求影响行数为 0，直接判定验证码已失效。
 * 读与删之间的时间差不会导致同一验证码被验证多次。
 */
class CaptchaStore
{
    /** 验证码数据表 */
    const TABLE = 'ao_captcha';

    /**
     * 生成随机 ident 并写入验证码记录（门户 / 后台登录、注册使用）
     *
     * @param string $type 验证码类型（复用表中已有的 text，不新增枚举值）
     * @param string $hash 验证码答案的 hash
     * @param int    $ttl  有效期（秒），同时用于清理同类过期记录
     * @return string 写入 cookie 的 ident
     */
    public static function issue(string $type, string $hash, int $ttl = 300): string
    {
        $ident = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');

        // 顺手清理同类过期记录，避免反复刷新验证码导致表无限增长
        Db::name(self::TABLE)
            ->where('type', $type)
            ->where('date', '<', date('Y-m-d H:i:s', time() - $ttl))
            ->delete();

        Db::name(self::TABLE)->insert([
            'ident' => $ident,
            'code'  => '',
            'hash'  => $hash,
            'type'  => $type,
            'date'  => $now,
        ]);

        return $ident;
    }

    /**
     * 覆盖写入指定 ident 的验证码记录（v1 开放接口，客户端自带 ident）
     *
     * @param string $ident 客户端标识
     * @param string $type  验证码类型（slide / click / math）
     * @param string $code  答案或答案数据
     * @param string $hash  答案 hash
     */
    public static function replace(string $ident, string $type, string $code, string $hash): void
    {
        // 同一 ident 视为一次验证码会话，旧记录直接覆盖，避免并存多条可被重复校验
        Db::name(self::TABLE)
            ->where('ident', $ident)
            ->delete();

        Db::name(self::TABLE)->insert([
            'ident' => $ident,
            'code'  => $code,
            'hash'  => $hash,
            'type'  => $type,
            'date'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 原子消费验证码：并发请求中只有一个能拿到记录
     *
     * @param string $ident 验证码 ident
     * @param string $type  验证码类型
     * @return array|null 抢占成功返回记录，已被消费 / 不存在 / 参数非法返回 null
     */
    public static function consume(string $ident, string $type): ?array
    {
        $ident = trim($ident);
        if ($ident === '' || strlen($ident) > 64) {
            return null;
        }

        $row = Db::name(self::TABLE)
            ->where('ident', $ident)
            ->where('type', $type)
            ->order('date', 'desc')
            ->find();
        if (empty($row)) {
            return null;
        }

        // 条件删除：只有真正删除到记录的请求才算消费成功
        $deleted = Db::name(self::TABLE)
            ->where('ident', $ident)
            ->where('type', $type)
            ->where('hash', $row['hash'])
            ->where('date', $row['date'])
            ->delete();
        if ((int)$deleted < 1) {
            return null;
        }

        // 清理同一 ident 可能残留的并发重复记录，防止同一验证码被再次校验
        Db::name(self::TABLE)
            ->where('ident', $ident)
            ->where('type', $type)
            ->delete();

        return $row;
    }

    /**
     * 验证码记录是否已过期
     *
     * @param array $row 验证码记录
     * @param int   $ttl 有效期（秒）
     */
    public static function expired(array $row, int $ttl): bool
    {
        $created = strtotime((string)($row['date'] ?? ''));
        return $created === false || $created + $ttl < time();
    }
}
