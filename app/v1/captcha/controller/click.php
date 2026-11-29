<?php

namespace app\v1\captcha\controller;

use app\v1\captcha\utils\CaptchaStore;
use app\v1\captcha\utils\ClickCaptcha;
use app\v2\project\model\ProjectModel;
use BaseController\CommonController;
use Input;
use Ret;

class click extends CommonController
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
            'bgHeight' => 200,
            'fontSize' => 28,
            'tolerance' => 30,
        ];
        $capt = new ClickCaptcha($config);
        $data = $capt->generate();

        // 将目标位置 JSON 编码后存入 code 字段；覆盖写入保证同一 ident 只有最新记录
        CaptchaStore::replace($this->ident, 'click', json_encode($capt->targets, JSON_UNESCAPED_UNICODE), $capt->hash);

        Ret::Success(0, $data);
    }

    public function check()
    {
        $clicksRaw = Input::Post('clicks');
        $clicks = json_decode($clicksRaw, true);
        if (!is_array($clicks) || empty($clicks)) {
            Ret::Fail(403, null, '参数错误');
        }

        // 原子消费：只有抢到记录的请求才能继续校验，避免并发多次验证
        $capt = CaptchaStore::consume($this->ident, 'click');
        if (!$capt) {
            Ret::Fail(403, null, '验证码不存在');
        }

        $targets = json_decode($capt['code'], true);
        if (!is_array($targets)) {
            Ret::Fail(403, null, '验证码数据异常');
        }

        $tolerance = 22;
        if (count($clicks) !== count($targets)) {
            Ret::Fail(403, null, '点击数量不正确，请重新获取验证码');
        }

        foreach ($targets as $i => $target) {
            $click = $clicks[$i] ?? null;
            if ($click === null) {
                Ret::Fail(403, null, '验证失败，请重新获取验证码');
            }
            $dx = (int)$click['x'] - (int)$target['x'];
            $dy = (int)$click['y'] - (int)$target['y'];
            $dist = sqrt($dx * $dx + $dy * $dy);
            if ($dist > $tolerance) {
                Ret::Fail(403, null, '验证失败，请重新获取验证码');
            }
        }

        Ret::Success(0, null, '验证成功');
    }
}