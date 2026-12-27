<?php

namespace App\Providers;

use App\Http\Middleware\Admin;
use Illuminate\Http\Request;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function authorization(): void
    {
        Horizon::auth(static fn (Request $request): bool =>
            $request->attributes->get(Admin::class) === true
        );
    }
}
