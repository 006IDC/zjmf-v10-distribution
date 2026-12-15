<?php

namespace addon\six_distribution\controller;

use addon\six_distribution\service\Invitations;
use addon\six_distribution\service\Storage;
use app\event\controller\PluginBaseController;

class InviteController extends PluginBaseController
{
    public function invite()
    {
        if (Storage::enabled()) {
            $code = $this->request->param('code');
            if (is_string($code)) {
                Invitations::remember($code);
            }
        }

        return redirect('/regist.htm');
    }
}
