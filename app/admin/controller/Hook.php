<?php

namespace app\admin\controller;

use app\admin\model\AdminHookModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use BaseController\CommonController;
use Input;
use Ret;

class Hook extends CommonController
{
    public function initialize()
    {
        parent::initialize();
        AdminAuth::requireSuper();
    }

    public function index()
    {
        $method = request()->method();
        switch ($method) {
            case 'GET':
                return $this->page();
            case 'POST':
                if (request()->post('batch_delete')) {
                    return $this->batchDelete();
                }
                if (request()->post('copy')) {
                    return $this->copy();
                }
                return $this->update();
            case 'PUT':
                return $this->create();
            case 'DELETE':
                return $this->delete();
        }
        Ret::Fail(405, null, '不支持的请求方法');
    }

    /**
     * 新增 Hook（PUT 载荷）
     */
    private function create()
    {
        $data = $this->readPutPayload();
        if (!empty($data['errors'])) {
            Ret::Fail(400, null, $data['errors'][0]);
        }

        AdminHookModel::create($data['row']);
        Ret::Success(0, [], '创建成功');
    }

    /**
     * 读取并校验 Hook 表单字段（PUT）
     * @return array{row: array, errors: string[]}
     */
    private function readPutPayload(): array
    {
        $read = function (string $name, $default = null) {
            return request()->put($name, $default);
        };

        $errors = [];
        $tag = strval($read('tag', ''));
        if (empty($tag)) {
            $errors[] = 'Tag 不能为空';
        }

        $mode = strval($read('mode', 'aapanel'));
        if (!in_array($mode, ['direct', 'aapanel'])) {
            $errors[] = '模式无效';
        }

        $row = [
            'tag' => $tag,
            'branch' => strval($read('branch', 'master')) ?: 'master',
            'remark' => strval($read('remark', '')),
            'mode' => $mode,
            'method' => 'http',
            'domain' => '',
            'key' => '',
            'param' => '',
            'full_url' => '',
            'tls_verify' => intval($read('tls_verify', 1)),
            'status' => intval($read('status', 1)),
        ];

        if ($mode == 'direct') {
            $full_url = strval($read('full_url', ''));
            if (empty($full_url)) {
                $errors[] = '完整 URL 不能为空';
            }
            $row['full_url'] = $full_url;
        } else {
            $method = strval($read('method', 'http'));
            if (!in_array($method, ['http', 'https', 'ssh'])) {
                $errors[] = '请求方法无效';
            }
            $domain = strval($read('domain', ''));
            if (empty($domain)) {
                $errors[] = '面板域名不能为空';
            }
            $key = strval($read('key', ''));
            if (empty($key)) {
                $errors[] = '面板密钥不能为空';
            }
            $row['method'] = $method;
            $row['domain'] = $domain;
            $row['key'] = $key;
            $row['param'] = strval($read('param', ''));
        }

        return ['row' => $row, 'errors' => $errors];
    }

    private function page()
    {
        $page = input('get.page', 1, 'intval');
        $limit = input('get.limit', 15, 'intval');
        $tag = input('get.tag', '', 'trim');

        $model = new AdminHookModel();
        $query = $model->where('id', '>', 0);
        if (!empty($tag)) {
            $query->where('tag', 'like', "%{$tag}%");
        }
        $query->order('id', 'desc');
        $list = $query->paginate($limit, false, ['page' => $page]);

        $currentPage = (int)$list->currentPage();
        $total = $list->total();
        $totalPages = max(1, (int)ceil($total / $limit));

        $extraParams = [];
        if (!empty($tag)) {
            $extraParams['tag'] = $tag;
        }
        if ($limit != 15) {
            $extraParams['limit'] = $limit;
        }

        $limitOptions = [15, 30, 50, 100];

        $items = [];
        foreach ($list as $item) {
            $items[] = [
                'id' => $item['id'],
                'tag' => $item['tag'],
                'branch' => $item['branch'] ?: 'master',
                'branch_text' => $item['branch'] ?: 'master',
                'remark' => $item['remark'] ?? '',
                'remark_short' => mb_strlen($item['remark'] ?? '') > 20 ? mb_substr($item['remark'], 0, 20) . '...' : ($item['remark'] ?: '-'),
                'mode' => $item['mode'] ?? '',
                'mode_text' => $item['mode'] ?? '-',
                'method' => $item['method'] ?? '',
                'method_text' => $item['method'] ?? '-',
                'domain' => $item['domain'],
                'date' => $item['date'],
                'key' => $item['key'],
                'param' => $item['param'],
                'full_url' => $item['full_url'],
                'tls_verify' => (int)($item['tls_verify'] ?? 1),
                'status' => $item['status'],
            ];
        }

        $pagination = Layout::pagination($currentPage, $totalPages, '/admin/hook', $extraParams, $limit);

        return $this->renderPage('hook/index', [
            'list' => $items,
            'tag' => $tag,
            'limit' => $limit,
            'limitOptions' => $limitOptions,
            'pagination' => $pagination,
        ], 'Hook管理', 'hook', 'hook');
    }

    private function update()
    {
        $id = Input::PostInt('id');
        $model = new AdminHookModel();
        $item = $model->findOrEmpty($id);

        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Hook不存在');
        }

        $data = [];
        if (request()->has('tag', 'post')) {
            $data['tag'] = Input::Post('tag');
        }
        if (request()->has('branch', 'post')) {
            $data['branch'] = Input::Post('branch');
        }
        if (request()->has('remark', 'post')) {
            $data['remark'] = Input::Post('remark', false);
        }
        if (request()->has('mode', 'post')) {
            $data['mode'] = Input::Post('mode');
        }
        if (request()->has('method', 'post')) {
            $data['method'] = Input::Post('method');
        }
        if (request()->has('domain', 'post')) {
            $data['domain'] = Input::Post('domain');
        }
        if (request()->has('key', 'post')) {
            $data['key'] = Input::Post('key', false);
        }
        if (request()->has('param', 'post')) {
            $data['param'] = Input::Post('param', false);
        }
        if (request()->has('full_url', 'post')) {
            $data['full_url'] = Input::Post('full_url', false);
        }
        if (request()->has('tls_verify', 'post')) {
            $data['tls_verify'] = Input::PostInt('tls_verify');
        }
        if (request()->has('status', 'post')) {
            $data['status'] = Input::PostInt('status');
        }

        $item->save($data);
        Ret::Success(0, [], '更新成功');
    }

    /**
     * 复制一条 Hook 为新记录（remark 追加"副本"标记）
     */
    private function copy()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $model = new AdminHookModel();
        $item = $model->findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Hook不存在');
        }

        $row = $item->toArray();
        unset($row['id'], $row['date'], $row['change_date']);
        $row['remark'] = $row['remark'] . '-副本';
        AdminHookModel::create($row);
        Ret::Success(0, [], '复制成功');
    }

    private function delete()
    {
        $id = intval(request()->delete('id'));
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $model = new AdminHookModel();
        $item = $model->findOrEmpty($id);

        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Hook不存在');
        }

        $item->delete();
        Ret::Success(0, [], '删除成功');
    }

    private function batchDelete()
    {
        $ids = Input::Post('ids', '');
        if (empty($ids)) {
            Ret::Fail(400, null, '未选择任何Hook');
        }

        $idArr = array_filter(array_map('intval', explode(',', $ids)));
        if (empty($idArr)) {
            Ret::Fail(400, null, '无效的ID');
        }

        $model = new AdminHookModel();
        $model->whereIn('id', $idArr)->delete();
        Ret::Success(0, [], '批量删除成功，共删除' . count($idArr) . '条');
    }
}