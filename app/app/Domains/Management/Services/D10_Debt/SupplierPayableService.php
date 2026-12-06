<?php

namespace App\Domains\Management\Services\D10_Debt;

use App\Domains\Operations\Services\C05_Supplier\SupplierDebtService;
use App\Domains\Operations\Services\C06_Purchase\SupplierDebtPaymentService;

/**
 * Khoản phải trả nhà cung cấp (D10.02, D10.04, D10.05, D10.06, D10.10) — dùng lại sổ công nợ C05/C06.
 * Công nợ NCC hình thành tự động từ phiếu nhập đã post (C06.12); D10 không tạo sổ song song.
 */
final class SupplierPayableService
{
    public function __construct(
        private readonly SupplierDebtService $ledger,
        private readonly SupplierDebtPaymentService $payments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(?int $supplierId = null, ?string $today = null): array
    {
        return $this->ledger->dueSchedule($supplierId, $today);
    }

    /**
     * @return array{supplier: object, balance: array<string, mixed>, schedules: list<array<string, mixed>>, payments: list<object>, payment_terms: array<string, mixed>}
     */
    public function detail(int $supplierId, ?string $today = null): array
    {
        $schedule = $this->ledger->dueSchedule($supplierId, $today);
        abort_if($schedule['suppliers'] === [], 404, 'Không tìm thấy nhà cung cấp.');
        $summary = $schedule['suppliers'][0];

        return [
            'supplier' => $summary['supplier'],
            'balance' => $summary['balance'],
            'payment_terms' => $summary['payment_terms'],
            'schedules' => $schedule['schedules'],
            'payments' => $this->ledger->paymentHistory($supplierId, 500),
        ];
    }

    /**
     * D10.05 / D10.06: Thanh toán (từng phần) cho NCC qua luồng C06 — tiền mặt đi két ca, chuyển khoản ghi phiếu chi + sổ quỹ 1 lần.
     *
     * @param  array{amount: int, method: string, reference: string}  $data
     * @return array<string, mixed>
     */
    public function pay(int $supplierId, array $data, int $actorId, string $requestKey): array
    {
        return $this->payments->recordPayment([
            'supplier_id' => $supplierId,
            'amount' => (int) $data['amount'],
            'method' => (string) $data['method'],
            'direction' => 'out',
            'reference' => (string) $data['reference'],
        ], $actorId, $requestKey);
    }
}
