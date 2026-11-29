<?php

namespace app\v3\excel\model;

use think\Model;

/**
 * V3 Excel 解析缓存模型（ao_excel）
 *
 * project 缓存键由 V3 控制器生成，格式为 kid:bucket:{bucket_id}，
 * 与旧版按 token 隔离的缓存互不混用。
 */
class ExcelModel extends Model
{
    protected $table = 'ao_excel';
}
