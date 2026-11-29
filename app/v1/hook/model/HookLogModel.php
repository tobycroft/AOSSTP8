<?php

namespace app\v1\hook\model;

use think\Model;

class HookLogModel extends Model
{
    protected $table = 'ao_hook_log';

    // ao_hook_log 的时间列是 date（写入时显式赋值），不是 create_time/update_time。
    // 关闭自动时间戳，避免 fields_strict 下插入不存在的 create_time 字段导致执行日志写入失败，
    // 进而中断 github()/single() 的 Ret::Success(0,...) 返回。
    protected $autoWriteTimestamp = false;
}