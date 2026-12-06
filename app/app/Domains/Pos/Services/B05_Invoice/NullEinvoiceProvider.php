<?php

namespace App\Domains\Pos\Services\B05_Invoice;

/**
 * Mặc định khi chưa kết nối nhà cung cấp: mọi thao tác phát hành bị từ chối rõ ràng, không làm giả.
 */
final class NullEinvoiceProvider implements EinvoiceProvider
{
    public function name(): string
    {
        return 'none';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function lookup(string $clientRef): ?array
    {
        return null;
    }

    public function issue(string $clientRef, array $payload): array
    {
        throw new \LogicException('Chưa kết nối dịch vụ hóa đơn điện tử.');
    }
}