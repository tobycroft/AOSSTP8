<?php

namespace app\index\controller;

use app\index\model\InviteCodeModel;
use app\index\model\LoginLogModel;
use app\index\model\UserModel;
use app\index\utils\UserAuth;
use BaseController\CommonController;
use Input;
use Ret;
use think\facade\View;

class Register extends CommonController
{
    /** 注册页默认邀请码 */
    const DEFAULT_INVITE_CODE = 'tuuz';

    /** 邀请码不足时的联系方式 */
    const CONTACT_URL = 'https://t.me/gvnull';

    public function index()
    {
        $method = request()->method();
        switch ($method) {
            case 'GET':
                return $this->page();
            case 'POST':
                return $this->doRegister();
        }
        Ret::Fail(405, null, '不支持的请求方法');
    }

    private function page()
    {
        View::assign([
            'title' => '注册',
            'invite_code' => self::DEFAULT_INVITE_CODE,
        ]);
        return response(View::fetch('register/index'));
    }

    private function doRegister()
    {
        $username = Input::Post('username', false, true);
        $password = Input::Post('password');
        $nickname = Input::Post('nickname', false, true);
        $code = Input::Post('code');
        $invite_code = Input::Post('invite_code', false, true);

        if (empty($username) || strlen($username) < 2) {
            Ret::Fail(400, null, '用户名至少2个字符');
        }
        if (strlen($password) < 6) {
            Ret::Fail(400, null, '密码至少6位');
        }
        if (empty($invite_code)) {
            Ret::Fail(400, null, '请输入邀请码，若没有可用邀请码可询问站长是否还有：' . self::CONTACT_URL);
        }

        // 验证验证码（从 cookie 读取 hash）
        $captchaHash = $_COOKIE['user_captcha'] ?? null;
        if (empty($captchaHash)) {
            Ret::Fail(400, null, '请先获取验证码');
        }
        $code = mb_strtolower($code, 'UTF-8');
        if (!password_verify($code, $captchaHash)) {
            setcookie('user_captcha', '', time() - 3600, '/');
            Ret::Fail(400, null, '验证码错误');
        }
        setcookie('user_captcha', '', time() - 3600, '/');

        $model = new UserModel();
        $user = $model->api_find_username($username);
        if (!$user->isEmpty()) {
            Ret::Fail(406, null, '用户名已存在');
        }

        // 原子扣减邀请码可用次数（防并发超用）
        $inviteModel = new InviteCodeModel();
        $claimed = $inviteModel->where('code', '=', $invite_code)
            ->where('status', '=', 1)
            ->whereColumn('used_count', '<', 'max_uses')
            ->update([
                'used_count' => ['INC', 1],
                'used_time' => date('Y-m-d H:i:s'),
            ]);
        if (empty($claimed)) {
            Ret::Fail(400, null, '邀请码无效、已禁用或可用次数已用完，若邀请码不足可询问站长是否还有：' . self::CONTACT_URL);
        }

        $token = UserAuth::generateToken();
        $ip = request()->ip();

        $model->save([
            'username' => $username,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'nickname' => empty($nickname) ? $username : $nickname,
            'token' => $token,
            'login_ip' => $ip,
            'login_time' => date('Y-m-d H:i:s'),
        ]);

        // 回填邀请码使用者
        $inviteModel->where('code', '=', $invite_code)->update([
            'used_by' => $model->id,
        ]);

        // 记录登录日志（注册即首次登录）
        LoginLogModel::addLog(intval($model->id), $username, $ip, 1, '注册并登录');

        // HttpOnly 防脚本读取、SameSite=Lax 阻断跨站表单提交（CSRF）
        setcookie('user_token', $token, [
            'expires' => time() + 86400,
            'path' => '/',
            'secure' => request()->isSsl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        Ret::Success(0, [
            'token' => $token,
            'user' => [
                'username' => $username,
                'nickname' => empty($nickname) ? $username : $nickname,
            ],
        ], '注册成功');
    }
}
