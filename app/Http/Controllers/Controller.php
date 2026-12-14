<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;

// Route middleware is declared on the routes. Laravel can list them without
// constructing controllers that need a live node or Telegram request.
abstract class Controller
{
    use DispatchesJobs, ValidatesRequests;
}
