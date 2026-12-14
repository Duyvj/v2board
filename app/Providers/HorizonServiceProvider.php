<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function authorization(): void
    {
        // V2Board uses signed API sessions rather than Laravel's web guard.
        // Only the admin middleware sets this server-side request attribute.
        Horizon::auth(static fn(Request $request) => $request->attributes->get('v2board_admin') === true);
    }
}
