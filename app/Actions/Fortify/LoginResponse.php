<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Http\Responses\LoginResponse as FortifyLoginResponse;

class LoginResponse extends FortifyLoginResponse
{
    use LeavesForIntendedUrl;
}
