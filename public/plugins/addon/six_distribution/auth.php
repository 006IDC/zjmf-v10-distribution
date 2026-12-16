<?php

$controller = 'addon\\six_distribution\\controller\\CenterController::';
return [[
    'title' => 'auth_six_basic',
    'url' => '',
    'child' => [
        ['title' => 'auth_six_basic_staff', 'url' => '', 'auth_rule' => [$controller . 'overview', $controller . 'withdraw']],
        ['title' => 'auth_six_basic_settings', 'url' => '', 'auth_rule' => [$controller . 'overview', $controller . 'manage', $controller . 'lookup']],
        ['title' => 'auth_six_basic_finance', 'url' => '', 'auth_rule' => [$controller . 'overview', $controller . 'review']],
    ],
]];
