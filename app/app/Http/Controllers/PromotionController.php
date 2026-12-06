<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

class PromotionController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner']);

        return redirect(Route::has('e03.index') ? route('e03.index') : route('admin.crm'));
    }
}
