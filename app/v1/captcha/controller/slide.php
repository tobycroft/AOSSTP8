<?php

namespace app\v1\captcha\controller;

use app\v1\captcha\utils\CaptchaStore;
use app\v1\captcha\utils\SlideCaptcha;
use app\v2\project\model\ProjectModel;
use BaseController\CommonController;
use Input;
use Ret;

class slide extends CommonController
{

    protected string $ident;
    public $token;
    public mixed $proc;

    public function initialize()
    {
        parent::initialize();
        set_time_limit(0);
        if (!$this->token) {
            $this->token = Input::Combi('token');
        }
        $this->proc = (new ProjectModel())->api_find_token($this->token);
        if (!$this->proc) {
            Ret::Fail(401, null, '项目不可用');
        }
        $this->ident = (string)Input::Post('ident');
        if ($this->ident === '' || strlen($this->ident) > 64) {
            Ret::Fail(400, null, 'ident 非法');
        }
    }

    public function create()
    {
        $config = [
            'bgWidth' => 300,
            'bgHeight' => 150,
            'blockSize' => 40,
            'radius' => 9,
            'tolerance' => 4,
        ];
        $capt = new SlideCaptcha($config);
        $data = $capt->generate();

        // 覆盖写入，保证同一 ident 只保留最新一条记录
        CaptchaStore::replace($this->ident, 'slide', (string) $capt->x, $capt->hash);

        Ret::Success(0, $data);
    }

    public function check()
    {
        $x = Input::PostInt('x');

        // 原子消费：只有抢到记录的请求才能继续校验，避免并发多次验证
        $capt = CaptchaStore::consume($this->ident, 'slide');
        if (!$capt) {
            Ret::Fail(403, null, '验证码不存在');
        }

        $answer = intval($capt['code']);
        $tolerance = 4;
        if (abs($x - $answer) <= $tolerance) {
            Ret::Success(0, null, '验证成功');
        }
        Ret::Fail(403, null, '验证失败，请重新获取验证码');
    }
}