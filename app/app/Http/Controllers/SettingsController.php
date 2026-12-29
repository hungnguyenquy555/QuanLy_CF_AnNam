<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\LanPrinter;
use App\Domains\Pos\Services\B05_Invoice\ReceiptImage;
use App\Support\ShopMailbox;
use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use App\Support\VietQr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $this->role(['owner']);
        $guestBase = ShopNetwork::guestBase();

        return view('admin.settings', [
            'settings' => ShopSettings::all(),
            'network' => [
                'base' => $guestBase,
                'lanIp' => ShopNetwork::lanIp(),
                'savedIp' => (string) config('app.lan_ip'),
                'appUrl' => ShopNetwork::appUrl(),
                'port' => ShopNetwork::port(),
                'inDocker' => ShopNetwork::inDocker(),
                'current' => ShopNetwork::current($request),
                'loginUrl' => ShopNetwork::url(route('login', [], false)),
                'loginQr' => ShopNetwork::qrSvg(ShopNetwork::url(route('login', [], false))),
            ],
            'printerReady' => LanPrinter::enabled(),
            'printerCanDraw' => ReceiptImage::supported(),
            'lastPrint' => DB::table('print_jobs')->whereIn('status', ['printed', 'failed'])->orderByDesc('id')->first(['status', 'last_error', 'updated_at']),
            'mailbox' => [
                'ready' => ShopMailbox::configured(),
                'address' => ShopMailbox::savedAddress(),
                'serverFrom' => (string) config('mail.from.address'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $data = $request->validate([
            'shop_name' => 'required|string|max:80',
            'shop_address' => 'nullable|string|max:200',
            'shop_phone' => 'nullable|string|max:30',
            'opening_hours' => 'nullable|string|max:200',
            'receipt_footer' => 'nullable|string|max:200',
            'bank_bin' => ['nullable', Rule::in(array_keys(VietQr::BANKS))],
            'bank_account_number' => 'nullable|string|max:30|regex:/^[0-9 ]*$/',
            'bank_account_name' => 'nullable|string|max:80',
            'cashier_discount_limit' => 'required|integer|min:0|max:100',
            'kds_warn_minutes' => 'required|integer|min:1|max:120',
            'member_card_price' => 'sometimes|required|integer|min:0|max:100000000',
            'member_card_days' => 'sometimes|required|integer|min:1|max:3650',
            'member_card_daily_discount' => 'sometimes|required|integer|min:0|max:10000000',
            'attendance_qr_seconds' => 'sometimes|required|integer|min:15|max:600',
            'attendance_allowed_ips' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/^[0-9a-fA-F:., ]*$/'],
            'require_staff_email_verification' => 'sometimes|in:0,1',
            'qr_base_mode' => 'nullable|in:auto,custom',
            'qr_base_url' => 'nullable|required_if:qr_base_mode,custom|url:http,https|max:200',
        ], [
            'bank_account_number.regex' => 'Số tài khoản chỉ gồm chữ số.',
            'attendance_allowed_ips.regex' => 'Danh sách IP chỉ gồm số, dấu chấm và dấu phẩy, ví dụ 192.168.1.',
            'qr_base_url.required_if' => 'Nhập địa chỉ mà điện thoại sẽ mở, ví dụ http://192.168.1.10:8000.',
            'qr_base_url.url' => 'Địa chỉ phải bắt đầu bằng http:// hoặc https://, ví dụ http://192.168.1.10:8000.',
        ]);
        $data['qr_base_mode'] ??= 'auto';
        $data['qr_base_url'] = rtrim((string) ($data['qr_base_url'] ?? ''), '/');
        $data['bank_bin'] ??= '';
        $data['bank_name'] = VietQr::BANKS[$data['bank_bin']] ?? '';
        $changes = ShopSettings::save($data);
        if ($changes !== []) {
            $this->audit('settings.updated', 'settings', 0, $changes);
        }

        return back()->with('success', 'Đã lưu cấu hình quán.');
    }
}
