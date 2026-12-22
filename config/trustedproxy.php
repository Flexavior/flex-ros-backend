<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Leave empty for local `php artisan serve`. On Render (or any reverse
    | proxy), set TRUSTED_PROXIES=* so login rate limits use the client IP
    | from X-Forwarded-For rather than the load balancer.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
