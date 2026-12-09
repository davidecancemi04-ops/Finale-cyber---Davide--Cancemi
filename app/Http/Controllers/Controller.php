<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    // Bonus 5 - abilita $this->authorize() nei controller
    use AuthorizesRequests;
}
