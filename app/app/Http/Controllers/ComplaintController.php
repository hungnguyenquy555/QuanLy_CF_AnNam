<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

class ComplaintController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);

        return redirect(Route::has('e06.index') ? route('e06.index') : route('admin.website'));
    }
}
