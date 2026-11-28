<?php

namespace app\v1\hook\controller;

use app\v1\hook\model\HookLogModel;
use app\v1\hook\model\HookModel;
use BaseController\CommonController;
use Input;
use Net;
use Ret;

class push extends CommonController
{
    public function single()
    {
        $tag = Input::Get("tag");
        $param = Input::Get("param", false);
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
                        if (!empty($param)) {
                            $query['param'] = $param;
                        } else {
                            if (empty($datum['param'])) {
                                $query['param'] = $datum['remark'];
                            }
                            if (empty($datum['param'])) {
                                $query['param'] = $tag;
                            }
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
                            'success' => false,
                            'url' => $path . '?' . http_build_query($query),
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
                            'success' => false,
                            'url' => $datum['full_url'],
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

    //http://upload.tuuz.cc:8000/v1/hook/push/github
    //http://upload.tuuz.cc:8000/github
    public function github()
    {
        $in = Input::Post('payload');
        $payload = json_decode($in, 1);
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
//                            $status[$datum['remark']] = 'success';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'success' => true,
                                'url' => $path . '?' . http_build_query($query),
                                'recv' => $ret,
                            ]);
                        } else {
                            $status[$datum['remark']] = 'fail';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'success' => false,
                                'url' => $path . '?' . http_build_query($query),
                                'recv' => $ret,
                            ]);
                        }
                        break;

                    default:
                        $ret = Net::PostJson($datum['full_url']);
                        $rets[$datum['remark']] = $ret;
                        if ($ret) {
//                            $status[$datum['remark']] = 'success';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'success' => true,
                                'url' => $datum['full_url'],
                                'recv' => $ret,
                            ]);
                        } else {
                            $status[$datum['remark']] = 'fail';
                            HookLogModel::create([
                                'tag' => $datum['tag'],
                                'remark' => $datum['remark'],
                                'success' => false,
                                'url' => $datum['full_url'],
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