<?php

namespace app\admin\controller;

use app\admin\model\AdminUserModel;
use app\admin\model\AdminRoleUserModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use BaseController\CommonController;
use Input;
use Ret;

class User extends CommonController
{
    public function initialize()
    {
        parent::initialize();
        AdminAuth::requireLogin();
    }

    public function index()
    {
        $method = request()->method();
        switch ($method) {
            case 'GET':
                return $this->page();
            case 'POST':
                return $this->update();
            case 'PUT':
                return $this->create();
            case 'DELETE':
                return $this->delete();
        }
        Ret::Fail(405, null, '不支持的请求方法');
    }

    private function page()
    {
        $page = input('get.page', 1, 'intval');
        $limit = 15;

        $model = new AdminUserModel();
        $list = $model->api_list($page, $limit);

        $currentPage = (int)$list->currentPage();
        $total = $list->total();
        $totalPages = max(1, (int)ceil($total / $limit));

        $items = [];
        foreach ($list as $item) {
            $items[] = [
                'id' => $item['id'],
                'username' => $item['username'],
                'nickname' => $item['nickname'],
                'email' => $item['email'],
                'phone' => $item['phone'],
                'login_time' => $item['login_time'],
                'status' => $item['status'],
                'is_super' => $item['is_super'],
            ];
        }

        $pagination = Layout::pagination($currentPage, $totalPages, '/admin/user');

        return $this->renderPage('user/index', [
            'list' => $items,
            'pagination' => $pagination,
        ], '用户管理', 'admin', 'user');
    }

    private function create()
    {
        // 建号属于提权入口：仅超管可操作，否则任意登录用户都能造一个自己的后台账号
        AdminAuth::requireSuper();

        $username = request()->put('username');
        $password = request()->put('password');
        $nickname = request()->put('nickname', '') ?: $username;
        $email = request()->put('email', '');
        $phone = request()->put('phone', '');
        $status = intval(request()->put('status', '1')) ?: 1;

        if (empty($username)) {
            Ret::Fail(400, null, '用户名不能为空');
        }
        if (strlen((string)$password) < 10 || strlen((string)$password) > 256) {
            Ret::Fail(400, null, '密码长度需为 10~256 个字符');
        }

        $model = new AdminUserModel();
        $exist = $model->api_find_username($username);
        if (!$exist->isEmpty()) {
            Ret::Fail(406, null, '用户名已存在');
        }

        $user = AdminUserModel::create([
            'username' => $username,
            'password' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]),
            'nickname' => $nickname,
            'email' => $email,
            'phone' => $phone,
            'status' => $status,
        ]);

        Ret::Success(0, ['id' => $user['id']], '创建成功');
    }

    private function update()
    {
        // 改密/改状态属于提权入口：仅超管可操作。
        // 修复前任何登录用户 POST id=1&password=xxx 即可直接接管超级管理员。
        AdminAuth::requireSuper();

        $id = Input::PostInt('id');
        $model = new AdminUserModel();
        $user = $model->api_find_id($id);

        if ($user->isEmpty()) {
            Ret::Fail(404, null, '用户不存在');
        }

        $data = [];
        if (request()->has('username', 'post')) {
            $data['username'] = Input::Post('username');
        }
        if (request()->has('nickname', 'post')) {
            $data['nickname'] = Input::Post('nickname');
        }
        if (request()->has('email', 'post')) {
            $data['email'] = Input::Post('email', false);
        }
        if (request()->has('phone', 'post')) {
            $data['phone'] = Input::Post('phone', false);
        }
        if (request()->has('status', 'post')) {
            $data['status'] = Input::PostInt('status');
        }
        if (request()->has('password', 'post')) {
            $newPassword = (string)Input::Post('password');
            if (strlen($newPassword) < 10 || strlen($newPassword) > 256) {
                Ret::Fail(400, null, '密码长度需为 10~256 个字符');
            }
            $data['password'] = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 10]);
            // 改密即踢下线：旧 token 的签名基于旧密码，同时清掉库里的唯一 token
            $data['token'] = '';
        }

        // 不允许停用最后一个启用中的超管，否则后台再没人能管
        if (isset($data['status']) && (int)$data['status'] !== 1
            && (int)$user['is_super'] === 1
            && AdminAuth::countActiveSuper() <= 1) {
            Ret::Fail(403, null, '不能停用最后一个超级管理员');
        }

        $user->save($data);
        Ret::Success(0, [], '更新成功');
    }

    private function delete()
    {
        $id = intval(request()->delete('id'));
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $current = AdminAuth::requireSuper();
        if ($current['id'] == $id) {
            Ret::Fail(403, null, '不能删除自己');
        }

        $model = new AdminUserModel();
        $user = $model->api_find_id($id);

        if ($user->isEmpty()) {
            Ret::Fail(404, null, '用户不存在');
        }

        if ((int)$user['is_super'] === 1 && AdminAuth::countActiveSuper() <= 1) {
            Ret::Fail(403, null, '不能删除最后一个超级管理员');
        }

        $user->delete();
        (new AdminRoleUserModel())->api_delete_by_user($id);

        Ret::Success(0, [], '删除成功');
    }
}