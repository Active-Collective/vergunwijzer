<?php

namespace App\Providers;

use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Horizon::auth(function ($request) {
            return $request->user()?->hasRole('super_admin') ?? false;
        });
    }

    protected function gate(): void
    {
        // Gate wordt overschreven door Horizon::auth() hierboven
    }
}
