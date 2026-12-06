<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Vouchers (SRS E04): owner setup and the public code check.
 */
class VoucherController extends Controller
{
    public function voucher(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'code' => 'required|string|max:40|alpha_dash|unique:marketing_vouchers,code',
            'name' => 'required|string|max:120',
            'type' => 'required|in:fixed,percent',
            'value' => 'required|integer|min:1|max:100000000',
            'min_order' => 'nullable|integer|min:0|max:100000000',
            'usage_limit' => 'nullable|integer|min:1|max:1000000',
            'per_customer_limit' => 'required|integer|min:1|max:100',
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date|after_or_equal:starts_at',
        ]);
        abort_if($data['type'] === 'percent' && $data['value'] > 100, 422, 'Giảm theo phần trăm tối đa là 100%.');
        $data['code'] = strtoupper(str_replace([' ', '-'], ['_', '_'], $data['code']));
        DB::table('marketing_vouchers')->insert($data + [
            'active' => true, 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('crm.voucher_created', 'voucher', 0, ['code' => $data['code']]);

        return back()->with('success', 'Đã tạo mã ưu đãi.');
    }

    public function toggleVoucher(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $voucher = DB::table('marketing_vouchers')->find($id);
        abort_unless($voucher, 404);
        DB::table('marketing_vouchers')->where('id', $id)->update(['active' => ! $voucher->active, 'updated_at' => now()]);

        return back()->with('success', 'Đã cập nhật mã ưu đãi.');
    }

    public function validateVoucher(Request $request): JsonResponse
    {
        $code = strtoupper(trim((string) $request->input('code')));
        $subtotal = max(0, (int) $request->input('subtotal', 0));
        $voucher = DB::table('marketing_vouchers')->where('code', $code)->where('active', true)->first();
        if (! $voucher) {
            return response()->json(['ok' => false, 'message' => 'Mã ưu đãi không tồn tại hoặc đã tạm dừng.'], 404);
        }
        $now = now();
        if (($voucher->starts_at && $now->lt($voucher->starts_at)) || ($voucher->expires_at && $now->gt($voucher->expires_at))) {
            return response()->json(['ok' => false, 'message' => 'Mã ưu đãi chưa bắt đầu hoặc đã hết hạn.'], 422);
        }
        if ($subtotal < (int) $voucher->min_order) {
            return response()->json(['ok' => false, 'message' => 'Đơn hàng chưa đạt giá trị tối thiểu '.number_format((int) $voucher->min_order, 0, ',', '.').' ₫.'], 422);
        }
        $used = DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->count();
        if ($voucher->usage_limit !== null && $used >= (int) $voucher->usage_limit) {
            return response()->json(['ok' => false, 'message' => 'Mã ưu đãi đã hết lượt sử dụng.'], 422);
        }
        $customerId = Auth::guard('customer')->id();
        if ($customerId && DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->where('customer_id', $customerId)->count() >= (int) $voucher->per_customer_limit) {
            return response()->json(['ok' => false, 'message' => 'Bạn đã sử dụng hết số lượt cho phép của mã này.'], 422);
        }
        $discount = $voucher->type === 'percent'
            ? (int) round($subtotal * (int) $voucher->value / 100)
            : (int) $voucher->value;
        $discount = min($subtotal, $discount);

        return response()->json(['ok' => true, 'code' => $voucher->code, 'discount' => $discount]);
    }
}
