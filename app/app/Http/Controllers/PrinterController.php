<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\LanPrinter;
use App\Domains\Pos\Services\B05_Invoice\PrinterException;
use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Support\ShopSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PrinterController extends Controller
{
    /**
     * Save which network printer the shop uses and what it does by itself.
     */
    public function update(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $data = $request->validate([
            'printer_enabled' => 'required|in:0,1',
            'printer_host' => ['nullable', 'required_if:printer_enabled,1', 'string', 'max:15', function (string $attribute, mixed $value, Closure $fail): void {
                if (! LanPrinter::validHost((string) $value)) {
                    $fail('Địa chỉ máy in phải là IP trong mạng quán, ví dụ 192.168.1.50.');
                }
            }],
            'printer_port' => 'required|integer|min:1|max:65535',
            'printer_paper_mm' => 'required|in:58,80',
            'printer_auto_receipt' => 'required|in:0,1',
            'printer_auto_ticket' => 'required|in:0,1',
            'printer_open_drawer' => 'required|in:0,1',
        ], ['printer_host.required_if' => 'Nhập địa chỉ IP của máy in trước khi bật.']);
        $changes = ShopSettings::save($data);
        if ($changes !== []) {
            $this->audit('printer.settings_updated', 'settings', 0, $changes);
        }

        return redirect()->to(route('admin.settings').'#printer')->with('success', 'Đã lưu cài đặt máy in.');
    }

    public function test(Request $request, ReceiptPrinter $printer): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $back = redirect()->to(route('admin.settings').'#printer');
        $openDrawer = $request->boolean('open_drawer');
        try {
            $printer->printTest($openDrawer);
        } catch (PrinterException $error) {
            return $back->with('warning', $error->getMessage());
        }
        $this->audit('printer.tested', 'settings', 0, ['open_drawer' => $openDrawer]);

        return $back->with('success', 'Đã gửi phiếu in thử tới máy in.');
    }

    /**
     * Print an order again, or its provisional bill, on the network printer.
     */
    public function printOrder(Request $request, ReceiptPrinter $printer, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(['request_key' => 'required|uuid']);
        abort_unless(DB::table('orders')->where('id', $id)->exists(), 404);
        abort_unless(LanPrinter::enabled(), 409, 'Máy in chưa được bật trong Cấu hình quán.');
        try {
            $printer->printOrder($id, $data['request_key']);
        } catch (PrinterException $error) {
            return back()->with('warning', $error->getMessage());
        }
        $this->audit('printer.receipt_printed', 'order', $id);

        return back()->with('success', 'Đã gửi phiếu tới máy in.');
    }

    /**
     * Print the bar ticket of one batch again.
     */
    public function printTicket(Request $request, ReceiptPrinter $printer, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier', 'barista']);
        $data = $request->validate(['request_key' => 'required|uuid']);
        abort_unless(DB::table('order_batches')->where('id', $id)->where('status', 'confirmed')->exists(), 404);
        abort_unless(LanPrinter::enabled(), 409, 'Máy in chưa được bật trong Cấu hình quán.');
        try {
            $printer->printTicket($id, $data['request_key']);
        } catch (PrinterException $error) {
            return back()->with('warning', $error->getMessage());
        }
        $this->audit('printer.ticket_printed', 'order_batch', $id);

        return back()->with('success', 'Đã gửi phiếu pha chế tới máy in.');
    }
}
