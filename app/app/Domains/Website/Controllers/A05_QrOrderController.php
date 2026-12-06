<?php

namespace App\Domains\Website\Controllers;

use App\Domains\Shared\DomainController;
use App\Domains\Website\Services\A05_QrOrder\QrOrderService;
use App\Support\OrderItems;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * A05 — Gọi món bằng QR tại bàn.
 *
 * Nhóm 1 (menu, cart, submitOrder, receipt, guestRequest): bản thay thế 1-1 cho CafeController/TableController
 * của luồng công khai /qr/{token}, dùng cùng view guest.*; Pha 3 trỏ route cũ sang đây, KHÔNG đăng ký URI mới.
 * Nhóm 2 (web/a05/...): bổ sung quyền phiên (BR-05), polling trạng thái, hóa đơn theo phiên, QR thanh toán và màn nhân viên.
 */
class A05_QrOrderController extends DomainController
{
    private const GRANT_SESSION_KEY = 'a05.grants';

    private const STAFF_ROLES = ['owner', 'manager', 'cashier', 'waiter'];

    public function __construct(
        private readonly QrOrderService $qr,
    ) {}

    /**
     * A05.01, A05.02, A05.04 — Menu khách tại bàn (thay cho CafeController::menu).
     */
    public function menu(string $token): View
    {
        return view('guest.menu', $this->qr->menu($token));
    }

    /**
     * Giỏ món của khách tại bàn (thay cho CafeController::cart).
     */
    public function cart(string $token): View
    {
        return view('guest.cart', $this->qr->cart($token));
    }

    /**
     * A05.05, A05.06, A05.09 — Gửi lượt gọi món chờ xác nhận (thay cho CafeController::submitOrder).
     */
    public function submitOrder(Request $request, string $token): RedirectResponse|JsonResponse
    {
        $data = $request->validate(OrderItems::rules() + [
            'items.*.unit_price' => 'nullable|integer|min:0',
            'expected_total' => 'nullable|integer|min:0',
        ]);
        $result = $this->qr->submitOrder($token, $data, $this->grantFor($request, $token));

        if ($request->expectsJson()) {
            return response()->json([
                'receipt_url' => route('qr.receipt', $result['receipt_token']),
                'replayed' => $result['replayed'],
            ], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('qr.receipt', $result['receipt_token']);
    }

    /**
     * A05.07, A05.08, A05.10 — Trang theo dõi lượt gọi (thay cho CafeController::receipt).
     */
    public function receipt(string $receipt): View
    {
        return view('guest.receipt', $this->qr->receipt($receipt));
    }

    /**
     * A05.11, A05.12 — Gọi nhân viên / yêu cầu thanh toán (thay cho TableController::guestRequest).
     */
    public function guestRequest(Request $request, string $token): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['type' => 'required|in:call_staff,request_bill']);
        $result = $this->qr->serviceRequest($token, $data['type']);

        if ($request->expectsJson()) {
            return response()->json($result, $result['created'] ? 201 : 200);
        }

        return back()->with('guest_notice', $result['message']);
    }

    /**
     * A05.02, A05.03 — Trạng thái bàn/phiên cho khách (không lộ token, không lộ đơn).
     */
    public function state(string $token): JsonResponse
    {
        return response()->json($this->qr->sessionState($token));
    }

    /**
     * A05.05, A05.15 — Khách nhập mã phiên do nhân viên cấp để có quyền phiên hiện hành.
     */
    public function access(Request $request, string $token): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:12']);
        $grant = $this->qr->grantFromCode($token, $data['code']);
        $this->storeGrant($request, $token, $grant);

        if ($request->expectsJson()) {
            return response()->json(['bill_url' => route('a05.bill', $token)]);
        }

        return redirect()->route('a05.bill', $token);
    }

    /**
     * A05.05 — Link phiên (QR động do nhân viên đưa): lưu quyền phiên rồi mở hóa đơn tạm tính.
     */
    public function join(Request $request, string $token, string $grant): RedirectResponse
    {
        $this->storeGrant($request, $token, $this->qr->validateGrant($token, $grant));

        return redirect()->route('a05.bill', $token);
    }

    /**
     * A05.10 — Hóa đơn tạm tính của bàn, chỉ khi có quyền phiên hiện hành.
     */
    public function bill(Request $request, string $token): View|JsonResponse
    {
        $data = $this->qr->tableBill($token, $this->grantFor($request, $token));

        if ($request->expectsJson()) {
            return response()->json([
                'table' => $data['table']->name,
                'lines' => $data['lines']->map(fn (object $line) => [
                    'name' => $line->name_snapshot, 'size' => $line->size_name_snapshot,
                    'quantity' => (int) $line->quantity, 'line_total' => (int) $line->line_total,
                ])->values(),
                'subtotal' => (int) $data['bill']['subtotal'],
                'discount' => (int) $data['bill']['discount'],
                'net_paid' => (int) $data['bill']['net_paid'],
                'outstanding' => (int) $data['bill']['outstanding'],
            ]);
        }

        return view('website.a05.bill', $data);
    }

    /**
     * A05.07, A05.08 — Polling trạng thái một lượt gọi.
     */
    public function status(string $receipt): JsonResponse
    {
        return response()->json($this->qr->batchStatus($receipt))->header('Cache-Control', 'no-store');
    }

    /**
     * A05.13 — Ảnh VietQR theo số còn phải trả của phiên đang mở.
     */
    public function paymentQr(Request $request, string $receipt): Response|JsonResponse
    {
        $data = $this->qr->paymentQr($receipt);
        if ($request->expectsJson()) {
            return response()->json(['amount' => $data['amount']]);
        }
        $svg = (new SvgWriter)->write(new QrCode(data: $data['payload'], size: 300, margin: 10))->getString();

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store']);
    }

    /**
     * A05.03, A05.05 — Nhân viên xem mã phiên / link phiên để cấp quyền cho khách tại bàn.
     */
    public function staffAccess(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(self::STAFF_ROLES);
        $data = $this->qr->staffAccess($id);

        if ($request->expectsJson()) {
            return response()->json([
                'table' => $data['table']->name,
                'session_id' => $data['session']?->id,
                'session_status' => $data['session']?->status,
                'code' => $data['code'],
                'link' => $data['link'],
                'pending_batches' => $data['pending_batches'],
            ]);
        }

        return view('website.a05.staff_access', $data);
    }

    /**
     * A05.03 — Nhân viên kích hoạt phiên bàn do khách quét QR tạo ra.
     */
    public function activate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::STAFF_ROLES);
        $result = $this->qr->activateSession($id, Auth::id());

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()->route('a05.staff.access', $id)->with('success', $result['activated'] ? 'Đã kích hoạt phiên bàn.' : 'Phiên bàn đã được kích hoạt trước đó.');
    }

    /**
     * A05.15 — Thu hồi link/mã phiên đã cấp (ví dụ nghi có người đặt món từ ngoài quán).
     */
    public function revoke(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::STAFF_ROLES);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $result = $this->qr->revokeAccess($id, Auth::id(), $data['reason']);

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()->route('a05.staff.access', $id)->with('success', 'Đã thu hồi mã phiên cũ và cấp mã mới.');
    }

    private function grantFor(Request $request, string $token): ?string
    {
        $grant = $request->hasSession() ? $request->session()->get(self::GRANT_SESSION_KEY.'.'.sha1($token)) : null;

        return is_string($grant) && $grant !== '' ? $grant : null;
    }

    private function storeGrant(Request $request, string $token, string $grant): void
    {
        $request->session()->put(self::GRANT_SESSION_KEY.'.'.sha1($token), $grant);
    }
}
