<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\RbacService;
use App\Support\ReceiptSnapshot;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * B05.01, B05.02, B05.05–B05.07, B05.12, B05.15: phát hành phiếu từ snapshot bất biến, tra cứu, gửi email, thay thế, xuất báo cáo.
 * Không ghi đơn/payment/doanh thu: phiếu chỉ đọc ReceiptSnapshot (E2E-23).
 */
final class InvoiceService
{
    public function __construct(private readonly ReceiptTemplateService $templates)
    {
    }

    /**
     * B05.01/B05.02: phát hành phiếu cho đơn đã hoàn tất; gọi lại trả phiếu đang hiệu lực, không tạo trùng.
     *
     * @return array{invoice: object, created: bool}
     */
    public function issueForOrder(int $orderId): array
    {
        return DB::transaction(function () use ($orderId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'completed', 422, 'Chỉ phát hành phiếu cho đơn đã hoàn tất thanh toán.');
            $branchId = (int) ($order->branch_id ?: RbacService::defaultBranchId());
            RbacService::requireBranchAccess($branchId);

            $existing = DB::table('invoices')->where('order_id', $orderId)->where('status', 'issued')->orderBy('id')->first();
            if ($existing) {
                return ['invoice' => $existing, 'created' => false];
            }

            ReceiptSnapshot::capture($orderId);
            $snapshot = DB::table('receipt_snapshots')->where('order_id', $orderId)->first();
            abort_unless($snapshot, 422, 'Đơn chưa có snapshot phiếu để phát hành.');

            $code = DocumentSequenceService::next('HD', $branchId);
            $payload = json_decode((string) $snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
            $payload['receipt_number'] = 'POS-'.str_pad((string) $snapshot->id, 8, '0', STR_PAD_LEFT);
            $payload['invoice_code'] = $code;
            $payload['template'] = $this->templates->snapshotForIssue();

            $id = DB::table('invoices')->insertGetId([
                'invoice_code' => $code,
                'order_id' => $orderId,
                'branch_id' => $branchId,
                'status' => 'issued',
                'payload_snapshot' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'issued_by' => auth('web')->id(),
                'issued_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('invoice.issued', 'invoice', $id, ['invoice_code' => $code, 'order_id' => $orderId], null, null, null, $branchId);

            return ['invoice' => DB::table('invoices')->find($id), 'created' => true];
        });
    }

    public function find(int $id): object
    {
        $invoice = DB::table('invoices')->where('id', $id)->first();
        abort_unless($invoice, 404, 'Không tìm thấy phiếu.');
        if ($invoice->branch_id) {
            RbacService::requireBranchAccess((int) $invoice->branch_id);
        }

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(object $invoice): array
    {
        return json_decode((string) $invoice->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function search(array $filters): LengthAwarePaginator
    {
        return $this->searchQuery($filters)->orderByDesc('i.id')->paginate(20)->withQueryString();
    }

    /**
     * B05.07/B05.15.
     *
     * @param  array<string, mixed>  $filters
     */
    private function searchQuery(array $filters): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->select('i.*', 'o.order_code', 'o.channel');
        $user = auth('web')->user();
        if ($user && ! in_array('owner', RbacService::rolesOf($user), true) && ! empty($user->branch_id)) {
            $query->where(fn ($q) => $q->where('i.branch_id', $user->branch_id)->orWhereNull('i.branch_id'));
        }
        if (! empty($filters['q'])) {
            $term = trim((string) $filters['q']);
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
            $query->where(function ($q) use ($like, $term): void {
                $q->where('i.invoice_code', 'like', $like)->orWhere('o.order_code', 'like', $like);
                if (ctype_digit($term)) {
                    $q->orWhere('i.order_id', (int) $term);
                }
            });
        }
        if (! empty($filters['status'])) {
            $query->where('i.status', $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('i.issued_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('i.issued_at', '<=', $filters['to']);
        }

        return $query;
    }

    /**
     * B05.15: dòng CSV báo cáo hóa đơn.
     *
     * @param  array<string, mixed>  $filters
     * @return list<list<string|int>>
     */
    public function exportRows(array $filters): array
    {
        $rows = [['Mã hóa đơn', 'Mã đơn', 'Ngày phát hành', 'Trạng thái', 'Phiếu gốc', 'Tổng thanh toán (VND)', 'HĐĐT', 'Mã tham chiếu HĐĐT', 'Email đã gửi']];
        foreach ($this->searchQuery($filters)->orderBy('i.id')->get() as $invoice) {
            $payload = $this->payload($invoice);
            $original = $invoice->adjusted_from_id ? DB::table('invoices')->where('id', $invoice->adjusted_from_id)->value('invoice_code') : '';
            $rows[] = [
                $invoice->invoice_code,
                $invoice->order_code ?: '#'.$invoice->order_id,
                (string) $invoice->issued_at,
                $invoice->status,
                (string) $original,
                (int) ($payload['summary']['payable'] ?? 0),
                (string) ($invoice->einvoice_status ?? ''),
                (string) ($invoice->einvoice_ref ?? ''),
                (string) ($invoice->emailed_to ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * B05.06: gửi thông tin phiếu tới địa chỉ đã xác nhận; chỉ ghi trạng thái khi gửi thành công.
     *
     * @return array{sent: bool, emailed_to: string}
     */
    public function email(object $invoice, string $email): array
    {
        $payload = $this->payload($invoice);
        $summary = $payload['summary'] ?? [];
        $body = implode("\n", [
            'Cảm ơn bạn đã ghé '.($payload['template']['shop_name'] ?? 'quán').'.',
            'Mã phiếu: '.$invoice->invoice_code.' ('.($payload['receipt_number'] ?? '').')',
            'Tổng thanh toán: '.number_format((int) ($summary['payable'] ?? 0), 0, ',', '.').' VND',
            'Lưu ý: đây là phiếu tính tiền của quán, không phải hóa đơn điện tử pháp lý.',
        ]);

        try {
            Mail::raw($body, fn ($message) => $message->to($email)->subject('Phiếu tính tiền '.$invoice->invoice_code));
        } catch (\Throwable $e) {
            AuditService::record('invoice.email_failed', 'invoice', (int) $invoice->id, ['to' => $email, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['sent' => false, 'emailed_to' => $email];
        }

        DB::table('invoices')->where('id', $invoice->id)->update(['emailed_to' => $email, 'emailed_at' => now(), 'updated_at' => now()]);
        AuditService::record('invoice.emailed', 'invoice', (int) $invoice->id, ['to' => $email]);

        return ['sent' => true, 'emailed_to' => $email];
    }

    /**
     * B05.12: phát hành phiếu thay thế liên kết phiếu gốc (phiếu gốc giữ nguyên snapshot, chỉ đổi trạng thái).
     * Hóa đơn điện tử pháp lý đã phát hành cần quy trình nhà cung cấp nên bị chặn (Hoãn).
     *
     * @return array{invoice: object, replaced: object}
     */
    public function replace(int $invoiceId, string $reason): array
    {
        return DB::transaction(function () use ($invoiceId, $reason): array {
            $original = DB::table('invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            abort_unless($original, 404, 'Không tìm thấy phiếu.');
            if ($original->branch_id) {
                RbacService::requireBranchAccess((int) $original->branch_id);
            }
            abort_unless($original->status === 'issued', 422, 'Chỉ thay thế phiếu đang hiệu lực.');
            abort_if($original->einvoice_status === 'success' || $original->einvoice_status === 'pending', 422, 'Hóa đơn điện tử đã gửi nhà cung cấp phải điều chỉnh/thay thế theo quy trình của nhà cung cấp (chưa hỗ trợ).');

            $payload = $this->payload($original);
            $code = DocumentSequenceService::next('HD', (int) ($original->branch_id ?: 0));
            $payload['invoice_code'] = $code;
            $payload['adjustment'] = ['type' => 'replace', 'replaces' => $original->invoice_code, 'reason' => $reason];

            $id = DB::table('invoices')->insertGetId([
                'invoice_code' => $code,
                'order_id' => $original->order_id,
                'branch_id' => $original->branch_id,
                'status' => 'issued',
                'adjusted_from_id' => $original->id,
                'payload_snapshot' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'issued_by' => auth('web')->id(),
                'issued_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('invoices')->where('id', $original->id)->update(['status' => 'replaced', 'updated_at' => now()]);
            AuditService::record('invoice.replaced', 'invoice', $id, ['replaces' => $original->invoice_code, 'new_code' => $code], null, null, $reason, $original->branch_id ? (int) $original->branch_id : null);

            return ['invoice' => DB::table('invoices')->find($id), 'replaced' => DB::table('invoices')->find($original->id)];
        });
    }
}