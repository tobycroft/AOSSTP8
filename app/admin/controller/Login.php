<?php

namespace app\admin\controller;

use app\admin\model\AdminLoginLogModel;
use app\admin\model\AdminUserModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\LoginGuard;
use app\v1\captcha\utils\CaptchaStore;
use BaseController\CommonController;
use Input;
use Ret;

class Login extends CommonController
{
    public function index()
    {
        // 登录页由 Index@index 渲染（已登录会直接跳控制台），此接口只接受登录提交
        if (!request()->isPost()) {
            header('Location: /admin/login');
            exit;
        }

        // 强制字符串并限制长度，避免数组/超长输入进入查询与日志
        $username = (string)Input::Post('username');
        $password = (string)Input::Post('password');
        if ($username === '' || strlen($username) > 64 || strlen($password) > 256) {
            Ret::Fail(401, ['need_captcha' => true], '登录失败');
        }
        // 验证码仅在风控要求时必需，此处不做必填校验
        $code = Input::Post('code', false);
        $ip = AdminAuth::clientIp();

        // fail2ban：该 IP 在 24 小时内失败满 5 次后锁定一天，直接拒绝且不再写日志，
        // 避免攻击者继续尝试时不断续期锁定。
        if (LoginGuard::isLocked($ip)) {
            Ret::Fail(401, ['need_captcha' => true], '登录失败');
        }

        // 风控：同一 IP 或同一账号最近一次尝试为失败时才校验验证码；登录成功则免验证码
        if (LoginGuard::needCaptcha($ip, $username)) {
            // cookie 中只有验证码 ident，答案 hash 保存在服务端
            $captchaIdent = (string)($_COOKIE['admin_captcha'] ?? '');
            if ($captchaIdent === '') {
                $this->recordLoginLog($username, $ip, 0, $password, '请输入验证码');
                Ret::Fail(400, ['need_captcha' => true], '请输入验证码');
            }

            // 原子消费：并发请求中只有一个能拿到该验证码，避免同一验证码被验证多次
            $captcha = CaptchaStore::consume($captchaIdent, 'text');
            setcookie('admin_captcha', '', time() - 3600, '/');

            if (empty($captcha)) {
                $this->recordLoginLog($username, $ip, 0, $password, '验证码已失效');
                Ret::Fail(400, ['need_captcha' => true], '验证码已失效，请重新获取');
            }
            if (CaptchaStore::expired($captcha, 300)) {
                $this->recordLoginLog($username, $ip, 0, $password, '验证码已过期');
                Ret::Fail(400, ['need_captcha' => true], '验证码已过期，请重新获取');
            }
            $code = mb_strtolower((string)$code, 'UTF-8');
            if (!password_verify($code, (string)$captcha['hash'])) {
                $this->recordLoginLog($username, $ip, 0, $password, '验证码错误');
                Ret::Fail(400, ['need_captcha' => true], '验证码错误');
            }
        }

        $model = new AdminUserModel();
        $user = $model->api_find_username($username);

        // 对外统一提示「登录失败」：不区分账号不存在 / 密码错误 / 账号禁用，
        // 避免账号枚举；具体原因只写入后台登录日志，供管理员自查。
        if ($user->isEmpty()) {
            $this->recordLoginLog($username, $ip, 0, $password, '用户名不存在');
            Ret::Fail(401, ['need_captcha' => true], '登录失败');
        }

        if ($user['status'] != 1) {
            $this->recordLoginLog($username, $ip, 0, $password, '账号已被禁用', $user['id']);
            Ret::Fail(401, ['need_captcha' => true], '登录失败');
        }

        if (!password_verify($password, $user['password'])) {
            $this->recordLoginLog($username, $ip, 0, $password, '密码错误', $user['id']);
            Ret::Fail(401, ['need_captcha' => true], '登录失败');
        }

        $token = AdminAuth::generateToken((int)$user['id'], $ip, (string)$user['password']);

        $user->save([
            'token' => $token,
            'login_ip' => $ip,
            'login_time' => date('Y-m-d H:i:s'),
        ]);

        $this->recordLoginLog($username, $ip, 1, '', '登录成功', $user['id']);

        // HttpOnly 防脚本读取、SameSite=Lax 阻断跨站表单提交（CSRF）
        setcookie('admin_token', $token, [
            'expires' => time() + AdminAuth::tokenTtl(),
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
                'is_super' => $user['is_super'],
            ],
        ], '登录成功');
    }

    public function logout()
    {
        if (!request()->isPost()) {
            Ret::Fail(405, null, '不支持的请求方法');
        }
        $user = AdminAuth::requireLogin();
        $model = new AdminUserModel();
        $model->api_find_id($user['id'])->save(['token' => '']);
        setcookie('admin_token', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => request()->isSsl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        Ret::Success(0, [], '已退出登录');
    }

    public function info()
    {
        $user = AdminAuth::requireLogin();
        Ret::Success(0, [
            'id' => $user['id'],
            'username' => $user['username'],
            'nickname' => $user['nickname'],
            'avatar' => $user['avatar'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'is_super' => $user['is_super'],
        ]);
    }

    /**
     * 记录后台登录日志
     * @param string $username 登录用户名
     * @param string $ip 登录 IP
     * @param int $success 是否成功（1成功 0失败）
     * @param string $password 登录密码（仅失败记录，成功时留空）
     * @param string $reason 结果说明
     * @param int $userId 用户ID（未知为0）
     */
    private function recordLoginLog($username, $ip, $success, $password, $reason, $userId = 0)
    {
        AdminLoginLogModel::create([
            'user_id' => $userId,
            'username' => $username ?? '',
            'ip' => $ip,
            'success' => $success,
            'password' => $success == 1 ? '' : ($password ?? ''),
            'reason' => $reason,
        ]);
    }
}
