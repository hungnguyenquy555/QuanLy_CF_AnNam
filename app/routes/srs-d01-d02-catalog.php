<?php

// Routes for one SRS work package (srs-d01-d02-catalog). Staff and owner routes go in the group below;
// public website routes, if any, go outside it. Required from routes/web.php.

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', EnsureOwnerTwoFactor::class])->group(function () {
    //
});