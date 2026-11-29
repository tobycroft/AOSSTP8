<?php
// +----------------------------------------------------------------------
// | 应用设置
// +----------------------------------------------------------------------

return [
    // 应用地址
    'app_host'         => env('APP_HOST', ''),
    // 应用的命名空间
    'app_namespace'    => '',
    // 是否启用路由
    'with_route'       => true,
    // 默认应用
    'default_app'      => 'index',
    // 默认时区
    'default_timezone' => 'Asia/Shanghai',

    // 应用映射（自动多应用模式有效）
    'app_map'          => [],
    // 域名绑定（自动多应用模式有效）
    'domain_bind'      => [],
    // 禁止URL访问的应用列表（自动多应用模式有效）
    'deny_app_list'    => [],

    // 异常页面的模板文件
    'exception_tmpl'   => app()->getThinkPath() . 'tpl/think_exception.tpl',

    // 错误显示信息,非调试模式有效
    'error_message'    => '页面错误！请稍后再试～',
    // 显示错误信息：由 .env 的 APP_SHOW_ERROR_MSG 决定，缺省关闭。
    // 开启后异常页会输出异常消息（含文件路径等细节），生产环境必须为 false。
    // 注意：APP_DEBUG=true 时 TP 会直接走调试渲染、绕过此开关，生产同样必须关闭。
    'show_error_msg'   => (bool)env('APP_SHOW_ERROR_MSG', false),

    // 后台登录 token 服务端有效期（秒），最小 60 秒
    'admin_token_ttl'  => max(60, (int)env('ADMIN_TOKEN_TTL', 86400)),

    // 门户登录 token 服务端有效期（秒），最小 60 秒
    'user_token_ttl'   => max(60, (int)env('USER_TOKEN_TTL', 86400)),
];
