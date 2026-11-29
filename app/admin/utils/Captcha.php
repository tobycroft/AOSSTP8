<?php

namespace app\admin\utils;

use app\v1\captcha\utils\CaptchaStore;

class Captcha
{
    public $key;
    public $hash;
    public $question;
    public $cookie_name = 'admin_captcha';

    protected string $codeSet = '2345678abcdefhijkmnpqrstuvwxyzABCDEFGHJKLMNPQRTUVWXY';
    protected int $length = 4;
    protected int $fontSize = 25;
    protected array $bg = [243, 251, 254];
    protected int $imageW = 0;
    protected int $imageH = 0;
    protected bool $useNoise = true;
    protected bool $useCurve = true;

    public function __construct(array $config = [])
    {
        foreach ($config as $key => $val) {
            if (property_exists($this, $key)) {
                $this->{$key} = $val;
            }
        }
    }

    public function create()
    {
        $this->generate();

        $this->imageW || $this->imageW = (int) ($this->length * $this->fontSize * 1.8);
        $this->imageH || $this->imageH = (int) ($this->fontSize * 2.5);

        $im = imagecreate($this->imageW, $this->imageH);
        imagecolorallocate($im, $this->bg[0], $this->bg[1], $this->bg[2]);
        $color = imagecolorallocate($im, random_int(1, 150), random_int(1, 150), random_int(1, 150));

        if ($this->useNoise) {
            $this->writeNoise($im);
        }
        if ($this->useCurve) {
            $this->writeCurve($im, $color);
        }

        $fontttf = public_path() . 'static/misans/misans.ttf';

        $chars = str_split($this->question);
        foreach ($chars as $index => $char) {
            $x = (int) ($this->fontSize * ($index + 1) * 1.5);
            $y = (int) ($this->fontSize + random_int(10, 20));
            $angle = random_int(-40, 40);
            imagettftext($im, $this->fontSize, $angle, $x, $y, $color, $fontttf, $char);
        }

        // 服务端保存验证码记录，cookie 只下发随机 ident；校验时原子消费，保证一次性
        // type 复用表内已有的 text，避免新增枚举值
        $ident = CaptchaStore::issue('text', (string)$this->hash, 300);
        setcookie($this->cookie_name, $ident, [
            'expires' => time() + 300,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        ob_start();
        imagegif($im);
        $content = ob_get_clean();

        return response($content, 200, ['Content-Length' => strlen($content)])->contentType('image/gif');
    }

    protected function generate(): void
    {
        $characters = str_split($this->codeSet);
        $bag = '';
        for ($i = 0; $i < $this->length; $i++) {
            $bag .= $characters[random_int(0, count($characters) - 1)];
        }
        $this->question = $bag;
        $this->key = mb_strtolower($bag, 'UTF-8');
        $this->hash = password_hash($this->key, PASSWORD_BCRYPT, ['cost' => 10]);
    }

    protected function writeNoise($im): void
    {
        $codeSet = '2345678abcdefhijkmnpqrstuvwxyz';
        for ($i = 0; $i < 10; $i++) {
            $noiseColor = imagecolorallocate($im, random_int(150, 225), random_int(150, 225), random_int(150, 225));
            for ($j = 0; $j < 5; $j++) {
                imagestring($im, 5, random_int(-10, $this->imageW), random_int(-10, $this->imageH), $codeSet[random_int(0, 29)], $noiseColor);
            }
        }
    }

    protected function writeCurve($im, $color): void
    {
        $A = random_int(1, (int) ($this->imageH / 2));
        $b = random_int((int) (-$this->imageH / 4), (int) ($this->imageH / 4));
        $f = random_int((int) (-$this->imageH / 4), (int) ($this->imageH / 4));
        $T = random_int($this->imageH, $this->imageW * 2);
        $w = (2 * M_PI) / $T;
        $px1 = 0;
        $px2 = random_int((int) ($this->imageW / 2), (int) ($this->imageW * 0.8));
        for ($px = $px1; $px <= $px2; $px++) {
            $py = $A * sin($w * $px + $f) + $b + $this->imageH / 2;
            $i = (int) ($this->fontSize / 5);
            while ($i > 0) {
                imagesetpixel($im, (int) ($px + $i), (int) ($py + $i), $color);
                $i--;
            }
        }
        $A = random_int(1, (int) ($this->imageH / 2));
        $f = random_int((int) (-$this->imageH / 4), (int) ($this->imageH / 4));
        $T = random_int($this->imageH, $this->imageW * 2);
        $w = (2 * M_PI) / $T;
        $b = $py - $A * sin($w * $px + $f) - $this->imageH / 2;
        $px1 = $px2;
        $px2 = $this->imageW;
        for ($px = $px1; $px <= $px2; $px++) {
            $py = $A * sin($w * $px + $f) + $b + $this->imageH / 2;
            $i = (int) ($this->fontSize / 5);
            while ($i > 0) {
                imagesetpixel($im, (int) ($px + $i), (int) ($py + $i), $color);
                $i--;
            }
        }
    }
}