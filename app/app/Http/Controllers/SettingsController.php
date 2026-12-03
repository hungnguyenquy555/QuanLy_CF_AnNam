<?php

namespace App\Http\Controllers;

use App\Support\ShopSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(): View
    {
        $this->role(['owner']);

        return view('admin.settings', ['settings' => ShopSettings::all()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'shop_name' => 'required|string|max:80',
            'shop_address' => 'nullable|string|max:200',
            'shop_phone' => 'nullable|string|max:30',
            'opening_hours' => 'nullable|string|max:200',
            'receipt_footer' => 'nullable|string|max:200',
            'bank_name' => 'nullable|string|max:80',
            'bank_account_number' => 'nullable|string|max:30|regex:/^[0-9 ]*$/',
            'bank_account_name' => 'nullable|string|max:80',
            'cashier_discount_limit' => 'required|integer|min:0|max:100',
            'kds_warn_minutes' => 'required|integer|min:1|max:120',
        ], ['bank_account_number.regex' => 'Số tài khoản chỉ gồm chữ số.']);
        $changes = ShopSettings::save($data);
        if ($changes !== []) {
            $this->audit('settings.updated', 'settings', 0, $changes);
        }

        return back()->with('success', 'Đã lưu cấu hình quán.');
    }
}
