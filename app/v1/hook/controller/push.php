<?php

namespace app\v1\hook\controller;

use app\v1\hook\model\HookLogModel;
use app\v1\hook\model\HookModel;
use app\v1\system\model\SystemParamModel;
use BaseController\CommonController;
use Input;
use Net;
use Ret;
use think\facade\Request;

/**
 * 公开 webhook 入口。
 *
 * 安全边界（2026-11-29 修复）：
 *   - /hook 必须带 X-Hook-Auth（或 auth 参数），密钥取自 system_param.hook_auth_key；
 *   - /github 必须带有效的 X-Hub-Signature-256，密钥取自 system_param.hook_github_secret；
 *   - 下游 aapanel 的 param 只从 ao_hook 配置读取，绝不接受 URL 覆盖（会被当命令执行）；
 *   - 只放行 /hook 与 /github 两条规范路径，四段式通用路由不可直达本控制器；
 *   - 写入 ao_hook_log 的 URL 一律脱敏，不留 access_key 明文。
 */
class push extends CommonController
{
    /** 原始请求体：GitHub HMAC 必须基于原始字节校验，不能用解析后的字段重算 */
    private string $rawBody = '';

    /**
     * 调用来源 IP：直连时以 REMOTE_ADDR 为准（不可伪造）；
     * 仅当 REMOTE_ADDR 是回环/内网地址（说明经过反向代理）时才退而取 X-Forwarded-For。
     */
    private function sourceIp(): string
    {
        $remote = trim((string)request()->ip());
        $behindProxy = $remote === '' || $remote === '127.0.0.1' || $remote === '::1'
            || preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', $remote) === 1;
        if ($behindProxy) {
            $xff = trim((string)Request::header('X-Forwarded-For', ''));
            if ($xff !== '') {
                $candidate = trim(explode(',', $xff)[0]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
            $real = trim((string)Request::header('X-Real-IP', ''));
            if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) {
                return $real;
            }
        }
        return $remote;
    }

    public function initialize()
    {
        parent::initialize();
        $this->rawBody = (string)file_get_contents('php://input');

        // 只保留 /hook 与 /github 两条规范入口。
        // 四段式通用路由（/v1/hook/push/single 等）不再直达本控制器。
        $path = strtolower(trim(request()->pathinfo(), '/'));
        if (!in_array($path, ['hook', 'github'], true)) {
            http_response_code(404);
            Ret::Fail(404, null, 'Not Found');
        }
    }

    /** 共享密钥：system_param 优先，env 仅作本地兜底 */
    private function configuredSecret(string $key, string $envKey): string
    {
        $configured = trim((string)SystemParamModel::api_find_key($key));
        if ($configured === '') {
            $configured = trim((string)env($envKey, ''));
        }
        return $configured;
    }

    /** /hook 的共享密钥校验，防止匿名触发下游（下游 param 会被当命令执行） */
    private function requireHookAuth(): void
    {
        $configured = $this->configuredSecret('hook_auth_key', 'HOOK_AUTH_KEY');
        $provided = trim((string)Request::header('X-Hook-Auth', ''));
        if ($provided === '') {
            $provided = trim((string)Input::Get('auth', false));
        }
        if ($configured === '' || $provided === '' || !hash_equals($configured, $provided)) {
            http_response_code(403);
            Ret::Fail(403, null, 'Hook 鉴权密钥无效');
        }
    }

    /** GitHub webhook 的 HMAC-SHA256 签名校验 */
    private function requireGithubSignature(): void
    {
        $secret = $this->configuredSecret('hook_github_secret', 'HOOK_GITHUB_SECRET');
        $signature = trim((string)Request::header('X-Hub-Signature-256', ''));
        $expected = 'sha256=' . hash_hmac('sha256', $this->rawBody, $secret);
        if ($secret === '' || $signature === '' || !hash_equals($expected, $signature)) {
            http_response_code(403);
            Ret::Fail(403, null, 'GitHub 签名校验失败');
        }
    }

    /** 日志脱敏：外发 URL 里不能留下 access_key / token 等明文密钥 */
    private function redactQuery(array $query): array
    {
        foreach (['access_key', 'token', 'key', 'secret', 'auth'] as $name) {
            if (array_key_exists($name, $query)) {
                $query[$name] = '***';
            }
        }
        return $query;
    }

    private function redactUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return '(invalid url)';
        }
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        if (isset($parts['user'])) {
            $parts['user'] = '***';
            $parts['pass'] = '***';
        }
        $out = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
            . (isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '')
            . (string)($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . (string)($parts['path'] ?? '');
        if (!empty($query)) {
            $out .= '?' . http_build_query($this->redactQuery($query));
        }
        if (isset($parts['fragment'])) {
            $out .= '#' . $parts['fragment'];
        }
        return $out;
    }

