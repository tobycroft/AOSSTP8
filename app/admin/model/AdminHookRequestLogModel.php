<?php

namespace app\admin\model;

use think\Model;

class AdminHookRequestLogModel extends Model
{
    protected $table = 'ao_hook_request_log';
    protected $autoWriteTimestamp = false;
}
