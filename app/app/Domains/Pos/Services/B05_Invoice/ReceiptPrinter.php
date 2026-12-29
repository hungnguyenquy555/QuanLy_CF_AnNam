<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\ReceiptData;
use App\Support\ShopSettings;
use App\Support\VietQr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * B05.03: prints receipts on the shop's network printer and opens the cash drawer. Every attempt is a print_jobs row.
 */
final class ReceiptPrinter
{
    public function __construct(private readonly LanPrinter $printer) {}

    /**
     * Call inside the payment transaction: printing waits for the commit, so a rolled back payment prints nothing.
     */
    public static function queueAfterPayment(int $paymentId): void
    {
        DB::afterCommit(static fn () => app(self::class)->afterPayment($paymentId));
    }

    /**
     * Money is already recorded here, so nothing may fail the request: a printer problem only becomes a warning.
     */
    public function afterPayment(int $paymentId): void
    {
        try {
            if (! LanPrinter::enabled()) {
                return;
            }
            $payment = DB::table('payments')->where('id', $paymentId)->where('status', 'succeeded')->first();
            $order = $payment ? DB::table('orders')->find($payment->order_id) : null;
            if (! $order) {
                return;
            }
            $openDrawer = ShopSettings::get('printer_open_drawer') === '1' && $payment->method === 'cash';
            $printReceipt = ShopSettings::get('printer_auto_receipt') === '1'
                && OrderLedger::summary($order)['outstanding'] === 0
                && ! $this->alreadyDelivered($order);
            if ($openDrawer || $printReceipt) {
                $this->run('pay-'.$paymentId, $printReceipt ? 'receipt' : 'drawer', (int) $order->id, $openDrawer, $printReceipt);
            }
        } catch (Throwable $error) {
            if (! $error instanceof PrinterException) {
                report($error);
            }
            $this->warn($error instanceof PrinterException ? $error->getMessage() : 'Phần in phiếu gặp lỗi.');
        }
    }

    /**
     * Print an order's receipt (or provisional bill) on request.
     *
     * @throws PrinterException
     */
    public function printOrder(int $orderId, string $requestKey): void
    {
        $this->run('order-'.$requestKey, 'receipt_reprint', $orderId, false, true);
    }

    /**
     * @throws PrinterException
     */
    public function printTest(bool $openDrawer): void
    {
        $paper = self::paperMm();
        $image = (new ReceiptImage($paper))
            ->text(mb_strtoupper(ShopSettings::get('shop_name')), bold: true, center: true, scale: 1.3)
            ->text('PHIẾU IN THỬ', center: true)->rule()
            ->pair('2 × Cà phê kem muối', '70.000 ₫', boldAmount: true)
            ->pair('1 × Trà đào cam sả', '43.000 ₫', boldAmount: true)->rule()
            ->pair('Tổng cộng', '113.000 ₫', bold: true, scale: 1.2)->rule()
            ->text('Khổ giấy '.$paper.' mm · '.now()->format('d/m/Y H:i'), center: true)
            ->text('Đọc rõ dấu tiếng Việt và không bị cắt hai bên là máy in đã sẵn sàng.', center: true);
        $this->printer->send($openDrawer, $image->toEscPos());
    }

    /**
     * Paper width chosen on the settings page, also used by the browser print pages.
     */
    public static function paperMm(): int
    {
        return ShopSettings::int('printer_paper_mm') === 58 ? 58 : 80;
    }

