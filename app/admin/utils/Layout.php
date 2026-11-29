<?php

namespace app\admin\utils;

class Layout
{
    public static function getMenuGroups(): array
    {
        $groups = self::$menuGroups;
        // 兜底：确保所有分组都带 items 键，避免 link 型分组在模板 foreach 时
        // 触发 Undefined array key "items"（兼容任何仍按旧结构渲染的模板）。
        foreach ($groups as $key => $group) {
            if (!array_key_exists('items', $group)) {
                $groups[$key]['items'] = [];
            }
        }
        return $groups;
    }

    private static $menuGroups = [
        'cert' => [
            'title' => '证书管理',
            'items' => [
                'cert' => ['label' => '证书项目', 'url' => '/admin/cert'],
                'cert_url' => ['label' => '证书URL', 'url' => '/admin/cert_url'],
                'cert_website' => ['label' => '证书站点', 'url' => '/admin/cert_website'],
                'cert_ikuai' => ['label' => '爱快路由器', 'url' => '/admin/cert_ikuai'],
                'cert_pve' => ['label' => 'Proxmox VE', 'url' => '/admin/cert_pve'],
                'cert_log' => ['label' => '操作日志', 'url' => '/admin/cert_log'],
            ],
        ],
        'project' => [
            'title' => '项目',
            'items' => [
                'project' => ['label' => '项目管理', 'url' => '/admin/project'],
            ],
        ],
        'user' => [
            'title' => '门户用户',
            'items' => [
                'invite_code' => ['label' => '邀请码管理', 'url' => '/admin/invite_code'],
                'portal_user' => ['label' => '用户列表', 'url' => '/admin/portal_user'],
                'portal_login_log' => ['label' => '登录记录', 'url' => '/admin/portal_login_log'],
            ],
        ],
        'captcha' => [
            'title' => '验证码管理',
            'items' => [
                'captcha_gallery' => ['label' => '验证码展示', 'url' => '/admin/captcha_gallery'],
                'captcha_demo' => ['label' => '效果演示', 'url' => '/admin/captcha_demo'],
            ],
        ],
        'storage' => [
            'title' => '存储管理',
            'items' => [
                'oss' => ['label' => '存储项目', 'url' => '/admin/oss'],
                'oss_aliyun' => ['label' => '阿里云OSS', 'url' => '/admin/oss_aliyun'],
            ],
        ],
        // 实际文件管理：独立于 V3 与 ao_attachment，按磁盘现状手动同步
        'real_file' => [
            'title' => '实际文件管理',
            'link' => '/admin/real_file',
        ],
        'hook' => [
            'title' => 'Hook管理',
            'items' => [
                'hook' => ['label' => 'Hook配置', 'url' => '/admin/hook'],
                'hook_log' => ['label' => 'Hook执行日志', 'url' => '/admin/hook_log'],
                'hook_request_log' => ['label' => 'Hook请求日志', 'url' => '/admin/hook_request_log'],
                'excel' => ['label' => 'Excel缓存', 'url' => '/admin/excel'],
            ],
        ],
        'system' => [
            'title' => '系统设置',
            'items' => [
                'system_param' => ['label' => '系统参数', 'url' => '/admin/system_param'],
            ],
        ],
        'admin' => [
            'title' => '管理员',
            'items' => [
                'user' => ['label' => '用户管理', 'url' => '/admin/user'],
                'role' => ['label' => '角色管理', 'url' => '/admin/role'],
                'menu' => ['label' => '菜单管理', 'url' => '/admin/menu'],
                'login_log' => ['label' => '登录日志', 'url' => '/admin/login_log'],
            ],
        ],
        'sms' => [
            'title' => '短信管理',
            'items' => [
                'sms' => ['label' => '短信项目', 'url' => '/admin/sms'],
                'sms_aliyun' => ['label' => '阿里云短信', 'url' => '/admin/sms_aliyun'],
                'sms_tencent' => ['label' => '腾讯云短信', 'url' => '/admin/sms_tencent'],
                'sms_lc' => ['label' => 'LC短信', 'url' => '/admin/sms_lc'],
                'sms_wlwx' => ['label' => '网路万象', 'url' => '/admin/sms_wlwx'],
                'sms_blacklist' => ['label' => '黑名单', 'url' => '/admin/sms_blacklist'],
                'sms_intercept' => ['label' => '拦截规则', 'url' => '/admin/sms_intercept'],
                'sms_log' => ['label' => '发送日志', 'url' => '/admin/sms_log'],
            ],
        ],
        // V3 开放平台：仅保留项目凭证；存储（Bucket）已单列为「存储管理 V3」，紧跟其下
        'v3' => [
            'title' => '项目管理 v3',
            'link' => '/admin/v3_project',
        ],
        // 存储管理 V3：v3 的 Bucket 与授权关系，独立于 ao_oss 的「存储项目」，单列一级菜单并紧跟项目管理 v3
        'v3_storage' => [
            'title' => '存储管理 V3',
            'items' => [
                'v3_storage' => ['label' => 'Bucket 配置', 'url' => '/admin/v3_storage'],
                'v3_storage_project' => ['label' => '存储项目', 'url' => '/admin/v3_storage_project'],
                'v3_attachment' => ['label' => '附件列表', 'url' => '/admin/v3_attachment'],
                'v3_upload_shard' => ['label' => '目录压力', 'url' => '/admin/v3_upload_shard'],
                'recycle_bin' => ['label' => '附件回收站', 'url' => '/admin/recycle_bin'],
            ],
        ],
        // AI 管理：目录顺序紧跟「项目管理 v3」
        'ai' => [
            'title' => 'AI 管理',
            'items' => [
                'agnes' => ['label' => 'Agnes API', 'url' => '/admin/agnes'],
                'v3_grant' => ['label' => 'AI 授权', 'url' => '/admin/v3_grant'],
            ],
        ],
        // 邮件管理：供 v3 邮件接口使用，独立分组
        'mail' => [
            'title' => '邮件管理',
            'items' => [
                'mail_server' => ['label' => '邮件服务器', 'url' => '/admin/mail_server'],
                'mail_grant' => ['label' => '邮件授权', 'url' => '/admin/mail_grant'],
                'mail_template' => ['label' => '邮件模板', 'url' => '/admin/mail_template'],
                'mail_log' => ['label' => '发送日志', 'url' => '/admin/mail_log'],
            ],
        ],
        'dnspod' => [
            'title' => 'DNS 管理',
            'items' => [
                'dnspod' => ['label' => 'DNSPod 配置', 'url' => '/admin/dnspod'],
                'dnspod_domain' => ['label' => '域名管理', 'url' => '/admin/dnspod_domain'],
                'dnspod_subdomain' => ['label' => '子域名', 'url' => '/admin/dnspod_subdomain'],
                'dnspod_record' => ['label' => '解析记录', 'url' => '/admin/dnspod_record'],
            ],
        ],
        'diagnose' => [
            'title' => '系统诊断',
            'items' => [
                'diagnose' => ['label' => '功能检测', 'url' => '/admin/diagnose'],
            ],
        ],
    ];

