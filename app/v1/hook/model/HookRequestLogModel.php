<?php

namespace app\v1\hook\model;

use think\Model;

class HookRequestLogModel extends Model
{
    protected $table = 'ao_hook_request_log';
    protected $autoWriteTimestamp = false;
}