    public function receipt(int $orderId): ReceiptImage
    {
        $data = ReceiptData::find($orderId);
        if ($data === null) {
            throw new PrinterException('Không tìm thấy đơn cần in.');
        }
        ['order' => $order, 'summary' => $summary, 'receiptShop' => $shop] = $data;
        $money = static fn (int|string|null $amount): string => number_format((int) $amount, 0, ',', '.').' ₫';
        $paid = $order->status === 'completed' || ($summary['outstanding'] === 0 && $data['payments']->isNotEmpty());

        $image = (new ReceiptImage(self::paperMm()))->text(mb_strtoupper($shop['shop_name']), bold: true, center: true, scale: 1.3);
        if (($shop['shop_address'] ?? '') !== '') {
            $image->text($shop['shop_address'], center: true);
        }
        if (($shop['shop_phone'] ?? '') !== '') {
            $image->text('ĐT: '.$shop['shop_phone'], center: true);
        }
        $image->gap(6)->text($paid ? 'HÓA ĐƠN THANH TOÁN' : 'PHIẾU TẠM TÍNH', bold: true, center: true);
        if ($order->is_demo) {
            $image->text('DỮ LIỆU MẪU — KHÔNG DÙNG THU TIỀN', bold: true, center: true);
        }
        $image->rule()->text($order->place, bold: true, scale: 1.2)
            ->text(($data['receiptNumber'] ?? ($paid ? 'Đã thu tiền' : 'Tạm tính')).' · Đơn #'.$order->id)
            ->text(Carbon::parse($data['issuedAt'] ?? now())->format('d/m/Y H:i'))->rule();
        foreach ($data['items'] as $item) {
            $image->pair($item->quantity.' × '.$item->name_snapshot.($item->size_name_snapshot ? ' · '.$item->size_name_snapshot : ''), $money($item->line_total), boldAmount: true);
            foreach (json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping) {
                $image->text('+ '.$topping['name'], scale: 0.85);
            }
            $options = OrderItems::optionsLabel($item->options_snapshot ?? null);
            if ($options) {
                $image->text($options, scale: 0.85);
            }
            $image->gap(6);
        }
        $image->rule();
        if ($summary['discount'] > 0) {
            $image->pair('Tiền món', $money($summary['subtotal']))->pair('Giảm giá', '−'.$money($summary['discount']));
        }
        if (($summary['delivery_fee'] ?? 0) > 0) {
            $image->pair('Phí giao hàng', $money($summary['delivery_fee']));
        }
        $image->pair('Tổng cộng', $money($summary['payable']), bold: true, scale: 1.2);
        foreach ($data['payments'] as $payment) {
            $image->pair(PaymentCollectionService::METHOD_LABELS[$payment->method] ?? 'Đã thu', $money($payment->amount));
            if ($payment->method === 'cash' && $payment->tendered) {
                $image->text('Khách đưa '.$money($payment->tendered).' · thối '.$money($payment->change_given), scale: 0.85);
            }
        }
        foreach ($data['refunds'] as $refund) {
            $image->pair('Hoàn tiền', '−'.$money($refund->amount));
        }
        $image->pair('Còn lại', $money($summary['outstanding']), boldAmount: true);
        if ($order->status === 'open' && ! $order->is_demo && $summary['outstanding'] > 0 && VietQr::isConfigured()) {
            $image->rule()->text('Quét mã để chuyển khoản', bold: true, center: true)
                ->qr(VietQr::payload($summary['outstanding'], VietQr::note($order)))
                ->text($shop['bank_name'].' · '.$shop['bank_account_number'], center: true)
                ->text($shop['bank_account_name'], center: true)
                ->text('Nội dung: '.VietQr::note($order), center: true);
        }
        if (($shop['receipt_footer'] ?? '') !== '') {
            $image->rule()->text($shop['receipt_footer'], center: true);
        }

        return $image;
    }

    /**
     * Record the job, do it once, and keep the outcome. A repeated key (double click) prints nothing more.
     */
    private function run(string $jobKey, string $type, int $orderId, bool $openDrawer, bool $printReceipt): void
    {
        $fresh = DB::table('print_jobs')->insertOrIgnore([
            'job_key' => $jobKey, 'printer_name' => ShopSettings::get('printer_host'), 'job_type' => $type,
            'reference_type' => 'order', 'reference_id' => $orderId, 'paper_mm' => self::paperMm(),
            'status' => 'queued', 'attempts' => 1, 'payload' => json_encode(['open_drawer' => $openDrawer, 'print' => $printReceipt]),
            'created_by' => auth('web')->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($fresh === 0) {
            return;
        }
        $error = null;
        $document = null;
        try {
            $document = $printReceipt ? $this->receipt($orderId)->toEscPos() : null;
        } catch (Throwable $problem) {
            $error = $problem;
        }
        try {
            // The drawer still opens when only drawing the receipt went wrong.
            if ($openDrawer || $document !== null) {
                $this->printer->send($openDrawer, $document);
            }
        } catch (PrinterException $problem) {
            $error ??= $problem;
        }
        DB::table('print_jobs')->where('job_key', $jobKey)->update([
            'status' => $error === null ? 'printed' : 'failed',
            'last_error' => $error?->getMessage(), 'updated_at' => now(),
        ]);
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Cash a courier brings back: the guest left long ago, only the drawer has to open.
     */
    private function alreadyDelivered(object $order): bool
    {
        return $order->channel === 'delivery'
            && DB::table('deliveries')->where('order_id', $order->id)->where('cod_received', '>', 0)->exists();
    }

    private function warn(string $message): void
    {
        if (request()->hasSession()) {
            session()->flash('warning', 'Đã ghi nhận tiền, nhưng chưa in được phiếu hoặc mở két. '.$message.' Có thể in lại ở trang chi tiết đơn.');
        }
    }
}
