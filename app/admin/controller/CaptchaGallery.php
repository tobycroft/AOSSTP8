<?php

namespace app\admin\controller;

use app\admin\model\AdminCaptchaModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use BaseController\CommonController;
use Ret;

class CaptchaGallery extends CommonController
{
    private const TYPES = [
        'math' => '图形 / 算术',
        'slide' => '滑块',
        'click' => '点选',
        'text' => '门户 / 后台',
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

        $page = max(1, input('get.page', 1, 'intval'));
        $limit = 15;
        $search = trim(input('get.search', '', 'trim'));
        $type = trim(input('get.type', 'all', 'trim'));
        $status = trim(input('get.status', 'all', 'trim'));
        if (!isset(self::TYPES[$type])) {
            $type = 'all';
        }
        if (!in_array($status, ['all', 'active', 'expired'], true)) {
            $status = 'all';
        }

        $query = AdminCaptchaModel::where('id', '>', 0);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('ident', 'like', "%{$search}%")
                    ->whereOr('code', 'like', "%{$search}%");
            });
        }
        if ($type !== 'all') {
            $query->where('type', '=', $type);
        }
        $this->applyStatus($query, $status);

        $list = $query->order('id', 'desc')->paginate($limit, false, ['page' => $page]);
        $items = [];
        foreach ($list as $item) {
            $row = $item->getData();
            $created = strtotime((string)($row['date'] ?? ''));
            $ttl = ($row['type'] ?? '') === 'text' ? 300 : 1800;
            $items[] = [
                'id' => $row['id'],
                'ident' => $row['ident'] ?? '',
                'type' => $row['type'] ?? '',
                'type_label' => self::TYPES[$row['type']] ?? $row['type'],
                'answer' => (string)($row['code'] ?? ''),
                'active' => $created !== false && $created + $ttl >= time(),
                'ttl' => $ttl,
                'error_count' => (int)($row['error_count'] ?? 0),
                'change_date' => $row['change_date'] ?? '',
                'date' => $row['date'] ?? '',
            ];
        }

        $extraParams = [];
        if ($search !== '') {
            $extraParams['search'] = $search;
        }
        if ($type !== 'all') {
            $extraParams['type'] = $type;
        }
        if ($status !== 'all') {
            $extraParams['status'] = $status;
        }

        $pagination = Layout::pagination(
            (int)$list->currentPage(),
            max(1, (int)ceil($list->total() / $limit)),
            '/admin/captcha_gallery',
            $extraParams,
            $limit
        );

        return $this->renderPage('captcha_gallery/index', [
            'list' => $items,
            'search' => $search,
            'type' => $type,
            'status' => $status,
            'types' => self::TYPES,
            'stats' => $this->stats(),
            'pagination' => $pagination,
        ], '验证码展示', 'captcha', 'captcha_gallery');
    }

    private function applyStatus($query, string $status): void
    {
        if ($status === 'all') {
            return;
        }

        $operator = $status === 'active' ? '>=' : '<';
        $textDate = date('Y-m-d H:i:s', time() - 300);
        $openDate = date('Y-m-d H:i:s', time() - 1800);
        $query->where(function ($q) use ($operator, $textDate, $openDate) {
            $q->where('type', '=', 'text')->where('date', $operator, $textDate)
                ->whereOr(function ($sub) use ($operator, $openDate) {
                    $sub->where('type', '<>', 'text')->where('date', $operator, $openDate);
                });
        });
    }

    private function stats(): array
    {
        $today = date('Y-m-d 00:00:00');
        $activeQuery = AdminCaptchaModel::where('id', '>', 0);
        $this->applyStatus($activeQuery, 'active');
        $expiredQuery = AdminCaptchaModel::where('id', '>', 0);
        $this->applyStatus($expiredQuery, 'expired');

        return [
            'total' => intval(AdminCaptchaModel::where('id', '>', 0)->count()),
            'active' => intval($activeQuery->count()),
            'expired' => intval($expiredQuery->count()),
            'today' => intval(AdminCaptchaModel::where('date', '>=', $today)->count()),
        ];
    }
}
