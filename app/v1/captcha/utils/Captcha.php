<?php

namespace app\v1\captcha\utils;

use tobycroft\captcha\Captcha as TobycroftCaptcha;

class Captcha extends TobycroftCaptcha
{
    /**
     * 验证码可用字体白名单。
     * 已剔除 Khand Medium（3.ttf）：超窄压缩体，字身被挤压后即使答案是正确字符也常被误认。
     */
    public const TTFS = ['1.ttf', '2.ttf', '4.ttf', '5.ttf', '6.ttf'];

    private $session = null;

    public static function randomFontttf(): string
    {
        return self::TTFS[array_rand(self::TTFS)];
    }

    public $key;
    public $hash;
    public $question;

    protected function generate(): array
    {
        $bag = '';

        if ($this->math) {
            $this->useZh = false;
            $this->length = 5;

            $x = random_int(10, 30);
            $y = random_int(1, 9);
            $bag = "{$x} + {$y} = ";
            $key = $x + $y;
            $key .= '';
        } else {
            if ($this->useZh) {
                $characters = preg_split('/(?<!^)(?!$)/u', $this->zhSet);
            } else {
                $characters = str_split($this->codeSet);
            }

            for ($i = 0; $i < $this->length; $i++) {
                $bag .= $characters[random_int(0, count($characters) - 1)];
            }

            $key = mb_strtolower($bag, 'UTF-8');
        }

        $hash = password_hash($key, PASSWORD_BCRYPT, ['cost' => 10]);

        $this->key = $key;
        $this->hash = $hash;
        $this->question = $bag;

        return [
            'value' => $bag,
            'key' => $hash,
        ];
    }
}
