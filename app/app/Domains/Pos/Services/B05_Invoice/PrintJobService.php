<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * B05.03/B05.04: tạo print job cho máy in nhiệt; in lại dùng cùng snapshot + cùng mã phiếu, đánh dấu bản in lại.
 */
final class PrintJobService
{
    /**
     * @return array{job_id: int, job_key: string, is_reprint: bool, copy_no: int, paper_mm: int}
     */
    public function enqueue(object $invoice, string $requestKey, ?string $printer = null, ?int $paperMm = null): array
    {
        $prior = (int) DB::table('print_jobs')->where('reference_type', 'invoice')->where('reference_id', $invoice->id)
            ->whereIn('job_type', ['receipt', 'receipt_reprint'])->count();
        $isReprint = $prior > 0;
        $payload = json_decode((string) $invoice->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $paper = $paperMm ?: (int) ($payload['template']['paper_mm'] ?? 80);
        $jobKey = 'b05-'.$requestKey;

        $id = (int) DB::table('print_jobs')->insertGetId([
            'job_key' => $jobKey,
            'printer_name' => $printer ?: 'default',
            'job_type' => $isReprint ? 'receipt_reprint' : 'receipt',
            'reference_type' => 'invoice',
            'reference_id' => $invoice->id,
            'paper_mm' => $paper,
            'status' => 'queued',
            'attempts' => 0,
            'payload' => json_encode([
                'invoice_code' => $invoice->invoice_code,
                'receipt_number' => $payload['receipt_number'] ?? null,
                'order_id' => (int) $invoice->order_id,
                'is_reprint' => $isReprint,
                'copy_no' => $prior + 1,
            ], JSON_UNESCAPED_UNICODE),
            'created_by' => auth('web')->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        AuditService::record($isReprint ? 'invoice.reprinted' : 'invoice.printed', 'invoice', (int) $invoice->id, ['job_id' => $id, 'copy_no' => $prior + 1]);

        return ['job_id' => $id, 'job_key' => $jobKey, 'is_reprint' => $isReprint, 'copy_no' => $prior + 1, 'paper_mm' => $paper];
    }
}