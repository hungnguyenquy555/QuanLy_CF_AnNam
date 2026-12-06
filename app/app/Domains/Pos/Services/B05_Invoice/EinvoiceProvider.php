<?php

namespace App\Domains\Pos\Services\B05_Invoice;

/**
 * Adapter hóa đơn điện tử pháp lý (B05.13). Chưa có nhà cung cấp thật: lớp triển khai do F06 gắn vào container.
 */
interface EinvoiceProvider
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Tra cứu theo mã tham chiếu phía quán (invoice_code); null nếu nhà cung cấp chưa ghi nhận.
     *
     * @return array{ref: string}|null
     */
    public function lookup(string $clientRef): ?array;

    /**
     * Phát hành; ném EinvoiceTimeoutException khi chưa biết kết quả.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ref: string}
     */
    public function issue(string $clientRef, array $payload): array;
}