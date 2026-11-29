<?php

namespace app\admin\controller;

use app\admin\model\AdminOssAliyunModel;
use app\admin\model\AdminV3StorageModel;
use app\admin\utils\AdminAuth;
use app\admin\utils\Layout;
use app\v3\common\ConfigCache;
use app\v3\common\UploadFolder;
use app\v3\file\service\UploadTokenService;
use BaseController\CommonController;
use Input;
use Ret;

/**
 * 存储管理 V3：ao_v3_storage 后台维护（独立一级菜单）
 *
 * 这里的每一项就是一个 Bucket，只维护 Bucket 自身配置：
 *   - 落盘 Path（相对 upload/，留空回退 Bucket 名称）
 *   - 允许上传的后缀、单文件大小上限
 *   - 存本地（local）还是传远程（oss）
 *   - 远程时用哪套 OSS 凭据（oss_tag → ao_oss_aliyun，仅凭据仓库）
 *   - 上传 key 的有效期与签名盐值（upload_ttl / upload_salt，按 Bucket 独立生效）
 * 项目（secret）与一个或多个 Bucket 的授权关系在「存储项目」菜单维护，
 * Bucket 不再绑定项目（ao_v3_storage.project_id 仅保留为历史兼容列）。
 * 不再包含 ao_oss 的 token / code / main_type 等历史概念。
 */
