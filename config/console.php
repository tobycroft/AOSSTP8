<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        \app\command\MigrateHookRequestLog::class,
        \app\command\MigrateHookTlsVerify::class,
    ],
];
