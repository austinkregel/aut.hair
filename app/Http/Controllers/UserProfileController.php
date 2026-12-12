<?php

namespace App\Http\Controllers;

use App\Services\Agent;
use Laravel\Jetstream\Http\Controllers\Inertia\UserProfileController as JetstreamUserProfileController;

class UserProfileController extends JetstreamUserProfileController
{
    /**
     * @param  object  $session
     */
    protected function createAgent($session): Agent
    {
        return tap(new Agent, fn (Agent $agent) => $agent->setUserAgent($session->user_agent));
    }
}
