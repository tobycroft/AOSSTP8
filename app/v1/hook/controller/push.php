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
 *   - /github 必须带有效的 X-Hub-Signature-256，密钥优先 system_param.hook_github_secret，
 *     兼容使用 system_param.hook_auth_key（GitHub Webhook 里填 Aoss 的 key 也能通过）；
 *   - 下游 aapanel 的 param 只从 ao_hook 配置读取，绝不接受 URL 覆盖（会被当命令执行）；
 *   - 只放行 /hook 与 /github 两条规范路径，四段式通用路由不可直达本控制器；
 *   - 写入 ao_hook_log 的 URL 一律脱敏，不留 access_key 明文。
 */
class push extends CommonController
{
    /** 原始请求体：GitHub HMAC 必须基于原始字节校验，不能用解析后的字段重算 */
    private string $rawBody = '';

    /** 入口请求日志：本次请求是否已写、请求路径、日志归属 tag */
    private bool $requestLogged = false;
    private string $requestPath = '';
    private string $requestTagValue = '';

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

    /** 统一写一条尝试日志：鉴权失败、参数错误、未找到项目、下游成功/失败都走这里 */
    private function writeAttemptLog(string $tag, string $remark, bool $success, string $recv, string $url): void
    {
        HookLogModel::create([
            'tag' => $tag,
            'remark' => $remark,
            'ip' => $this->sourceIp(),
            'success' => $success ? 1 : 0,
            'url' => $url,
            'recv' => $recv,
        ]);
    }

    /**
     * 入口请求日志：每个远程请求只写一条，成功失败都写，带来源 IP。
     * 复用 ao_hook_log，用 url=request://<path> 与下游执行日志区分；
     * 只记路径/tag/IP/结果/原因，不记请求体、Header、密钥等真实内容。
     */
    private function writeRequestLog(bool $success, string $reason): void
    {
        if ($this->requestLogged) {
            return;
        }
        $this->requestLogged = true;

        try {
            HookLogModel::create([
                'tag' => $this->requestTagValue,
                'remark' => '[请求] ' . strtoupper((string)request()->method()) . ' ' . ($success ? '成功' : '失败'),
                'ip' => $this->sourceIp(),
                'success' => $success ? 1 : 0,
                'url' => 'request://' . $this->requestPath,
                'recv' => $reason !== '' ? $reason : '-',
            ]);
        } catch (\Throwable $e) {
            // 请求日志失败不能影响 Hook 主流程（例如表结构异常/数据库短暂不可用）
        }
    }

    /** 当前请求 URL，写日志前统一脱敏（auth / access_key 等） */
    private function currentUrl(): string
    {
        return $this->redactUrl((string)request()->url(true));
    }

    /** 日志归属 tag：/hook 取 GET tag，GitHub 取 payload.repository.name */
    private function requestTag(): string
    {
        $tag = trim((string)Input::Get('tag', false));
        if ($tag !== '') {
            return $tag;
        }

        // GitHub 两种 payload 都要能取到 repository.name 作为日志归属
        $payloadRaw = (string)Input::Post('payload', false);
        if ($payloadRaw === '' && str_contains($this->rawBody, 'payload=')) {
            $form = [];
            parse_str($this->rawBody, $form);
            $payloadRaw = (string)($form['payload'] ?? '');
        }
        if ($payloadRaw === '') {
            $payloadRaw = $this->rawBody;
        }
        if ($payloadRaw === '') {
            return '';
        }

        $payload = json_decode($payloadRaw, true);
        if (!is_array($payload)) {
            return '';
        }
        return trim((string)($payload['repository']['name'] ?? ''));
    }

    public function initialize()
    {
        parent::initialize();
        $this->rawBody = (string)file_get_contents('php://input');
        $this->requestPath = strtolower(trim((string)request()->pathinfo(), '/'));
        $this->requestTagValue = $this->requestTag();

        // 兜底：正常出口会提前写请求日志；异常/致命错误退出时由 shutdown 补一条失败记录
        register_shutdown_function(function () {
            if (!$this->requestLogged) {
                $this->writeRequestLog(false, '请求异常结束');
            }
        });

        // 只保留 /hook 与 /github 两条规范入口。
        // 四段式通用路由（/v1/hook/push/single 等）不再直达本控制器。
        if (!in_array($this->requestPath, ['hook', 'github'], true)) {
            $this->writeRequestLog(false, '非法路径: ' . $this->requestPath);
            $this->writeAttemptLog('', '非法 Hook 路径', false, 'path=' . $this->requestPath, $this->currentUrl());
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
            if ($configured === '') {
                $reason = '服务端未配置 hook_auth_key';
            } elseif ($provided === '') {
                $reason = '缺少 X-Hook-Auth 或 auth 参数';
            } else {
                $reason = 'Hook 鉴权密钥不匹配';
            }
            $this->writeRequestLog(false, '鉴权失败: ' . $reason);
            $this->writeAttemptLog($this->requestTag(), 'Hook 鉴权失败', false, $reason, $this->currentUrl());
            http_response_code(403);
            Ret::Fail(403, null, 'Hook 鉴权密钥无效');
        }
    }