    private static function css(): string
    {
        return <<<CSS
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f0f2f5; padding-top: 64px; }
.header { position: fixed; top: 0; left: 0; right: 0; z-index: 100; background: #001529; padding: 0 24px; height: 64px; display: flex; align-items: center; justify-content: space-between; color: #fff; }
.header h1 { font-size: 20px; font-weight: 500; }
.header .user-info { display: flex; align-items: center; gap: 16px; }
.header .user-info span { font-size: 14px; }
.header .btn-logout { padding: 6px 16px; background: #ff4d4f; color: #fff; border: none; border-radius: 4px; cursor: pointer; font-size: 14px; }
.header .btn-logout:hover { background: #ff7875; }
.header .btn-doc { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 12px; border-radius: 4px; border: 1px solid rgba(255,255,255,0.28); background: rgba(255,255,255,0.08); color: #fff; font-size: 13px; text-decoration: none; transition: background 0.2s, border-color 0.2s; }
.header .btn-doc:hover { background: #1677ff; border-color: #1677ff; }
.header .btn-doc svg { width: 14px; height: 14px; display: block; }
.sidebar { width: 220px; background: #fff; height: calc(100vh - 64px); overflow-y: auto; overscroll-behavior: contain; border-right: 1px solid #e8e8e8; padding: 16px 0; position: fixed; top: 64px; }
.sidebar::-webkit-scrollbar { width: 6px; }
.sidebar::-webkit-scrollbar-thumb { background: #d9d9d9; border-radius: 3px; }
.sidebar::-webkit-scrollbar-track { background: transparent; }
.sidebar .menu-item { padding: 12px 24px; cursor: pointer; color: #333; font-size: 14px; display: block; text-decoration: none; }
.sidebar .menu-item:hover { background: #f0f5ff; color: #1677ff; }
.sidebar .menu-item.active { background: #e6f4ff; color: #1677ff; border-right: 3px solid #1677ff; }
.sidebar .menu-group { }
.sidebar .menu-group-title { padding: 12px 24px; cursor: pointer; color: #333; font-size: 14px; display: flex; align-items: center; justify-content: space-between; user-select: none; }
.sidebar .menu-group-title:hover { background: #f0f5ff; color: #1677ff; }
.sidebar .menu-group-title .arrow { transition: transform 0.2s; font-size: 10px; }
.sidebar .menu-group-title.open .arrow { transform: rotate(90deg); }
.sidebar .menu-group-items { display: none; }
.sidebar .menu-group-items.open { display: block; }
.sidebar .menu-group-items .menu-item { padding-left: 44px; }
.main { margin-left: 220px; padding: 24px; }
.toolbar { margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; }
.btn { padding: 8px 16px; border: none; border-radius: 4px; cursor: pointer; font-size: 14px; }
.btn-primary { background: #1677ff; color: #fff; }
.btn-primary:hover { background: #4096ff; }
.btn-danger { background: #ff4d4f; color: #fff; }
.btn-danger:hover { background: #ff7875; }
.btn-sm { padding: 4px 10px; font-size: 12px; }
.btn-edit { background: #1677ff; color: #fff; margin-right: 4px; }
.btn-edit:hover { background: #4096ff; }
.btn-del { background: #ff4d4f; color: #fff; }
.btn-del:hover { background: #ff7875; }
table { width: 100%; background: #fff; border-radius: 8px; overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,0.05); border-collapse: collapse; }
th, td { padding: 12px 16px; text-align: left; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
th { background: #fafafa; color: #666; font-weight: 500; }
td { color: #333; }
tr:hover { background: #fafafa; }
.pagination { margin-top: 16px; display: flex; justify-content: center; gap: 8px; }
.pagination a { padding: 6px 12px; border: 1px solid #d9d9d9; border-radius: 4px; color: #333; text-decoration: none; font-size: 14px; }
.pagination a:hover { border-color: #1677ff; color: #1677ff; }
.pagination a.active { background: #1677ff; color: #fff; border-color: #1677ff; }
.pagination a.disabled { color: #d9d9d9; cursor: not-allowed; pointer-events: none; }
.pagination span.ellipsis { padding: 6px 8px; color: #999; font-size: 14px; }
.pagination .goto-page { display: inline-flex; align-items: center; gap: 4px; margin-left: 12px; }
.pagination .goto-page input { width: 60px; padding: 4px 6px; border: 1px solid #d9d9d9; border-radius: 4px; font-size: 13px; text-align: center; outline: none; }
.pagination .goto-page input:focus { border-color: #4096ff; }
.pagination .goto-page .page-info { color: #999; font-size: 13px; margin-left: 4px; }
.pagination .goto-page .btn-sm { padding: 4px 8px; font-size: 12px; }
.modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); z-index: 1000; }
.modal.show { display: flex; align-items: center; justify-content: center; }
.modal-box { background: #fff; border-radius: 8px; padding: 24px; width: 480px; max-width: 90%; }
.modal-box h3 { margin-bottom: 20px; color: #333; }
.form-group { margin-bottom: 14px; }
.form-group label { display: block; margin-bottom: 4px; color: #555; font-size: 13px; }
.form-group input, .form-group select { width: 100%; padding: 8px 10px; border: 1px solid #d9d9d9; border-radius: 4px; font-size: 14px; outline: none; }
.form-group input:focus, .form-group select:focus { border-color: #4096ff; }
.modal-actions { text-align: right; margin-top: 20px; }
.modal-actions .btn { margin-left: 8px; }
.btn-cancel { background: #fff; color: #333; border: 1px solid #d9d9d9; }
.btn-cancel:hover { border-color: #1677ff; color: #1677ff; }
.status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; }
.status-badge.active { background: #f6ffed; color: #52c41a; border: 1px solid #b7eb8f; }
.status-badge.inactive { background: #fff2f0; color: #ff4d4f; border: 1px solid #ffccc7; }
.status-badge.success { background: #f6ffed; color: #52c41a; border: 1px solid #b7eb8f; }
.status-badge.fail { background: #fff2f0; color: #ff4d4f; border: 1px solid #ffccc7; }
.card { background: #fff; border-radius: 8px; padding: 24px; margin-bottom: 16px; box-shadow: 0 1px 4px rgba(0,0,0,0.05); }
.card h3 { margin-bottom: 16px; color: #333; font-size: 16px; }
.card p { color: #666; font-size: 14px; line-height: 1.8; }
.card .info-row { display: flex; margin-bottom: 8px; }
.card .info-row .label { width: 100px; color: #999; font-size: 14px; }
.card .info-row .value { color: #333; font-size: 14px; }
.welcome { font-size: 24px; font-weight: 500; color: #333; margin-bottom: 24px; }
CSS;
    }

    /**
     * 返回页面头部：DOCTYPE + head + header + sidebar + <div class="main">
     * @param string $title 页面标题
     * @param string|null $activeGroup 当前展开的菜单分组 (admin/cert)
     * @param string|null $activeItem 当前高亮的菜单项
     */
    public static function begin(string $title, ?string $activeGroup = null, ?string $activeItem = null): string
    {
        $user = AdminAuth::getLoginUser();
        $nickname = $user['nickname'] ?? '';

        $html = '<!DOCTYPE html><html lang="zh-CN"><head>';
        $html .= '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">';
        $html .= '<title>' . $title . '</title><style>' . self::css() . '</style></head><body>';

        // Header
        $html .= '<div class="header"><h1>AOSS 后台管理</h1>';
        $html .= '<div class="user-info">';
        $html .= '<a class="btn-doc" href="/admin/doc" target="_blank" rel="noopener" title="接口文档：访问方式、链接方式与签名规则">';
        $html .= '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>';
        $html .= '文档</a>';
        $html .= '<span>欢迎，' . $nickname . '</span>';
        $html .= '<button class="btn-logout" onclick="doLogout()">登出</button>';
        $html .= '</div></div>';

        // Sidebar
        $html .= '<div class="sidebar">';

        foreach (self::$menuGroups as $groupKey => $group) {
            // link 型分组：无子项，渲染为与「控制台」同级的一级菜单项
            if (!empty($group['link'])) {
                $isLinkActive = ($groupKey === $activeGroup) || ($groupKey === $activeItem);
                $html .= '<a class="menu-item' . ($isLinkActive ? ' active' : '') . '" href="' . $group['link'] . '">' . $group['title'] . '</a>';
                continue;
            }
            $isActive = ($groupKey === $activeGroup);
            $html .= '<div class="menu-group">';
            $html .= '<div class="menu-group-title' . ($isActive ? ' open' : '') . '" onclick="toggleGroup(this)">';
            $html .= '<span>' . $group['title'] . '</span><span class="arrow">&gt;</span>';
            $html .= '</div>';
            $html .= '<div class="menu-group-items' . ($isActive ? ' open' : '') . '">';

            foreach ($group['items'] as $key => $item) {
                $isItemActive = ($key === $activeItem);
                $html .= '<a class="menu-item' . ($isItemActive ? ' active' : '') . '" href="' . $item['url'] . '">' . $item['label'] . '</a>';
            }

            $html .= '</div></div>';
        }

        $html .= '</div><div class="main">';
        return $html;
    }

    /**
     * 返回页面尾部：关闭 main 标签 + 通用 JS + </body></html>
     */
    public static function end(): string
    {
        return '</div><script>(function(){var origSend=XMLHttpRequest.prototype.send;XMLHttpRequest.prototype.send=function(body){var xhr=this;var origReady=xhr.onreadystatechange;xhr.onreadystatechange=function(){try{if(xhr.readyState==4){var ct=xhr.getResponseHeader(\'content-type\')||\'\';if(ct.indexOf(\'application/json\')!==-1){var res=JSON.parse(xhr.responseText);if(res&&res.code==-1){localStorage.removeItem(\'admin_token\');document.cookie=\'admin_token=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/\';window.location.href=\'/admin/login\';return;}}}}catch(e){}if(origReady)origReady.apply(xhr,arguments);};origSend.call(xhr,body);};})();function toggleGroup(el){el.classList.toggle("open");el.nextElementSibling.classList.toggle("open");}function doLogout(){if(!confirm(\'确定要退出登录吗？\')) return;var xhr=new XMLHttpRequest();xhr.open(\'POST\',\'/admin/login/logout\',true);xhr.setRequestHeader(\'Content-Type\',\'application/x-www-form-urlencoded\');xhr.setRequestHeader(\'admin-token\',localStorage.getItem(\'admin_token\'));xhr.onreadystatechange=function(){if(xhr.readyState==4){localStorage.removeItem(\'admin_token\');document.cookie=\'admin_token=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/\';window.location.href=\'/admin/login\';}};xhr.send();}function gotoPage(baseUrl, extraQuery){var page=document.getElementById("gotoPageInput").value;if(!page) return;window.location.href=baseUrl + "?page=" + page + extraQuery;}</script></body></html>';
    }

    /**
     * 生成分页 HTML（带省略号、跳转输入框、每页数量选择器）
     * @param array $extraParams 额外查询参数（如 md5, limit），会追加到所有分页链接中
     * @param int $limit 当前每页数量
     */
    public static function pagination(int $currentPage, int $totalPages, string $baseUrl, array $extraParams = [], int $limit = 15): string
    {
        if ($totalPages <= 1) {
            return '';
        }

        $queryStr = '';
        if (!empty($extraParams)) {
            $queryStr = '&' . http_build_query($extraParams);
        }

        $html = '<div class="pagination">';

        // 上一页
        $prevDisabled = $currentPage <= 1 ? ' class="disabled"' : '';
        $prevHref = $currentPage > 1 ? 'href="' . $baseUrl . '?page=' . ($currentPage - 1) . $queryStr . '"' : '';
        $html .= '<a' . $prevDisabled . ' ' . $prevHref . '>&laquo; 上一页</a>';

        // 页码列表（带省略号）
        $pages = self::buildPageRange($currentPage, $totalPages);
        foreach ($pages as $p) {
            if ($p === '...') {
                $html .= '<span class="ellipsis">...</span>';
            } else {
                $active = $p == $currentPage ? ' class="active"' : '';
                $html .= '<a href="' . $baseUrl . '?page=' . $p . $queryStr . '"' . $active . '>' . $p . '</a>';
            }
        }

        // 下一页
        $nextDisabled = $currentPage >= $totalPages ? ' class="disabled"' : '';
        $nextHref = $currentPage < $totalPages ? 'href="' . $baseUrl . '?page=' . ($currentPage + 1) . $queryStr . '"' : '';
        $html .= '<a' . $nextDisabled . ' ' . $nextHref . '>下一页 &raquo;</a>';

        // 跳转输入框
        $html .= '<span class="goto-page">';
        $html .= '<input type="number" id="gotoPageInput" min="1" max="' . $totalPages . '" placeholder="页码" onkeydown="if(event.key===\'Enter\')gotoPage(\'' . $baseUrl . '\',\'' . $queryStr . '\')">';
        $html .= '<button class="btn btn-sm btn-primary" onclick="gotoPage(\'' . $baseUrl . '\',\'' . $queryStr . '\')">跳转</button>';
        $html .= '<span class="page-info">' . $currentPage . '/' . $totalPages . '页</span>';
        $html .= '</span>';

        $html .= '</div>';
        return $html;
    }

    /**
     * 构建带省略号的页码范围
     */
    private static function buildPageRange(int $current, int $total): array
    {
        $range = [];
        $window = 2; // 当前页前后各显示2页

        $range[] = 1;

        $leftStart = max(2, $current - $window);
        $leftEnd = min($total - 1, $current + $window);

        if ($leftStart > 2) {
            $range[] = '...';
        }

        for ($i = $leftStart; $i <= $leftEnd; $i++) {
            $range[] = $i;
        }

        if ($leftEnd < $total - 1) {
            $range[] = '...';
        }

        if ($total > 1) {
            $range[] = $total;
        }

        return $range;
    }
}