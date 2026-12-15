<?php

use app\http\middleware\Check;
use app\http\middleware\ParamFilter;
use think\facade\Route;

Route::get('six-distribution/invite/:code', '\\addon\\six_distribution\\controller\\InviteController@invite')
    ->completeMatch()
    ->append(['_plugin' => 'six_distribution', '_controller' => 'invite', '_action' => 'invite'])
    ->middleware(ParamFilter::class)
    ->middleware(Check::class);
