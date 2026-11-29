<?php

namespace app\index\controller;

use app\v1\captcha\utils\CaptchaStore;
use app\v1\captcha\utils\GifCaptcha;
use BaseController\CommonController;

class Captcha extends CommonController
{
    public function gif()
    {
        $config = [
            'length' => 4,
            'codeSet' => '0123456789',
            'fontSize' => 25,
            'useCurve' => true,
            'useNoise' => true,
            'bg' => [243, 251, 254],
            'renderMode' => 'persistence',
            'columnWidth' => 6,
            'frameDelay' => 3,
        ];

        $capt = new GifCaptcha($config);
        $response = $capt->create();

        // 服务端保存验证码记录，cookie 只下发随机 ident；校验时原子消费，保证一次性
        // type 复用表内已有的 text，避免新增枚举值
        $ident = CaptchaStore::issue('text', (string)$capt->hash, 300);
        setcookie('user_captcha', $ident, [
            'expires' => time() + 300,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        return $response;
    }
}
