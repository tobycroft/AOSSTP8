<?php

namespace app\index\controller;

use BaseController\CommonController;
use think\facade\View;

class Index extends CommonController
{
    public function index()
    {
        View::assign([
            'title' => 'AOSS 私有平台',
        ]);

        return response(View::fetch('index/index'));
    }

    public function indexEn()
    {
        View::assign([
            'title' => 'AOSS Private Platform',
        ]);

        return response(View::fetch('index/index_en'));
    }
}