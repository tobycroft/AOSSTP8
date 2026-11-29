<?php

namespace app\admin\controller;

use app\admin\model\AdminPortalUserModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use BaseController\CommonController;
use Ret;

class PortalUser extends CommonController
{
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

        $page = input('get.page', 1, 'intval');
        $limit = 15;
        $search = input('get.search', '', 'trim');
        $status = input('get.status', 'all', 'trim');
        if (!in_array($status, ['all', 'enabled', 'disabled'], true)) {
            $status = 'all';
        }

        $query = AdminPortalUserModel::where('id', '>', 0);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                    ->whereOr('nickname', 'like', "%{$search}%")
                    ->whereOr('email', 'like', "%{$search}%")
                    ->whereOr('phone', 'like', "%{$search}%");
            });
        }
        if ($status === 'enabled') {
            $query->where('status', '=', 1);
        } elseif ($status === 'disabled') {
            $query->where(function ($q) {
                $q->whereNull('status')->whereOr('status', '<>', 1);
            });
        }
        $query->order('id', 'desc');
        $list = $query->paginate($limit, false, ['page' => $page]);

        $items = [];
        foreach ($list as $item) {
            $row = $item->getData();
            $items[] = [
                'id' => $row['id'],
                'username' => $row['username'] ?? '',
                'nickname' => $row['nickname'] ?? '',
                'email' => $row['email'] ?? '',
                'phone' => $row['phone'] ?? '',
                'status' => (int)($row['status'] ?? 0),
                'login_ip' => $row['login_ip'] ?? '',
                'login_time' => $row['login_time'] ?? '',
                'date' => $row['date'] ?? '',
            ];
        }

        $extraParams = [];
        if ($search !== '') {
            $extraParams['search'] = $search;
        }
        if ($status !== 'all') {
            $extraParams['status'] = $status;
        }

        $pagination = Layout::pagination(
            (int)$list->currentPage(),
            max(1, (int)ceil($list->total() / $limit)),
            '/admin/portal_user',
            $extraParams,
            $limit
        );

        return $this->renderPage('portal_user/index', [
            'list' => $items,
            'search' => $search,
            'status' => $status,
            'stats' => $this->stats(),
            'pagination' => $pagination,
        ], '门户用户列表', 'user', 'portal_user');
    }

    private function stats(): array
    {
        $today = date('Y-m-d 00:00:00');
        return [
            'total' => intval(AdminPortalUserModel::where('id', '>', 0)->count()),
            'enabled' => intval(AdminPortalUserModel::where('status', '=', 1)->count()),
            'disabled' => intval(AdminPortalUserModel::where(function ($q) {
                $q->whereNull('status')->whereOr('status', '<>', 1);
            })->count()),
            'today' => intval(AdminPortalUserModel::where('date', '>=', $today)->count()),
        ];
    }
}
