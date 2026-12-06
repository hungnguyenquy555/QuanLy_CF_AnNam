<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * B05.13/B05.14: gửi phát hành hóa đơn điện tử qua adapter. Chưa có nhà cung cấp -> từ chối 422 (Hoãn).
 * Timeout -> giữ "pending", thử lại tra cứu theo invoice_code trước khi phát hành để không tạo trùng (E2E-32).
 */
final class EinvoiceService
{
    public function provider(): EinvoiceProvider
    {
        return app()->bound(EinvoiceProvider::class) ? app(EinvoiceProvider::class) : new NullEinvoiceProvider();
    }

    /**
     * @return array{status: string, ref: ?string, message: string}
     */
    public function submit(int $invoiceId): array
    {
        $provider = $this->provider();
        abort_unless($provider->isConfigured(), 422, 'Chưa kết nối dịch vụ hóa đơn điện tử (B05.13 đang hoãn).');

        $invoice = DB::transaction(function () use ($invoiceId, $provider): object {
            $row = DB::table('invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Không tìm thấy phiếu.');
            abort_unless($row->status === 'issued', 422, 'Chỉ gửi hóa đơn điện tử cho phiếu đang hiệu lực.');
            if ($row->einvoice_status !== 'success') {
                DB::table('invoices')->where('id', $row->id)->update([
                    'einvoice_provider' => $provider->name(), 'einvoice_status' => 'pending', 'updated_at' => now(),
                ]);
            }

            return DB::table('invoices')->find($row->id);
        });

        if ($invoice->einvoice_status === 'success') {
            return ['status' => 'success', 'ref' => $invoice->einvoice_ref, 'message' => 'Hóa đơn điện tử đã phát hành trước đó.'];
        }

        try {
            $found = $provider->lookup($invoice->invoice_code);
            $result = $found ?? $provider->issue($invoice->invoice_code, json_decode((string) $invoice->payload_snapshot, true) ?: []);
        } catch (EinvoiceTimeoutException $e) {
            AuditService::record('invoice.einvoice_pending', 'invoice', $invoiceId, ['reason' => 'timeout']);

            return ['status' => 'pending', 'ref' => null, 'message' => 'Nhà cung cấp chưa phản hồi, trạng thái chờ. Có thể thử lại an toàn.'];
        } catch (\Throwable $e) {
            DB::table('invoices')->where('id', $invoiceId)->update(['einvoice_status' => 'error', 'updated_at' => now()]);
            AuditService::record('invoice.einvoice_error', 'invoice', $invoiceId, ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['status' => 'error', 'ref' => null, 'message' => 'Phát hành hóa đơn điện tử lỗi: '.mb_substr($e->getMessage(), 0, 160)];
        }

        DB::table('invoices')->where('id', $invoiceId)->update([
            'einvoice_status' => 'success', 'einvoice_ref' => $result['ref'], 'updated_at' => now(),
        ]);
        AuditService::record('invoice.einvoice_issued', 'invoice', $invoiceId, ['ref' => $result['ref']]);

        return ['status' => 'success', 'ref' => $result['ref'], 'message' => 'Đã phát hành hóa đơn điện tử.'];
    }
}