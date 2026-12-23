<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

/**
 * The old address of the notifications, kept so bookmarks still work.
 */
class NotificationController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('f03.index');
    }
}