class V3Storage extends CommonController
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

        $query = AdminV3StorageModel::order('id', 'desc');
        if (!empty($search)) {
            $query->where('name', 'like', '%' . $search . '%');
        }
        $list = $query->paginate($limit, false, ['page' => $page])->toArray();

        // 凭据 tag → 实际 bucket，便于列表判断远程落点
        $credBuckets = [];
        foreach (AdminOssAliyunModel::field('tag, bucket')->select() as $c) {
            $credBuckets[(string)$c['tag']] = (string)$c['bucket'];
        }

        $items = [];
        foreach ($list['data'] as $item) {
            $tag = (string)($item['oss_tag'] ?? '');
            $items[] = [
                'id' => $item['id'],
                'name' => (string)$item['name'],
                'path' => (string)($item['path'] ?? ''),
                'ext' => (string)$item['ext'],
                'size' => (int)$item['size'],
                'type' => (string)$item['type'],
                'oss_tag' => $tag,
                'oss_bucket' => $tag !== '' ? ($credBuckets[$tag] ?? '') : '',
                'cred_invalid' => $tag !== '' && !isset($credBuckets[$tag]),
                'url' => (string)$item['url'],
                'upload_ttl' => UploadTokenService::normalizeTtl($item['upload_ttl'] ?? null),
                'upload_salt' => (string)($item['upload_salt'] ?? ''),
                'status' => $item['status'],
            ];
        }

        $pagination = Layout::pagination((int)$list['current_page'], max(1, (int)ceil($list['total'] / $limit)), '/admin/v3_storage', ['search' => $search], $limit);

        return $this->renderPage('v3_storage/index', [
            'list' => $items,
            'search' => $search,
            'pagination' => $pagination,
        ], '存储管理 V3', 'v3_storage', 'v3_storage');
    }

    /**
     * 远程凭据下拉：返回 ao_oss_aliyun 的可用 tag（凭据仓库，不是项目绑定）
     */
    public function credential_options()
    {
        $rows = AdminOssAliyunModel::field('tag, bucket, endpoint')->order('id', 'desc')->select();
        $options = [];
        foreach ($rows as $row) {
            $tag = (string)$row['tag'];
            if ($tag === '') {
                continue;
            }
            $options[] = [
                'tag' => $tag,
                'bucket' => (string)$row['bucket'],
                'endpoint' => (string)$row['endpoint'],
                'label' => $tag . '（桶 ' . $row['bucket'] . '）',
            ];
        }
        Ret::Success(0, $options);
    }

    /**
     * 一键重置该 Bucket 的上传签名盐值
     *
     * 只影响该 Bucket 已签发未过期的上传 key，立即失效；
     * secret / SDK 信封鉴权与其他 Bucket 均不受影响。
     */
    public function resetUploadSalt()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }

        $item = AdminV3StorageModel::findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Bucket 不存在');
        }

        $salt = UploadTokenService::randomSalt();
        $item->save(['upload_salt' => $salt]);
        // Bucket 整行缓存必须立即刷新，否则验签仍拿旧 salt
        ConfigCache::flush();

        Ret::Success(0, ['upload_salt' => $salt], '上传盐值已重置，该 Bucket 所有未过期的上传 key 立即失效');
    }

    /**
     * Bucket 名称：path 为空时会作为落盘目录，必须限定为单个安全目录段。
     */
    private function readName(string $method): string
    {
        $name = $method === 'put'
            ? trim((string)Input::Put('name', false))
            : trim((string)Input::Post('name', false));
        if ($name === '') {
            Ret::Fail(400, null, 'Bucket 名称不能为空');
        }
        if (mb_strlen($name) > 100) {
            Ret::Fail(400, null, 'Bucket 名称不能超过 100 个字符');
        }
        if (!UploadFolder::isValidName($name)) {
            Ret::Fail(400, null, 'Bucket 名称不合法：仅允许字母/数字/下划线/连字符，不能包含路径分隔符或其他字符');
        }
        return $name;
    }

    /**
     * 落盘 Path：相对 upload/ 的安全目录段，留空表示回退 Bucket 名称
     */
    private function readPath(string $method): string
    {
        $raw = $method === 'put'
            ? (string)Input::Put('path', false)
            : (string)Input::Post('path', false);
        $path = UploadFolder::normalize($raw);
        if (!UploadFolder::isValid($path)) {
            Ret::Fail(400, null, 'Path 不合法：仅允许字母/数字/下划线/连字符，多级用 / 分隔，不能用 . 或 .. 或绝对路径');
        }
        if (mb_strlen($path) > 100) {
            Ret::Fail(400, null, 'Path 不能超过 100 个字符');
        }
        return $path;
    }

    /**
     * 允许上传的后缀：逗号分隔的安全后缀列表，统一小写
     */
    private function readExt(string $method): string
    {
        $raw = $method === 'put'
            ? (string)Input::Put('ext', false)
            : (string)Input::Post('ext', false);
        $raw = strtolower(str_replace(['，', ' '], [',', ''], trim($raw)));
        if ($raw === '') {
            Ret::Fail(400, null, '请填写允许上传的后缀');
        }
        $exts = [];
        foreach (explode(',', $raw) as $one) {
            $one = trim($one);
            if ($one === '') {
                continue;
            }
            if (!preg_match('/^[a-z0-9]{1,16}$/', $one)) {
                Ret::Fail(400, null, '后缀不合法：' . $one . '（仅允许字母数字，多个用英文逗号分隔）');
            }
            $exts[$one] = true;
        }
        if (empty($exts)) {
            Ret::Fail(400, null, '请填写允许上传的后缀');
        }
        return implode(',', array_keys($exts));
    }

    /**
     * 上传签名盐值：任意可见字符串，8~64 字符；留空则自动生成随机 16 位十六进制。
     *
     * 改动盐值会让该 Bucket 已签发未过期的上传 key 全部失效，
     * 但不影响 secret / SDK 信封鉴权，也不影响其他 Bucket。
     */
    private function readUploadSalt(string $method): string
    {
        $raw = $method === 'put'
            ? (string)Input::Put('upload_salt', false)
            : (string)Input::Post('upload_salt', false);
        $salt = trim($raw);
        if ($salt === '') {
            return UploadTokenService::randomSalt();
        }
        $len = mb_strlen($salt);
        if ($len < 8 || $len > 64) {
            Ret::Fail(400, null, '上传盐值需为 8~64 个字符，或留空自动生成');
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $salt) === 1) {
            Ret::Fail(400, null, '上传盐值不能包含控制字符');
        }
        return $salt;
    }

    /**
     * 类型：local 存本站 / oss 传远程
     */
    private function readType(string $method): string
    {
        $type = $method === 'put'
            ? (string)Input::Put('type', false)
            : (string)Input::Post('type', false);
        if (!in_array($type, ['local', 'oss'], true)) {
            Ret::Fail(400, null, '存储类型只能是 local（本站）或 oss（远程）');
        }
        return $type;
    }

    /**
     * 访问域名（URL 前缀）：每个 Bucket 可配置自己的对外域名
     *
     * - local：该 Bucket 虚拟目录（/attachment、/file）的域名，可留空回退全局 attach_domain；
     * - oss  ：OSS 直链前缀，必填（与原有口径一致）。
     *
     * local 只接受纯 origin（scheme://host[:port]）：虚拟地址要在其后直接拼
     * /attachment/...，一旦带路径就会导致 nginx 的 location 匹配不上。
     */
    private function readUrl(string $type, string $method): string
    {
        $raw = $method === 'put'
            ? (string)Input::Put('url', false)
            : (string)Input::Post('url', false);
        $url = rtrim(trim($raw), '/');

        if ($url === '') {
            if ($type === 'oss') {
                Ret::Fail(400, null, '远程存储必须填写访问域名（URL 前缀）');
            }
            // local 留空表示沿用全局 attach_domain
            return '';
        }
        if (mb_strlen($url) > 255) {
            Ret::Fail(400, null, '访问域名不能超过 255 个字符');
        }

        $parts = parse_url($url);
        if ($parts === false
            || empty($parts['scheme']) || empty($parts['host'])
            || !in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)) {
            Ret::Fail(400, null, '访问域名必须是 http:// 或 https:// 开头的完整地址，例如 https://attach.example.com');
        }
        // local 的虚拟地址要在域名后直接拼 /attachment，带路径会导致 nginx 匹配不上；
        // oss 是直链前缀（base + '/' + 对象键），带路径仍可用，放宽以兼容既有配置。
        if ($type !== 'oss') {
            $path = (string)($parts['path'] ?? '');
            if (isset($parts['query']) || isset($parts['fragment']) || ($path !== '' && $path !== '/')) {
                Ret::Fail(400, null, '访问域名只能是域名（可带端口），不能带路径、查询串或锚点');
            }
        }

        return $url;
    }

    /**
     * 远程凭据：必须是 ao_oss_aliyun 里存在的 tag；本地类型忽略
     */
    private function readOssTag(string $type, string $method): string
    {
        if ($type !== 'oss') {
            return '';
        }
        $tag = $method === 'put'
            ? (string)Input::Put('oss_tag', false)
            : (string)Input::Post('oss_tag', false);
        $tag = trim($tag);
        if ($tag === '') {
            Ret::Fail(400, null, '远程存储必须选择 OSS 凭据');
        }
        if (!AdminOssAliyunModel::where('tag', $tag)->field('id')->find()) {
            Ret::Fail(400, null, '选择的 OSS 凭据不存在');
        }
        return $tag;
    }

    private function create()
    {
        $name = $this->readName('put');
        $type = $this->readType('put');
        $ossTag = $this->readOssTag($type, 'put');
        $url = $this->readUrl($type, 'put');

        AdminV3StorageModel::create([
            // project_id 为历史兼容列，归属关系一律由「存储项目」页维护
            'project_id' => 0,
            'name' => $name,
            'path' => $this->readPath('put'),
            'ext' => $this->readExt('put'),
            'size' => max(1, Input::PutInt('size', 16384)),
            'type' => $type,
            'oss_type' => $type === 'oss' ? 'aliyun' : 'none',
            'oss_tag' => $ossTag,
            'url' => $url,
            'upload_ttl' => UploadTokenService::normalizeTtl(Input::Put('upload_ttl', false)),
            'upload_salt' => $this->readUploadSalt('put'),
            'status' => Input::PutInt('status', 1),
        ]);
        ConfigCache::flush();
        Ret::Success(0, [], '创建成功');
    }

    private function update()
    {
        $id = Input::PostInt('id');
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }
        $item = AdminV3StorageModel::findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Bucket 不存在');
        }

        $data = [];
        if (request()->has('name', 'post')) {
            $data['name'] = $this->readName('post');
        }
        if (request()->has('path', 'post')) $data['path'] = $this->readPath('post');
        if (request()->has('ext', 'post')) $data['ext'] = $this->readExt('post');
        if (request()->has('size', 'post')) $data['size'] = max(1, Input::PostInt('size'));
        if (request()->has('type', 'post')) $data['type'] = $this->readType('post');

        if (request()->has('upload_ttl', 'post')) {
            $data['upload_ttl'] = UploadTokenService::normalizeTtl(Input::Post('upload_ttl', false));
        }
        if (request()->has('upload_salt', 'post')) {
            $data['upload_salt'] = $this->readUploadSalt('post');
        }

        // 域名校验依赖最终类型：oss 必填、local 可留空回退全局
        $finalType = $data['type'] ?? (string)$item['type'];
        if (request()->has('url', 'post')) $data['url'] = $this->readUrl($finalType, 'post');
        if (request()->has('status', 'post')) $data['status'] = Input::PostInt('status');

        // 类型或凭据有变时，二者一起收敛：oss 必须有 tag，local 清空凭据
        if (array_key_exists('type', $data) || request()->has('oss_tag', 'post')) {
            $data['oss_tag'] = $this->readOssTag($finalType, 'post');
            $data['oss_type'] = $finalType === 'oss' ? 'aliyun' : 'none';
        }
        $finalUrl = $data['url'] ?? (string)$item['url'];
        if ($finalType === 'oss' && $finalUrl === '') {
            Ret::Fail(400, null, '远程存储必须填写访问域名（URL 前缀）');
        }

        $item->save($data);
        ConfigCache::flush();
        Ret::Success(0, [], '更新成功');
    }

    private function delete()
    {
        $id = intval(request()->delete('id'));
        if (!$id) {
            Ret::Fail(400, null, '缺少参数[id]');
        }
        $item = AdminV3StorageModel::findOrEmpty($id);
        if ($item->isEmpty()) {
            Ret::Fail(404, null, 'Bucket 不存在');
        }
        $item->delete();
        ConfigCache::flush();
        Ret::Success(0, [], '删除成功');
    }
}
