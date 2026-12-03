<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner two-factor sign-in
    |--------------------------------------------------------------------------
    |
    | When enabled, an owner account must set up an authenticator app before it
    | can open staff or admin pages. On by default in production.
    |
    */

    'require_owner_2fa' => (bool) env('CAFE_REQUIRE_OWNER_2FA', env('APP_ENV') === 'production'),

];
