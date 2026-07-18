<?php
declare(strict_types=1);

return [
    [
        'title' => 'API 地址',
        'name' => 'api_url',
        'type' => 'input',
        'placeholder' => 'https://edu.wdvip.top',
        'tips' => '填写 EDUMailSaaS 网站根地址，也支持直接填写 /api/admin-key/credits/add 完整地址。',
        'required' => true,
    ],
    [
        'title' => '管理员 Key',
        'name' => 'admin_key',
        'type' => 'password',
        'placeholder' => 'edk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        'tips' => '只保存在卡网服务器，不会展示在买家页面。',
        'required' => true,
    ],
    [
        'title' => '充值商品 ID',
        'name' => 'commodity_ids',
        'type' => 'input',
        'placeholder' => '例如：12,15',
        'tips' => '填写要启用自动充值的 ACG-Faka 商品数字 ID，多个 ID 用英文逗号分隔。',
        'required' => true,
    ],
    [
        'title' => '请求超时（秒）',
        'name' => 'timeout',
        'type' => 'input',
        'placeholder' => '15',
        'tips' => '允许 3 到 60 秒，网络异常时支付回调会失败并等待重试。',
        'required' => true,
    ],
];