    public function single()
    {
        $this->requireHookAuth();

        $tag = Input::Get("tag");
        // 安全边界：不再接受 GET param 覆盖。下游 aapanel 把 param 当命令执行，
        // 外部可控的 param 等价于远程命令执行。命令一律取自后台 ao_hook 配置。
        $data = HookModel::where("tag", $tag)->where("status", 1)->select();
        if (!$data->isEmpty()) {
            $rets = [];
            $status = [];
            foreach ($data->toArray() as $datum) {
                switch ($datum['mode']) {
                    case 'aapanel':
                        $path = $datum['method'] . '://' . $datum['domain'] . '/hook';
                        $query = [
                            'access_key' => $datum['key'],
                            'param' => $datum['param'],
                        ];
                        if (empty($datum['param'])) {
                            $query['param'] = $datum['remark'];
                        }
                        if (empty($datum['param'])) {
                            $query['param'] = $tag;
                        }
                        $ret = Net::PostJson($path, $query);
                        $rets[$datum['remark']] = $ret;
                        if ($ret) {
//                            $status[$datum["remark"]] = "success";
                        } else {
                            $status[$datum['remark']] = 'fail';
                        }
                        HookLogModel::create([
                            'tag' => $datum['tag'],
                            'remark' => $datum['remark'],
                            'ip' => $this->sourceIp(),
                            'success' => false,
                            'url' => $path . '?' . http_build_query($this->redactQuery($query)),
                            'recv' => $ret,
                        ]);
                        break;

                    default:
                        $ret = Net::PostJson($datum['full_url']);
                        $rets[$datum['remark']] = $ret;
                        if ($ret) {
//                            $status[$datum["remark"]] = "success";
                        } else {
                            $status[$datum['remark']] = 'fail';
                        }
                        HookLogModel::create([
                            'tag' => $datum['tag'],
                            'remark' => $datum['remark'],
                            'ip' => $this->sourceIp(),
                            'success' => false,
                            'url' => $this->redactUrl($datum['full_url']),
                            'recv' => $ret,
                        ]);
                        break;
                }
            }
            Ret::Success(0, $rets, 'total:' . count($data) . ',fail:' . count($status));
        } else {
            Ret::Fail(404, null, "未找到项目");
        }
    }

    //http://upload.tuuz.cc:8000/github
    public function github()
    {
        $this->requireGithubSignature();

        // GitHub 两种 Content-Type 都要兼容：
        //   - application/x-www-form-urlencoded：payload 作为表单字段（GitHub 默认）
        //   - application/json：body 是纯 JSON，没有 payload 字段，此时必须走 rawBody fallback
        // must_have 必须为 false，否则 JSON 模式下 Input::Post 会直接 400 退出，fallback 走不到。
        $in = Input::Post('payload', false);
        $payload = json_decode($in, 1);
        if (!is_array($payload) && $this->rawBody !== '') {
            $payload = json_decode($this->rawBody, 1);
        }
        if (!isset($payload['repository']['name'])) {
            Ret::Fail(400, null, "未找到repository-name字段");
        }
        $branch = "master";

        if (!empty($payload['ref'])) {
            $ref = explode('/', $payload['ref']);
            $branch = end($ref);
        }
        $data = HookModel::where('tag', $payload["repository"]["name"])->where("status", 1)->where("branch", $branch)->select();
        if ($data) {
            $rets = [];
            $status = [];
            foreach ($data->toArray() as $datum) {
                switch ($datum['mode']) {
                    case 'aapanel':
                        $path = $datum['method'] . '://' . $datum['domain'] . '/hook';
                        $query = [
                            'access_key' => $datum['key'],
                            'param' => $datum['param'],
                        ];
                        if (empty($datum['param'])) {
                            $query['param'] = $datum['remark'];
                        }
                        if (empty($datum['param'])) {
                            $query['param'] = $payload['repository']['name'];
                        }
                        $ret = Net::PostJson($path, $query);
                        $rets[$datum['remark']] = $ret;
                        if ($ret) {
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'ip' => $this->sourceIp(),
                                'success' => true,
                                'url' => $path . '?' . http_build_query($this->redactQuery($query)),
                                'recv' => $ret,
                            ]);
                        } else {
                            $status[$datum['remark']] = 'fail';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'ip' => $this->sourceIp(),
                                'success' => false,
                                'url' => $path . '?' . http_build_query($this->redactQuery($query)),
                                'recv' => $ret,
                            ]);
                        }
                        break;

                    default:
                        $ret = Net::PostJson($datum['full_url']);
                        $rets[$datum['remark']] = $ret;
                        if ($ret) {
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'ip' => $this->sourceIp(),
                                'success' => true,
                                'url' => $this->redactUrl($datum['full_url']),
                                'recv' => $ret,
                            ]);
                        } else {
                            $status[$datum['remark']] = 'fail';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'ip' => $this->sourceIp(),
                                'success' => false,
                                'url' => $this->redactUrl($datum['full_url']),
                                'recv' => $ret,
                            ]);
                        }
                        break;
                }
            }
            Ret::Success(0, $rets, 'total:' . count($data) . ',fail:' . count($status));
        } else {
            Ret::Fail(404, null, '未找到项目');
        }
    }
}
