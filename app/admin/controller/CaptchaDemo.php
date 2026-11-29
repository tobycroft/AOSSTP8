<?php

namespace app\admin\controller;

use app\admin\utils\AdminAuth;
use app\v1\captcha\utils\Captcha;
use app\v1\captcha\utils\ClickCaptcha;
use app\v1\captcha\utils\GifCaptcha;
use app\v1\captcha\utils\SlideCaptcha;
use BaseController\CommonController;
use Ret;
use think\Config;
use think\Session;

class CaptchaDemo extends CommonController
{
    private const IMAGE_TYPES = [
        'static_text',
        'static_math',
        'static_chinese',
        'gif_character',
        'gif_fast',
        'gif_persistence',
    ];

    private const TYPES = [
        'static_text',
        'static_math',
        'static_chinese',
        'gif_character',
        'gif_fast',
        'gif_persistence',
        'slide',
        'click',
    ];

    public function initialize()
    {
        parent::initialize();
        AdminAuth::requireLogin();
    }

    public function index()
    {
        if (request()->method() !== 'GET') {
            Ret::Fail(405, null, '不支持的请求方法');
        }

        return $this->renderPage('captcha_demo/index', [], '验证码效果演示', 'captcha', 'captcha_demo');
    }

    public function generate()
    {
        if (request()->method() !== 'GET') {
            Ret::Fail(405, null, '不支持的请求方法');
        }

        $type = request()->get('type', '');
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            Ret::Fail(400, null, '不支持的验证码类型');
        }

        $session = new Session($this->app);
        $id = bin2hex(random_bytes(16));
        $state = [
            'type' => $type,
            'expires' => time() + 300,
        ];

        if (in_array($type, self::IMAGE_TYPES, true)) {
            if (str_starts_with($type, 'gif_')) {
                $captcha = $this->createGif($type);
                $response = $captcha->create();
            } else {
                $captcha = $this->createStatic($type);
                $response = $captcha->create();
            }

            $state['answer'] = mb_strtolower((string)$captcha->key, 'UTF-8');
            $session->set('captcha_demo.' . $id, $state);

            return $response->header([
                'X-Captcha-Demo-Id' => $id,
                'Cache-Control' => 'no-store',
            ]);
        }

        header('Cache-Control: no-store');
        header('X-Captcha-Demo-Id: ' . $id);

        if ($type === 'slide') {
            $captcha = new SlideCaptcha([
                'bgWidth' => 300,
                'bgHeight' => 150,
                'blockSize' => 40,
                'radius' => 9,
                'tolerance' => 4,
            ]);
            $data = $captcha->generate();
            $state['answer'] = $captcha->x;
            $session->set('captcha_demo.' . $id, $state);
            unset($data['x']);

            Ret::Success(0, $data);
        }

        $captcha = new ClickCaptcha([
            'bgWidth' => 300,
            'bgHeight' => 200,
            'fontSize' => 28,
            'tolerance' => 22,
        ]);
        $data = $captcha->generate();
        $state['answer'] = $captcha->targets;
        $session->set('captcha_demo.' . $id, $state);

        Ret::Success(0, $data);
    }

    public function check()
    {
        if (request()->method() !== 'POST') {
            Ret::Fail(405, null, '不支持的请求方法');
        }

        $payload = request()->post();
        $id = $payload['id'] ?? '';
        $type = $payload['type'] ?? '';
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1
            || !is_string($type) || !in_array($type, self::TYPES, true)) {
            Ret::Fail(400, null, '演示验证码参数无效');
        }

        $session = new Session($this->app);
        $key = 'captcha_demo.' . $id;
        $state = $session->get($key);
        $session->delete($key);

        if (!is_array($state) || ($state['type'] ?? '') !== $type
            || (int)($state['expires'] ?? 0) < time()) {
            Ret::Fail(403, null, '演示验证码已失效，请刷新');
        }

        if (in_array($type, self::IMAGE_TYPES, true)) {
            $value = $payload['value'] ?? '';
            if (!is_string($value) || strlen($value) > 64) {
                Ret::Fail(400, null, '请输入验证码');
            }
            $valid = hash_equals((string)$state['answer'], mb_strtolower(trim($value), 'UTF-8'));
        } elseif ($type === 'slide') {
            $value = $payload['value'] ?? null;
            $x = filter_var($value, FILTER_VALIDATE_INT);
            $valid = $x !== false && $x >= 0 && $x <= 300 && abs($x - (int)$state['answer']) <= 4;
        } else {
            $raw = $payload['clicks'] ?? '';
            $clicks = is_string($raw) ? json_decode($raw, true) : null;
            $targets = is_array($state['answer'] ?? null) ? $state['answer'] : [];
            $valid = is_array($clicks) && count($clicks) === count($targets) && count($clicks) > 0 && count($clicks) <= 10;
            if ($valid) {
                foreach ($targets as $index => $target) {
                    $click = $clicks[$index] ?? null;
                    $x = is_array($click) ? filter_var($click['x'] ?? null, FILTER_VALIDATE_INT) : false;
                    $y = is_array($click) ? filter_var($click['y'] ?? null, FILTER_VALIDATE_INT) : false;
                    if ($x === false || $y === false || $x < 0 || $x > 300 || $y < 0 || $y > 200) {
                        $valid = false;
                        break;
                    }
                    $distance = sqrt(($x - (int)$target['x']) ** 2 + ($y - (int)$target['y']) ** 2);
                    if ($distance > 22) {
                        $valid = false;
                        break;
                    }
                }
            }
        }

        if (!$valid) {
            Ret::Fail(403, null, '验证失败，请刷新后重试');
        }
        Ret::Success(0, null, '验证成功');
    }

    private function createStatic(string $type): Captcha
    {
        $math = $type === 'static_math';
        $chinese = $type === 'static_chinese';
        $config = new Config();
        $config->set([
            'length' => $chinese ? 2 : 4,
            'codeSet' => '0123456789QWERTYUIOPASDFGHJKLZXCVBNM',
            'useZh' => $chinese,
            'math' => $math,
            'useImgBg' => false,
            'fontSize' => 25,
            'useCurve' => $chinese,
            'useNoise' => true,
            'fontttf' => '',
            'bg' => [243, 251, 254],
            'imageH' => 0,
            'imageW' => 0,
        ], 'captcha');

        return new Captcha($config, new Session($this->app));
    }

    private function createGif(string $type): GifCaptcha
    {
        $config = [
            'length' => 4,
            'codeSet' => '0123456789QWERTYUIOPASDFGHJKLZXCVBNM',
            'fontSize' => 25,
            'useCurve' => true,
            'useNoise' => true,
            'bg' => [243, 251, 254],
            'renderMode' => 'character',
            'frameDelay' => $type === 'gif_fast' ? 50 : 100,
        ];
        if ($type === 'gif_persistence') {
            $config['renderMode'] = 'persistence';
            $config['columnWidth'] = 1;
            $config['frameDelay'] = 1;
        }

        return new GifCaptcha($config);
    }
}
