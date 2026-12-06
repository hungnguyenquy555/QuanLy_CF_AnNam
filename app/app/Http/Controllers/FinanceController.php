<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

class FinanceController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner']);

        return redirect(Route::has('d08.index') ? route('d08.index') : route('admin.business'));
    }
}