    /**
     * /github 可用 HMAC 密钥：独立 secret 优先，同时兼容 hook_auth_key。
     * 两个都为空才视为服务端未配置；空值不参与校验，避免空密钥签名被接受。
     */
    private function githubSecrets(): array
    {
        $secrets = [];
        foreach ([
            ['hook_github_secret', 'HOOK_GITHUB_SECRET'],
            ['hook_auth_key', 'HOOK_AUTH_KEY'],
        ] as [$key, $envKey]) {
            $secret = $this->configuredSecret($key, $envKey);
            if ($secret !== '' && !in_array($secret, $secrets, true)) {
                $secrets[] = $secret;
            }
        }
        return $secrets;
    }

    /** GitHub webhook 的 HMAC-SHA256 签名校验 */
    private function requireGithubSignature(): void
    {
        $secrets = $this->githubSecrets();
        $signature = trim((string)Request::header('X-Hub-Signature-256', ''));

        $matched = false;
        if ($signature !== '') {
            foreach ($secrets as $secret) {
                $expected = 'sha256=' . hash_hmac('sha256', $this->rawBody, $secret);
                if (hash_equals($expected, $signature)) {
                    $matched = true;
                    break;
                }
            }
        }

        if (!$matched) {
            if (empty($secrets)) {
                $reason = '服务端未配置 hook_github_secret 或 hook_auth_key';
            } elseif ($signature === '') {
                $reason = '缺少 X-Hub-Signature-256';
            } else {
                $reason = 'X-Hub-Signature-256 不匹配（已尝试 hook_github_secret 与 hook_auth_key）';
            }
            $this->writeRequestLog(false, '签名失败: ' . $reason);
            $this->writeAttemptLog($this->requestTag(), 'GitHub 签名校验失败', false, $reason, $this->currentUrl());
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

    /**
     * 下游响应是否算成功：宝塔成功返回 {"code":1}，code 缺失或非 1 一律视为失败。
     * 不能用「非空即成功」——404/302 HTML、{"code":0}、鉴权失败 JSON 都是非空串。
     */
    private function isSuccessResponse(mixed $ret): bool
    {
        if (!is_string($ret) || $ret === '') {
            return false;
        }
        $decoded = json_decode($ret, true);
        if (is_array($decoded) && array_key_exists('code', $decoded)) {
            return (int)$decoded['code'] === 1;
        }
        return false;
    }

    /**
     * 统一写 hook 日志：成功与失败都留痕，success 由下游响应体判定，
     * URL 一律脱敏，来源 IP 统一由 sourceIp() 取。
     */
    private function writeLog(string $tag, string $remark, mixed $ret, string $url): void
    {
        $this->writeAttemptLog($tag, $remark, $this->isSuccessResponse($ret), $url, (string)$ret);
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
                        if (!$this->isSuccessResponse($ret)) {
                            $status[$datum['remark']] = 'fail';
                        }
                        $this->writeLog(
                            $datum['tag'],
                            $datum['remark'],
                            $ret,
                            $path . '?' . http_build_query($this->redactQuery($query))
                        );
                        break;

                    default:
                        $ret = Net::PostJson($datum['full_url']);
                        $rets[$datum['remark']] = $ret;
                        if (!$this->isSuccessResponse($ret)) {
                            $status[$datum['remark']] = 'fail';
                        }
                        $this->writeLog(
                            $datum['tag'],
                            $datum['remark'],
                            $ret,
                            $this->redactUrl($datum['full_url'])
                        );
                        break;
                }
            }
            $this->writeRequestLog(empty($status), 'total:' . count($data) . ',fail:' . count($status));
            Ret::Success(0, $rets, 'total:' . count($data) . ',fail:' . count($status));
        } else {
            $this->writeRequestLog(false, '未找到项目');
            $this->writeAttemptLog($tag, '未找到项目', false, '未找到项目', $this->currentUrl());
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
            $this->writeRequestLog(false, 'payload 缺少 repository.name');
            $this->writeAttemptLog('', 'GitHub payload 参数错误', false, '未找到repository-name字段', $this->currentUrl());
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
                        if (!$this->isSuccessResponse($ret)) {
                            $status[$datum['remark']] = 'fail';
                        }
                        $this->writeLog(
                            $datum['tag'],
                            $datum['remark'],
                            $ret,
                            $path . '?' . http_build_query($this->redactQuery($query))
                        );
                        break;

                    default:
                        $ret = Net::PostJson($datum['full_url']);
                        $rets[$datum['remark']] = $ret;
                        if (!$this->isSuccessResponse($ret)) {
                            $status[$datum['remark']] = 'fail';
                        }
                        $this->writeLog(
                            $datum['tag'],
                            $datum['remark'],
                            $ret,
                            $this->redactUrl($datum['full_url'])
                        );
                        break;
                }
            }
            $this->writeRequestLog(empty($status), 'total:' . count($data) . ',fail:' . count($status));
            Ret::Success(0, $rets, 'total:' . count($data) . ',fail:' . count($status));
        } else {
            $this->writeRequestLog(false, '未找到项目');
            $this->writeAttemptLog($payload['repository']['name'], '未找到项目', false, '未找到项目', $this->currentUrl());
            Ret::Fail(404, null, '未找到项目');
        }
    }
}
