<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\ReceiptData;
use App\Support\ShopSettings;
use App\Support\TicketData;
use App\Support\VietQr;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * B05.03: prints receipts and bar tickets on the shop's network printer and opens the cash drawer. Every attempt is a print_jobs row.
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
                $this->run('pay-'.$paymentId, $printReceipt ? 'receipt' : 'drawer', 'order', (int) $order->id, $openDrawer, $printReceipt ? fn (): ReceiptImage => $this->receipt((int) $order->id) : null);
            }
        } catch (Throwable $error) {
            if (! $error instanceof PrinterException) {
                report($error);
            }
            $this->warn('Đã ghi nhận tiền, nhưng chưa in được phiếu hoặc mở két. '.($error instanceof PrinterException ? $error->getMessage() : 'Phần in phiếu gặp lỗi.').' Có thể in lại ở trang chi tiết đơn.');
        }
    }

    /**
     * Call inside the transaction that sends dishes to the bar: the ticket prints once, after the commit.
     */
    public static function queueTicket(int $batchId): void
    {
        DB::afterCommit(static fn () => app(self::class)->afterSend($batchId));
    }

    /**
     * The dishes are already on the bar screen here, so a printer problem only becomes a warning.
     */
    public function afterSend(int $batchId): void
    {
        try {
            if (LanPrinter::enabled() && ShopSettings::get('printer_auto_ticket') === '1') {
                $this->run('ticket-'.$batchId, 'ticket', 'order_batch', $batchId, false, fn (): ReceiptImage => $this->ticket($batchId));
            }
        } catch (Throwable $error) {
            if (! $error instanceof PrinterException) {
                report($error);
            }
            $this->warn(self::ticketWarning($error instanceof PrinterException ? $error->getMessage() : null));
        }
    }

    /**
     * What to tell the cashier when the ticket of a batch did not come out, for screens that answer with JSON.
     */
    public static function ticketProblem(int $batchId): ?string
    {
        $job = DB::table('print_jobs')->where('job_key', 'ticket-'.$batchId)->where('status', 'failed')->first(['last_error']);

        return $job ? self::ticketWarning($job->last_error) : null;
    }

    private static function ticketWarning(?string $reason): string
    {
        return 'Món đã gửi đến pha chế, nhưng chưa in được phiếu. '.($reason ?? 'Phần in phiếu gặp lỗi.').' Có thể in lại ở trang chi tiết đơn.';
    }

    /**
     * Print a bar ticket on request.
     *
     * @throws PrinterException
     */
    public function printTicket(int $batchId, string $requestKey): void
    {
        $this->run('ticket-'.$requestKey, 'ticket_reprint', 'order_batch', $batchId, false, fn (): ReceiptImage => $this->ticket($batchId));
    }

    /**
     * Carry out a job created on the invoice screen; a job already handled is left alone.
     *
     * @throws PrinterException
     */
    public function printInvoiceJob(int $jobId, int $orderId): void
    {
        $claimed = DB::table('print_jobs')->where('id', $jobId)->where('status', 'queued')->where('attempts', 0)
            ->update(['attempts' => 1, 'printer_name' => ShopSettings::get('printer_host'), 'paper_mm' => self::paperMm(), 'updated_at' => now()]);
        if ($claimed === 1) {
            $this->deliver($jobId, false, fn (): ReceiptImage => $this->receipt($orderId));
        }
    }

    /**
     * Print an order's receipt (or provisional bill) on request.
     *
     * @throws PrinterException
     */
    public function printOrder(int $orderId, string $requestKey): void
    {
        $this->run('order-'.$requestKey, 'receipt_reprint', 'order', $orderId, false, fn (): ReceiptImage => $this->receipt($orderId));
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
     * The bar ticket: large dish names, options and notes, no prices.
     */
    public function ticket(int $batchId): ReceiptImage
    {
        $data = TicketData::find($batchId);
        if ($data === null) {
            throw new PrinterException('Không tìm thấy lượt gọi cần in.');
        }
        ['batch' => $batch, 'items' => $items] = $data;
        $image = (new ReceiptImage(self::paperMm()))
            ->text('PHIẾU PHA CHẾ', bold: true, center: true, scale: 1.2)->rule()
            ->text($batch->place, bold: true, scale: 1.5)
            ->text('Lượt gọi #'.$batch->id.' · '.Carbon::parse($batch->created_at)->format('H:i d/m/Y'))->rule();
        foreach ($items as $item) {
            $image->text($item->quantity.' × '.$item->name_snapshot.($item->size_name_snapshot ? ' · '.$item->size_name_snapshot : ''), bold: true, scale: 1.25);
            foreach (json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping) {
                $image->text('+ '.$topping['name']);
            }
            $options = OrderItems::optionsLabel($item->options_snapshot ?? null);
            if ($options) {
                $image->text($options, bold: true);
            }
            if ($item->note) {
                $image->text('Ghi chú: '.$item->note, bold: true);
            }
            $image->gap(10);
        }

        return $image->rule()->text('Tổng '.$items->sum('quantity').' món', center: true);
    }

    /**
     * Record the job, do it once, and keep the outcome. A repeated key (double click) prints nothing more.
     *
     * @param  (Closure(): ReceiptImage)|null  $draw  null only opens the drawer
     */
    private function run(string $jobKey, string $type, string $referenceType, int $referenceId, bool $openDrawer, ?Closure $draw): void
    {
        $fresh = DB::table('print_jobs')->insertOrIgnore([
            'job_key' => $jobKey, 'printer_name' => ShopSettings::get('printer_host'), 'job_type' => $type,
            'reference_type' => $referenceType, 'reference_id' => $referenceId, 'paper_mm' => self::paperMm(),
            'status' => 'queued', 'attempts' => 1, 'payload' => json_encode(['open_drawer' => $openDrawer, 'print' => $draw !== null]),
            'created_by' => auth('web')->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($fresh === 1) {
            $this->deliver((int) DB::table('print_jobs')->where('job_key', $jobKey)->value('id'), $openDrawer, $draw);
        }
    }

    /**
     * @param  (Closure(): ReceiptImage)|null  $draw
     */
    private function deliver(int $jobId, bool $openDrawer, ?Closure $draw): void
    {
        $error = null;
        $document = null;
        try {
            $document = $draw ? $draw()->toEscPos() : null;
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
        DB::table('print_jobs')->where('id', $jobId)->update([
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
        if (request()->hasSession() && ! request()->expectsJson()) {
            session()->flash('warning', $message);
        }
    }
}
