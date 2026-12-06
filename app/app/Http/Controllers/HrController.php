<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

class HrController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner']);

        return redirect(Route::has('d06.index') ? route('d06.index') : route('admin.business'));
    }
}
