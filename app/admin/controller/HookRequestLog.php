<?php

namespace app\admin\controller;

use app\admin\model\AdminHookLogModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use BaseController\CommonController;
use Ret;

class HookRequestLog extends CommonController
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
        return $this->page();
    }

    private function page()
    {
        $page = input('get.page', 1, 'intval');
        $limit = input('get.limit', 15, 'intval');
        $tag = input('get.tag', '', 'trim');

        $model = new AdminHookLogModel();
        // 入口请求日志统一以 request:// 前缀写入 url 字段
        $query = $model->where('url', 'like', 'request://%');
        if ($tag !== '') {
            $query->where('tag', 'like', "%{$tag}%");
        }
        $query->order('id', 'desc');
        $list = $query->paginate($limit, false, ['page' => $page]);

        $currentPage = (int)$list->currentPage();
        $total = $list->total();
        $totalPages = max(1, (int)ceil($total / $limit));

        $extraParams = [];
        if ($tag !== '') {
            $extraParams['tag'] = $tag;
        }
        if ($limit != 15) {
            $extraParams['limit'] = $limit;
        }

        $items = [];
        foreach ($list as $item) {
            $remark = (string)($item['remark'] ?? '');
            $method = '-';
            if (preg_match('/^\[请求\]\s+([A-Z]+)\s+/', $remark, $match) === 1) {
                $method = $match[1];
            }

            $path = (string)($item['url'] ?? '');
            if (str_starts_with($path, 'request://')) {
                $path = substr($path, strlen('request://'));
            }

            $reason = (string)($item['recv'] ?? '');
            $items[] = [
                'id' => $item['id'],
                'tag' => $item['tag'] ?: '-',
                'ip' => $item['ip'] ?: '-',
                'method' => $method,
                'path' => $path ?: '-',
                'success' => (int)$item['success'],
                'reason' => $reason ?: '-',
                'reason_short' => mb_strlen($reason) > 60 ? mb_substr($reason, 0, 60) . '...' : ($reason ?: '-'),
                'reason_attr' => htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'),
                'date' => $item['date'],
            ];
        }

        $pagination = Layout::pagination($currentPage, $totalPages, '/admin/hook_request_log', $extraParams, $limit);

        return $this->renderPage('hook_request_log/index', [
            'list' => $items,
            'tag' => $tag,
            'limit' => $limit,
            'limitOptions' => [15, 30, 50, 100],
            'pagination' => $pagination,
        ], 'Hook请求日志', 'hook', 'hook_request_log');
    }
}
