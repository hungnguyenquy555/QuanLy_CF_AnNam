<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

class NotificationController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner', 'cashier', 'barista']);

        return redirect(Route::has('f03.index') ? route('f03.index') : route('admin.system'));
    }
}
