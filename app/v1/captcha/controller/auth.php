<?php

namespace app\v1\captcha\controller;

use app\v1\captcha\model\CaptchaIpModel;
use app\v1\captcha\utils\CaptchaStore;

class auth extends text
{
    /** 验证码有效期（秒），与生成端 expire 保持一致。 */
    private const TTL = 1800;

    public function check()
    {
        $this->verify(\Input::Post("code"), self::TTL);
    }

    public function check_in_time()
    {
        // second 由客户端提交，只允许缩短有效期，不允许超过服务端上限
        $second = \Input::PostInt("second");
        $ttl = ($second > 0 && $second < self::TTL) ? $second : self::TTL;
        $this->verify(\Input::Post("code"), $ttl);
    }

    /**
     * 原子消费验证码后再比对答案：
     * 并发请求中只有一个能拿到记录，其余直接失败；失败和过期同样已消费，强制重新获取避免穷举。
     */
    private function verify($code, int $ttl): void
    {
        $capt = CaptchaStore::consume($this->ident, 'math');
        if (empty($capt)) {
            \Ret::Fail(403, null, "验证码错误");
        }
        if (CaptchaStore::expired($capt, $ttl)) {
            \Ret::Fail(403, null, "验证码已经过期啦");
        }
        if (!hash_equals((string)$capt["code"], (string)$code)) {
            \Ret::Fail(403, null, "验证码错误");
        }

        CaptchaIpModel::create(["ident" => $this->ident]);
        \Ret::Success(0, null, "验证码正确");
    }

}