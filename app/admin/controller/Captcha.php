<?php

namespace app\admin\controller;

use app\v1\captcha\utils\CaptchaStore;
use app\v1\captcha\utils\GifCaptcha;
use BaseController\CommonController;

class Captcha extends CommonController
{
    /**
     * 后台登录验证码：与门户一致的多帧动态 GIF。
     *
     * GifCaptcha 只负责出图，落库与 cookie 由调用方完成（门户 captcha/gif 同款写法）。
     */
    public function gif()
    {
        $config = [
            'length' => 4,
            'codeSet' => '2345678abcdefhijkmnpqrstuvwxyz',
            'fontSize' => 25,
            'useCurve' => true,
            'useNoise' => true,
            'bg' => [243, 251, 254],
            'renderMode' => 'persistence',
            'columnWidth' => 1,
            'frameDelay' => 1,
        ];

        $capt = new GifCaptcha($config);
        $response = $capt->create();

        // 服务端保存验证码记录，cookie 只下发随机 ident；校验时原子消费，保证一次性。
        // type 用 text，与 Login@index 的 CaptchaStore::consume($ident, 'text') 对应。
        $ident = CaptchaStore::issue('text', (string)$capt->hash, 300);
        setcookie('admin_captcha', $ident, [
            'expires' => time() + 300,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        return $response;
    }
}