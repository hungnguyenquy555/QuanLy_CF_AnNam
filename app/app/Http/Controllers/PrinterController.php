<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\LanPrinter;
use App\Domains\Pos\Services\B05_Invoice\PrinterException;
use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

        return $this->backToCard()->with('success', 'Đã lưu cài đặt máy in.');
    }

    /**
     * Look for the printer in the shop network and fill in its address. Nothing is saved until the owner says so.
     */
    public function find(LanPrinter $printer): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $ownIp = ShopNetwork::lanIp();
        if ($ownIp === null) {
            return $this->backToCard()->with('warning', 'Máy chủ chưa vào mạng của quán nên chưa tìm được máy in.');
        }
        $hosts = $printer->search($ownIp, LanPrinter::PORT);
        if ($hosts === []) {
            return $this->backToCard()->with('warning', 'Chưa thấy máy in nào trong mạng '.Str::beforeLast($ownIp, '.').'.x. Kiểm tra 3 điều ngay dưới nút Tìm máy in rồi bấm tìm lại.');
        }
        $others = count($hosts) > 1 ? ' Còn thấy '.implode(', ', array_slice($hosts, 1)).': nếu in thử không ra giấy thì nhập địa chỉ đó.' : '';

        return $this->backToCard()->withInput(['printer_host' => $hosts[0], 'printer_port' => LanPrinter::PORT, 'printer_enabled' => '1'])
            ->with('success', "Đã thấy máy in ở {$hosts[0]} và điền sẵn bên dưới. Bấm Lưu máy in, rồi bấm In phiếu thử.{$others}");
    }

    public function test(Request $request, ReceiptPrinter $printer): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $back = $this->backToCard();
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

    /**
     * The printer card sits far down the settings page, so it shows the outcome itself.
     */
    private function backToCard(): RedirectResponse
    {
        return redirect()->to(route('admin.settings').'#printer')->with('printer_card', true);
    }
}
