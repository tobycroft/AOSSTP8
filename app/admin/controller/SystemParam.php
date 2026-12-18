<?php

namespace app\admin\controller;

use app\admin\model\AdminSystemParamModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use app\v3\common\ConfigCache;
use BaseController\CommonController;
use Input;
use Ret;

/**
 * 系统参数管理。
 *
 * system_param 里存的是基础设施参数与密钥，普通管理员不得访问；
 * 密钥类参数不在列表里回显明文，留空表示不修改。
 */
class SystemParam extends CommonController
{
    /** 这些 key 被线上代码直接依赖，只允许改值，不允许删除 */
    private const CORE_KEYS = [
        'attach_domain',
        'attach_auth_key',
        // file 临时地址最长有效期，签发链路直接依赖；删除后回退 config/env，禁止误删。
        'attach_max_ttl',
        'hook_auth_key',
        'hook_github_secret',
    ];

    public function initialize()
    {
        parent::initialize();
        AdminAuth::requireLogin();
        AdminAuth::requireSuper();
    }

    public function index()
    {
        switch (request()->method()) {
            case 'GET':
                return $this->page();
            case 'POST':
                $this->update();
                break;
            case 'PUT':
                $this->create();
                break;
            case 'DELETE':
                $this->delete();
                break;
        }
        Ret::Fail(405, null, '不支持的请求方法');
    }

    private function page()
    {
        $page = input('get.page', 1, 'intval');
        $limit = input('get.limit', 15, 'intval');
        $keyword = input('get.keyword', '', 'trim');

        $model = new AdminSystemParamModel();
        $query = $model->where('key', 'like', '%' . $keyword . '%');
        $list = $query->order('key', 'asc')->paginate($limit, false, ['page' => $page]);

        $currentPage = (int)$list->currentPage();
        $total = $list->total();
        $totalPages = max(1, (int)ceil($total / $limit));

        $extraParams = [];
        if ($keyword !== '') {
            $extraParams['keyword'] = $keyword;
        }
        if ($limit != 15) {
            $extraParams['limit'] = $limit;
        }

        $items = [];
        foreach ($list as $item) {
            $key = (string)($item['key'] ?? '');
            $value = (string)($item['value'] ?? '');
            $sensitive = $this->isSensitive($key);
            $displayValue = $sensitive ? $this->maskValue($value) : $value;
            $items[] = [
                'id' => (int)($item['id'] ?? 0),
                'key' => $key,
                'key_attr' => htmlspecialchars($key, ENT_QUOTES, 'UTF-8'),
                'value' => $displayValue,
                'value_short' => $this->shortValue($displayValue),
                'value_attr' => htmlspecialchars($displayValue, ENT_QUOTES, 'UTF-8'),
                'sensitive' => $sensitive,
                'protected' => in_array($key, self::CORE_KEYS, true),
            ];
        }

        $pagination = Layout::pagination($currentPage, $totalPages, '/admin/system_param', $extraParams, $limit);

        return $this->renderPage('system_param/index', [
            'list' => $items,
            'keyword' => $keyword,
            'limit' => $limit,
            'limitOptions' => [15, 30, 50, 100],
            'pagination' => $pagination,
        ], '系统参数', 'system', 'system_param');
    }

    private function create(): void
    {
        $key = strtolower(trim((string)request()->put('key')));
        $value = (string)request()->put('value');
        $this->validateKey($key);
        $this->validateValue($value);

        $model = new AdminSystemParamModel();
        if (!$model->where('key', $key)->findOrEmpty()->isEmpty()) {
            Ret::Fail(406, null, '参数已存在');
        }
        $model->create(['key' => $key, 'value' => $value]);
        $this->flushConfigCache();
        Ret::Success(0, [], '创建成功');
    }

    private function update(): void
    {
        $key = strtolower(trim((string)Input::Post('key')));
        $value = (string)Input::Post('value');
        $this->validateKey($key);

        $model = new AdminSystemParamModel();
        if ($model->where('key', $key)->findOrEmpty()->isEmpty()) {
            Ret::Fail(404, null, '参数不存在');
        }

        // 密钥类参数留空表示保持原值，不把空串写进去
        if ($value === '' && $this->isSensitive($key)) {
            Ret::Success(0, [], '未修改');
        }
        $this->validateValue($value);

        $model->where('key', $key)->update(['value' => $value]);
        $this->flushConfigCache();
        Ret::Success(0, [], '更新成功');
    }

    private function delete(): void
    {
        $id = (int)request()->delete('id');
        // 保留原样 key 作为兜底：存量参数名可能不符合新增/编辑的命名规则，
        // 删除时必须能按库中真实值删掉，不能再用 validateKey 卡住。
        $key = (string)request()->delete('key');

        $model = new AdminSystemParamModel();
        if ($id > 0) {
            $item = $model->where('id', $id)->findOrEmpty();
            $where = ['id' => $id];
        } elseif ($key !== '') {
            $item = $model->where('key', $key)->findOrEmpty();
            $where = ['key' => $key];
        } else {
            Ret::Fail(400, null, '参数 ID 无效');
            return;
        }

        if ($item->isEmpty()) {
            Ret::Fail(404, null, '参数不存在');
        }
        if (in_array((string)($item['key'] ?? ''), self::CORE_KEYS, true)) {
            Ret::Fail(403, null, '该参数为系统内建项，不能删除');
        }

        $model->where($where)->delete();
        $this->flushConfigCache();
        Ret::Success(0, [], '删除成功');
    }

    private function flushConfigCache(): void
    {
        // 配置缓存刷新失败不应回滚已经成功的数据库写入
        try {
            ConfigCache::flush();
        } catch (\Throwable $e) {
        }
    }

    private function validateKey(string $key): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_]{1,63}$/', $key) !== 1) {
            Ret::Fail(400, null, '参数名只能使用小写字母、数字和下划线，长度 2~64');
        }
    }

    private function validateValue(string $value): void
    {
        if ($value === '' || strlen($value) > 4096) {
            Ret::Fail(400, null, '参数值不能为空且不能超过 4096 字节');
        }
    }

    private function isSensitive(string $key): bool
    {
        return preg_match('/(key|secret|token|password|passwd)/i', $key) === 1;
    }

    private function maskValue(string $value): string
    {
        $length = strlen($value);
        if ($length <= 8) {
            return '******';
        }
        return substr($value, 0, 4) . '****' . substr($value, -4);
    }

    private function shortValue(string $value): string
    {
        if (function_exists('mb_strlen') && mb_strlen($value) > 60) {
            return mb_substr($value, 0, 60) . '...';
        }
        return strlen($value) > 60 ? substr($value, 0, 60) . '...' : $value;
    }
}
