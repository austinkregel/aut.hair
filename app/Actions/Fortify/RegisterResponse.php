<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Http\Responses\RegisterResponse as FortifyRegisterResponse;

class RegisterResponse extends FortifyRegisterResponse
{
    use LeavesForIntendedUrl;
}
