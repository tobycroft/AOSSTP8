<?php

namespace app\admin\controller;

use app\admin\model\AdminV3ProjectModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use app\v3\common\ConfigCache;
use app\v3\file\service\UploadTokenService;
use Aoss\Envelope;
use BaseController\CommonController;
use Input;
use Ret;
use think\facade\Db;

/**
 * 项目管理 v3：ao_v3_project 后台维护
 *
 * v3 项目为应用无关的通用凭证（secret + 信封鉴权），
 * 一个项目可使用 v3 下所有应用。应用配置各自独立维护：
 *   - AI key 使用权（agnes 授权）、对外模型名 →「AI 管理 → AI 授权」；
 *   - 文件上传的存储（Bucket）→「存储管理 V3」；项目与 Bucket 的多对关联及可选默认 Bucket →「存储项目」。
 *
 * 上传凭证配置放在项目行（签名与验签本就要读整行，零新增查表）：
 *   - upload_ttl  ：上传 key 有效期（秒），后台可改；
 *   - upload_salt ：上传签名盐值，轮换即可在不改 secret 的前提下让该项目
 *                   所有未过期上传 key 立即失效。
 */
class V3Project extends CommonController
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
        $search = input('get.search', '');

        $model = new AdminV3ProjectModel();
        $query = $model->order('id', 'desc');
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                // 名称模糊匹配；若输入恰为 64 位十六进制，则视为按 secret 精确定位
                $q->where('name', 'like', '%' . $search . '%');
                if (preg_match('/^[0-9a-fA-F]{64}$/', $search) === 1) {
                    $q->whereOr('secret', '=', strtolower($search));
                }
            });
        }
        $list = $query->paginate($limit, false, ['page' => $page])->toArray();

        $items = [];
        foreach ($list['data'] as $item) {
            $items[] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'secret' => $item['secret'],
                'secret_mask' => $this->maskSecret((string)$item['secret']),
                'secret_strong' => Envelope::isStrongSecret((string)$item['secret']),
                'kid' => Envelope::kid((string)$item['secret']),
                'rate_limit' => (int)($item['rate_limit'] ?? 0),
                'upload_ttl' => UploadTokenService::normalizeTtl($item['upload_ttl'] ?? null),
                'upload_salt' => (string)($item['upload_salt'] ?? ''),
                'upload_salt_mask' => $this->maskSalt((string)($item['upload_salt'] ?? '')),
                'status' => $item['status'],
            ];
        }

        $pagination = Layout::pagination((int)$list['current_page'], max(1, (int)ceil($list['total'] / $limit)), '/admin/v3_project', ['search' => $search], $limit);

        return $this->renderPage('v3_project/index', [
            'list' => $items,
            'search' => $search,
            'pagination' => $pagination,
        ], '项目管理 v3', 'v3', 'v3_project');
    }

    /**
     * 凭证掩码，仅用于列表展示，避免整串 secret 平铺在页面上
     */
    private function maskSecret(string $secret): string
    {
        if ($secret === '') {
            return '-';
        }
        if (mb_strlen($secret) <= 12) {
            return $secret . '（熵不足）';
        }
        return mb_substr($secret, 0, 6) . '····' . mb_substr($secret, -4);
    }

    /** 上传盐值掩码：仅展示前 4 位，避免把参与签名的盐值平铺在页面上 */
    private function maskSalt(string $salt): string
    {
        if ($salt === '') {
            return '未设置';
        }
        return mb_substr($salt, 0, 4) . '····';
    }

    private function create()
    {
        $name = trim((string)Input::Put('name'));
        if ($name === '') {
            Ret::Fail(400, null, '项目名称不能为空');
        }
        // 项目名称即 V3 附件的 token，必须唯一，避免不同项目的文件混在同一个分组
        if (Db::name('ao_v3_project')->where('name', $name)->count() > 0) {
            Ret::Fail(400, null, '项目名称已存在');
        }

        // 凭证由服务端签发，不接受人工输入：secret 的熵直接决定信封机密性上限
        $secret = Envelope::randomSecret();

        $data = [
            'name' => $name,
            'secret' => $secret,
            'rate_limit' => Input::PutInt('rate_limit', 0),
            'upload_ttl' => UploadTokenService::normalizeTtl(Input::Put('upload_ttl', false)),
            'upload_salt' => UploadTokenService::randomSalt(),
            'status' => Input::PutInt('status', 1),
        ];

        AdminV3ProjectModel::create($data);
        ConfigCache::flush();
        Ret::Success(0, [
            'secret' => $secret,
            'kid' => Envelope::kid($secret),
        ], '创建成功，secret 仅此处展示一次，请立即交付调用方');
    }

    /**
     * 重置凭证
     * 旧 secret 与旧 kid 立即失效，调用方需同步更换，否则 v3 接口一律 401。
     */
    public function resetSecret()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $item = AdminV3ProjectModel::findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, '项目不存在');
        }

        $secret = Envelope::randomSecret();
        $item->save(['secret' => $secret]);
        // 旧 kid 的鉴权缓存必须立即失效
        ConfigCache::flush();

        Ret::Success(0, [
            'secret' => $secret,
            'kid' => Envelope::kid($secret),
        ], 'Secret 已重置，旧凭证与旧 kid 立即失效');
    }

    /**
     * 轮换上传签名盐值
     *
     * 只影响 v3 文件上传的 key：该项目所有已签发但未过期的上传 key 立即失效，
     * secret / kid 与 SDK 信封鉴权完全不变，调用方无需任何改动。
     */
    public function rotateUploadSalt()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $item = AdminV3ProjectModel::findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, '项目不存在');
        }

        $salt = UploadTokenService::randomSalt();
        $item->save(['upload_salt' => $salt]);
        // 项目整行缓存需立即刷新，否则验签仍拿旧 salt
        ConfigCache::flush();

        Ret::Success(0, ['upload_salt_mask' => $this->maskSalt($salt)], '上传盐值已轮换，该项目所有未过期的上传 key 立即失效');
    }

    private function update()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $model = new AdminV3ProjectModel();
        $item = $model->findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, '项目不存在');
        }

        $oldName = (string)$item['name'];
        $data = [];
        if (request()->has('name', 'post')) {
            $name = trim((string)Input::Post('name'));
            if ($name === '') {
                Ret::Fail(400, null, '项目名称不能为空');
            }
            if ($name !== $oldName
                && Db::name('ao_v3_project')->where('name', $name)->where('id', '<>', $id)->count() > 0) {
                Ret::Fail(400, null, '项目名称已存在');
            }
            $data['name'] = $name;
        }
        if (request()->has('rate_limit', 'post')) {
            $data['rate_limit'] = Input::PostInt('rate_limit', 0);
        }
        if (request()->has('upload_ttl', 'post')) {
            $data['upload_ttl'] = UploadTokenService::normalizeTtl(Input::Post('upload_ttl', false));
        }
        if (request()->has('status', 'post')) $data['status'] = Input::PostInt('status');

        $item->save($data);

        // 项目改名后同步 V3 附件 token（token 即项目名称），否则历史附件会变成“无主”
        if (isset($data['name']) && $data['name'] !== $oldName) {
            Db::name('ao_attachment')
                ->where('token', $oldName)
                ->where('tag', 'v3')
                ->update(['token' => $data['name']]);
        }

        ConfigCache::flush();
        Ret::Success(0, ['kid' => Envelope::kid((string)$item['secret'])], '更新成功');
    }

    private function delete()
    {
        $id = intval(request()->delete('id'));
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $model = new AdminV3ProjectModel();
        $item = $model->findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, '项目不存在');
        }

        $item->delete();
        ConfigCache::flush();
        Ret::Success(0, [], '删除成功');
    }
}
