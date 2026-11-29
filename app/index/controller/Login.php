<?php

namespace app\index\controller;

use app\index\model\LoginLogModel;
use app\index\model\UserModel;
use app\index\utils\LoginGuard;
use app\index\utils\UserAuth;
use app\v1\captcha\utils\CaptchaStore;
use BaseController\CommonController;
use Input;
use Ret;
use think\facade\View;

class Login extends CommonController
{
    public function index()
    {
        $method = request()->method();
        switch ($method) {
            case 'GET':
                return $this->page();
            case 'POST':
                return $this->doLogin();
        }
        Ret::Fail(405, null, '不支持的请求方法');
    }

    private function page()
    {
        // 该 IP 存在未过期的登录失败记录时，登录页直接要求验证码
        View::assign([
            'title' => '登录',
            'need_captcha' => LoginGuard::needCaptcha(request()->ip()),
        ]);
        return response(View::fetch('login/index'));
    }

    private function doLogin()
    {
        $username = (string)Input::Post('username');
        $password = (string)Input::Post('password');
        $code = Input::Post('code', false);
        $ip = request()->ip();

        if ($username === '' || strlen($username) > 64 || $password === '' || strlen($password) > 256) {
            Ret::Fail(401, ['need_captcha' => true], '用户名或密码错误');
        }

        // 登录失败 ≥1 次的 IP 强制校验验证码；无失败记录时不校验
        $needCaptcha = LoginGuard::needCaptcha($ip);
        if ($needCaptcha) {
            // cookie 中只有验证码 ident，答案 hash 保存在服务端
            $captchaIdent = (string)($_COOKIE['user_captcha'] ?? '');
            if ($captchaIdent === '') {
                LoginLogModel::addLog(0, (string)$username, $ip, 0, '未获取验证码', (string)$password);
                Ret::Fail(400, ['need_captcha' => true], '请先获取验证码');
            }

            // 原子消费：并发请求中只有一个能拿到该验证码，避免同一验证码被验证多次
            $captcha = CaptchaStore::consume($captchaIdent, 'text');
            setcookie('user_captcha', '', time() - 3600, '/');

            if (empty($captcha)) {
                LoginLogModel::addLog(0, (string)$username, $ip, 0, '验证码已失效', (string)$password);
                Ret::Fail(400, ['need_captcha' => true], '验证码已失效，请重新获取');
            }
            if (CaptchaStore::expired($captcha, 300)) {
                LoginLogModel::addLog(0, (string)$username, $ip, 0, '验证码已过期', (string)$password);
                Ret::Fail(400, ['need_captcha' => true], '验证码已过期，请重新获取');
            }
            if (!password_verify(mb_strtolower((string)$code, 'UTF-8'), (string)$captcha['hash'])) {
                $fails = LoginGuard::markFail($ip);
                LoginLogModel::addLog(0, (string)$username, $ip, 0, '验证码错误', (string)$password);
                Ret::Fail(400, ['need_captcha' => $fails >= 1], '验证码错误');
            }
        }

        $model = new UserModel();
        $user = $model->api_find_username($username);

        if ($user->isEmpty()) {
            $fails = LoginGuard::markFail($ip);
            LoginLogModel::addLog(0, (string)$username, $ip, 0, '用户名不存在', (string)$password);
            Ret::Fail(401, ['need_captcha' => $fails >= 1], '用户名或密码错误');
        }

        if ($user['status'] != 1) {
            $fails = LoginGuard::markFail($ip);
            LoginLogModel::addLog(intval($user['id']), (string)$user['username'], $ip, 0, '账号已被禁用', (string)$password);
            Ret::Fail(403, ['need_captcha' => $fails >= 1], '账号已被禁用');
        }

        if (!password_verify($password, $user['password'])) {
            $fails = LoginGuard::markFail($ip);
            LoginLogModel::addLog(intval($user['id']), (string)$user['username'], $ip, 0, '密码错误', (string)$password);
            Ret::Fail(401, ['need_captcha' => $fails >= 1], '用户名或密码错误');
        }

        // 登录成功：清除该 IP 的失败状态，下次登录无需验证码
        LoginGuard::clear($ip);

        $token = UserAuth::generateToken((int)$user['id'], (string)$user['password']);

        $user->save([
            'token' => $token,
            'login_ip' => $ip,
            'login_time' => date('Y-m-d H:i:s'),
        ]);

        // 记录登录日志
        LoginLogModel::addLog(intval($user['id']), strval($user['username']), $ip, 1, '登录成功');

        // HttpOnly 防脚本读取、SameSite=Lax 阻断跨站表单提交（CSRF）
        setcookie('user_token', $token, [
            'expires' => time() + UserAuth::tokenTtl(),
            'path' => '/',
            'secure' => request()->isSsl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        Ret::Success(0, [
            'token' => $token,
            'need_captcha' => false,
            'user' => [
                'id' => $user['id'],
                'username' => $user['username'],
                'nickname' => $user['nickname'],
                'avatar' => $user['avatar'],
            ],
        ], '登录成功');
    }

    public function info()
    {
        $user = UserAuth::getLoginUser();
        if (empty($user)) {
            Ret::Fail(-1, null, '登录失效请重新登录');
        }
        Ret::Success(0, [
            'id' => $user['id'],
            'username' => $user['username'],
            'nickname' => $user['nickname'],
            'avatar' => $user['avatar'],
            'email' => $user['email'],
            'phone' => $user['phone'],
        ]);
    }

    public function logout()
    {
        if (!request()->isPost()) {
            Ret::Fail(405, null, '不支持的请求方法');
        }
        $user = UserAuth::getLoginUser();
        if (!empty($user)) {
            $model = new UserModel();
            $model->api_find_id($user['id'])->save(['token' => '']);
        }
        setcookie('user_token', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => request()->isSsl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        Ret::Success(0, [], '已退出登录');
    }
}
