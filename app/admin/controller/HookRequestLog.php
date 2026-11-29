<?php

namespace app\admin\controller;

use app\admin\model\AdminHookRequestLogModel;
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

        $model = new AdminHookRequestLogModel();
        $query = $model->where('id', '>', 0);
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
            $reason = (string)($item['reason'] ?? '');
            $success = (int)$item['success'] === 1;
            $items[] = [
                'id' => $item['id'],
                'tag' => $item['tag'] ?: '-',
                'ip' => $item['ip'] ?: '-',
                'method' => $item['method'] ?: '-',
                'path' => $item['path'] ?: '-',
                'success' => $success ? 1 : 0,
                'status_text' => $success ? '成功' : (str_contains($reason, '鉴权失败') ? '鉴权失败' : '失败'),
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
