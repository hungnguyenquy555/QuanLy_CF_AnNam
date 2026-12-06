<?php

namespace App\Domains\Pos\Services\B04_Payment;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\PaymentService;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\VietQr;
use Illuminate\Support\Facades\DB;

/**
 * B04 — Thu tiền: tiền mặt, thẻ, chuyển khoản/ví (giao dịch chờ + xác minh), mã QR, webhook provider, giao dịch thất bại.
 * Mọi khoản thu thành công đều đi qua Shared\PaymentService (idempotency theo request_key, khóa đơn, kiểm ca, tự đóng đơn).
 */
final class PaymentCollectionService
{
    public const METHOD_LABELS = [
        'cash' => 'Tiền mặt',
        'transfer' => 'Chuyển khoản',
        'card' => 'Thẻ ngân hàng',
        'ewallet' => 'Ví điện tử',
    ];

    public const STATUS_LABELS = [
        'pending' => 'Chờ xác minh',
        'succeeded' => 'Thành công',
        'failed' => 'Thất bại',
        'cancelled' => 'Đã hủy',
    ];

    /**
     * B04.01, B04.05, B04.07, B04.08, B04.11, B04.12, B04.16, B04.24 — Thu tiền mặt hoặc thẻ ngay tại quầy.
     *
     * @param  array{method: string, amount: int, request_key: string, tendered?: int|null, reference?: string|null, voucher_code?: string|null}  $data
     * @return array{payment_id: int, completed: bool, change: int|null, outstanding: int}
     */
    public function collect(int $orderId, array $data, ?int $actorId = null): array
    {
        $method = (string) $data['method'];
        abort_unless(in_array($method, ['cash', 'card'], true), 422, 'Chuyển khoản và ví điện tử phải tạo giao dịch chờ rồi xác minh tiền thực nhận.');

        $reference = isset($data['reference']) ? trim((string) $data['reference']) : '';
        if ($method === 'card') {
            abort_if($reference === '', 422, 'Hãy nhập mã chuẩn chi (approval code) từ máy POS thẻ.');
            abort_if(self::looksLikeCardNumber($reference), 422, 'Không được nhập số thẻ đầy đủ. Chỉ nhập mã chuẩn chi hoặc 4 số cuối.');
        }

        return PaymentService::recordPayment($orderId, [
            'method' => $method,
            'amount' => (int) $data['amount'],
            'request_key' => (string) $data['request_key'],
            'tendered' => $method === 'cash' && isset($data['tendered']) ? (int) $data['tendered'] : null,
            'reference' => $method === 'card' ? $reference : null,
            'voucher_code' => $data['voucher_code'] ?? null,
        ], $actorId);
    }

    /**
     * B04.02, B04.06 — Tạo giao dịch chuyển khoản/ví ở trạng thái chờ; chỉ thành công sau khi xác minh tiền thực nhận.
     *
     * @return array{payment_id: int, amount: int, status: string, created: bool}
     */
    public function createAttempt(int $orderId, string $method, ?int $amount, string $requestKey, int $actorId): array
    {
        abort_unless(in_array($method, ['transfer', 'ewallet'], true), 422, 'Phương thức không hỗ trợ giao dịch chờ.');

        return DB::transaction(function () use ($orderId, $method, $amount, $requestKey, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

            $existing = DB::table('payments')->where('request_key', $requestKey)->first();
            if ($existing) {
                abort_unless(
                    (int) $existing->order_id === $orderId && (string) $existing->method === $method
                    && ($amount === null || (int) $existing->amount === $amount),
                    409,
                    'Khóa giao dịch trùng nhưng dữ liệu không khớp.'
                );

                return ['payment_id' => (int) $existing->id, 'amount' => (int) $existing->amount, 'status' => (string) $existing->status, 'created' => false];
            }

            abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng, không thể thu thêm.');
            abort_if(
                DB::table('order_batches')->where('order_id', $orderId)->where('status', 'pending')->exists(),
                409,
                'Đơn còn lượt gọi món chờ xác nhận.'
            );
            $outstanding = OrderLedger::summary($order)['outstanding'];
            abort_if($outstanding === 0, 409, 'Đơn hàng không còn số dư cần thu.');
            $amount ??= $outstanding;
            abort_if($amount <= 0, 422, 'Số tiền thanh toán phải lớn hơn 0.');
            abort_if($amount > $outstanding, 422, 'Số tiền vượt số còn phải thu ('.MoneyService::formatVnd($outstanding).').');

            $shift = CashDrawer::requireOpen();
            $paymentId = (int) DB::table('payments')->insertGetId([
                'order_id' => $orderId,
                'user_id' => $actorId,
                'cash_shift_id' => $shift->id,
                'method' => $method,
                'amount' => $amount,
                'request_key' => $requestKey,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('payment.pending', 'order', $orderId, ['payment_id' => $paymentId, 'method' => $method, 'amount' => $amount], actorId: $actorId);

            return ['payment_id' => $paymentId, 'amount' => $amount, 'status' => 'pending', 'created' => true];
        }, 3);
    }

    /**
     * B04.03 — Nội dung mã VietQR cho giao dịch chờ: đúng số tiền, tài khoản quán và nội dung tham chiếu.
     *
     * @return array{payload: string, amount: int, note: string, bank_name: string, account_number: string, account_name: string}
     */
    public function qrFor(int $orderId, int $paymentId): array
    {
        abort_unless(VietQr::isConfigured(), 404, 'Chưa cấu hình tài khoản ngân hàng.');
        $attempt = $this->attempt($orderId, $paymentId);
        abort_unless($attempt->method === 'transfer', 422, 'Mã QR chỉ dùng cho chuyển khoản.');
        abort_unless($attempt->status === 'pending', 409, 'Giao dịch không còn ở trạng thái chờ.');
        $note = self::transferNote($orderId, $paymentId);

        return [
            'payload' => VietQr::payload((int) $attempt->amount, $note),
            'amount' => (int) $attempt->amount,
            'note' => $note,
            'bank_name' => VietQr::BANKS[ShopSettings::get('bank_bin')] ?? '',
            'account_number' => VietQr::accountNumber(),
            'account_name' => ShopSettings::get('bank_account_name'),
        ];
    }

    public static function transferNote(int $orderId, int $paymentId): string
    {
        return VietQr::cleanNote('DH'.$orderId.' TT'.$paymentId);
    }

    /**
     * B04.04 — Thu ngân có quyền đối chiếu tiền thực nhận. Lệch số tiền → đánh dấu lệch, không ghi nhận thành công.
     *
     * @return array{status: string, payment_id: int, completed: bool, outstanding: int, message: string}
     */
    public function confirmTransfer(int $orderId, int $paymentId, string $reference, int $receivedAmount, int $actorId): array
    {
        $reference = trim($reference);
        abort_if($reference === '', 422, 'Hãy nhập mã giao dịch ngân hàng/provider.');

        return DB::transaction(function () use ($orderId, $paymentId, $reference, $receivedAmount, $actorId): array {
            DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            $attempt = $this->attempt($orderId, $paymentId, true);
            abort_unless(in_array($attempt->method, ['transfer', 'ewallet'], true), 422, 'Chỉ xác minh giao dịch chuyển khoản hoặc ví.');

            if ($attempt->status === 'succeeded') {
                abort_unless((string) $attempt->bank_transaction_id === $reference, 409, 'Giao dịch đã được xác nhận với mã tham chiếu khác.');

                return $this->result('succeeded', $orderId, $paymentId, 'Giao dịch đã được xác nhận trước đó.');
            }
            abort_unless($attempt->status === 'pending', 409, 'Giao dịch đã kết thúc, hãy tạo giao dịch mới.');

            if ($receivedAmount !== (int) $attempt->amount) {
                $this->markMismatch($attempt, $receivedAmount, $reference, $actorId);

                return $this->result('amount_mismatch', $orderId, $paymentId, 'Tiền thực nhận ('.MoneyService::formatVnd($receivedAmount).') khác số tiền giao dịch ('.MoneyService::formatVnd((int) $attempt->amount).'). Giao dịch chưa được ghi nhận.');
            }

            $this->succeed($orderId, $attempt, $reference, $actorId, $actorId);

            return $this->result('succeeded', $orderId, $paymentId, 'Đã xác nhận tiền thực nhận.');
        }, 3);
    }

    /**
     * B04.21 — Ghi nhận giao dịch thất bại/hủy kèm mã lỗi; thử lại bằng yêu cầu mới.
     */
    public function failAttempt(int $orderId, int $paymentId, string $status, string $errorCode, string $reason, int $actorId): object
    {
        abort_unless(in_array($status, ['failed', 'cancelled'], true), 422, 'Trạng thái không hợp lệ.');

        return DB::transaction(function () use ($orderId, $paymentId, $status, $errorCode, $reason, $actorId): object {
            $attempt = $this->attempt($orderId, $paymentId, true);
            if ($attempt->status !== 'pending') {
                abort_unless($attempt->status === $status, 409, 'Giao dịch đã được xử lý.');

                return $attempt;
            }
            $failure = mb_substr(($errorCode !== '' ? '['.$errorCode.'] ' : '').$reason, 0, 255);
            DB::table('payments')->where('id', $paymentId)->update(['status' => $status, 'failure_reason' => $failure, 'updated_at' => now()]);
            AuditService::record('payment.'.$status, 'order', $orderId, ['payment_id' => $paymentId, 'error_code' => $errorCode], reason: $reason, actorId: $actorId);

            return DB::table('payments')->find($paymentId);
        }, 3);
    }

    /**
     * B04.04, B04.06, B04.13 (E2E-13/14), B04.24 — Callback từ ngân hàng/provider: xác minh chữ ký HMAC, mã giao dịch và số tiền.
     * Cùng mã giao dịch gửi lặp chỉ tạo đúng một payment.
     *
     * @return array<string, mixed>
     */
    public function handleWebhook(string $provider, string $rawBody, string $signature): array
    {
        $integration = DB::table('system_integrations')
            ->where('kind', 'payment_provider')->where('name', $provider)->where('active', true)->first();
        abort_unless($integration !== null, 404, 'Provider thanh toán chưa được kết nối.');
        $config = json_decode((string) ($integration->config ?? ''), true) ?: [];
        $secret = (string) ($config['webhook_secret'] ?? '');
        abort_if($secret === '', 404, 'Provider thanh toán chưa cấu hình khóa xác minh.');
        abort_unless(
            $signature !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower(trim($signature))),
            401,
            'Chữ ký webhook không hợp lệ.'
        );

        $payload = json_decode($rawBody, true);
        abort_unless(is_array($payload), 422, 'Dữ liệu webhook không hợp lệ.');
        $transactionId = trim((string) ($payload['transaction_id'] ?? ''));
        $paymentId = (int) ($payload['payment_id'] ?? 0);
        $amount = $payload['amount'] ?? null;
        $status = (string) ($payload['status'] ?? 'success');
        abort_if($transactionId === '' || strlen($transactionId) > 80, 422, 'Thiếu mã giao dịch provider.');
        abort_unless($paymentId > 0 && is_int($amount) && $amount > 0, 422, 'Thiếu mã thanh toán hoặc số tiền không hợp lệ.');
        abort_unless(in_array($status, ['success', 'failed'], true), 422, 'Trạng thái giao dịch không hợp lệ.');

        $canonical = [
            'transaction_id' => $transactionId,
            'payment_id' => $paymentId,
            'amount' => $amount,
            'status' => $status,
            'error_code' => (string) ($payload['error_code'] ?? ''),
        ];

        return IdempotencyService::run('b04.webhook.'.$provider, $transactionId, $canonical, function () use ($canonical, $provider): array {
            $attempt = DB::table('payments')->where('id', $canonical['payment_id'])->lockForUpdate()->first();
            if (! $attempt || ! in_array($attempt->method, ['transfer', 'ewallet'], true)) {
                return ['result' => 'unknown_payment', 'payment_id' => $canonical['payment_id']];
            }
            DB::table('orders')->where('id', $attempt->order_id)->lockForUpdate()->first();

            if ($attempt->status === 'succeeded') {
                return ['result' => (string) $attempt->bank_transaction_id === $canonical['transaction_id'] ? 'duplicate' : 'already_paid', 'payment_id' => (int) $attempt->id];
            }
            if ($attempt->status !== 'pending') {
                return ['result' => 'closed', 'payment_id' => (int) $attempt->id];
            }

            if ($canonical['status'] === 'failed') {
                $reason = '['.($canonical['error_code'] ?: 'PROVIDER_FAILED').'] Provider '.$provider.' báo giao dịch thất bại.';
                DB::table('payments')->where('id', $attempt->id)->update(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
                AuditService::record('payment.failed', 'order', (int) $attempt->order_id, ['payment_id' => (int) $attempt->id, 'transaction_id' => $canonical['transaction_id'], 'error_code' => $canonical['error_code']], actorId: (int) $attempt->user_id);

                return ['result' => 'failed', 'payment_id' => (int) $attempt->id];
            }

            if ($canonical['amount'] !== (int) $attempt->amount) {
                $this->markMismatch($attempt, $canonical['amount'], $canonical['transaction_id'], null);

                return ['result' => 'amount_mismatch', 'payment_id' => (int) $attempt->id];
            }

            $this->succeed((int) $attempt->order_id, $attempt, $canonical['transaction_id'], (int) $attempt->user_id, null);
            $order = DB::table('orders')->find($attempt->order_id);

            return ['result' => 'succeeded', 'payment_id' => (int) $attempt->id, 'completed' => $order->status === 'completed'];
        });
    }

    public static function looksLikeCardNumber(string $value): bool
    {
        return preg_match('/\d{12,}/', preg_replace('/[\s-]/', '', $value) ?? '') === 1;
    }

    private function attempt(int $orderId, int $paymentId, bool $lock = false): object
    {
        $query = DB::table('payments')->where('order_id', $orderId)->where('id', $paymentId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $attempt = $query->first();
        abort_unless($attempt !== null, 404, 'Không tìm thấy giao dịch.');

        return $attempt;
    }

    private function succeed(int $orderId, object $attempt, string $reference, int $actorId, ?int $reconciledBy): void
    {
        PaymentService::recordPayment($orderId, [
            'method' => (string) $attempt->method,
            'amount' => (int) $attempt->amount,
            'request_key' => (string) $attempt->request_key,
            'reference' => $reference,
        ], $actorId);
        DB::table('payments')->where('id', $attempt->id)->update([
            'failure_reason' => null,
            'reconcile_status' => 'matched',
            'reconciled_at' => now(),
            'reconciled_by' => $reconciledBy,
            'updated_at' => now(),
        ]);
    }

    private function markMismatch(object $attempt, int $receivedAmount, string $reference, ?int $actorId): void
    {
        $reason = 'Lệch tiền: thực nhận '.$receivedAmount.' ₫, giao dịch '.(int) $attempt->amount.' ₫ (mã '.mb_substr($reference, 0, 60).').';
        DB::table('payments')->where('id', $attempt->id)->update([
            'reconcile_status' => 'mismatch',
            'failure_reason' => mb_substr($reason, 0, 255),
            'updated_at' => now(),
        ]);
        AuditService::record('payment.amount_mismatch', 'order', (int) $attempt->order_id, [
            'payment_id' => (int) $attempt->id,
            'expected' => (int) $attempt->amount,
            'received' => $receivedAmount,
            'reference' => $reference,
        ], actorId: $actorId ?? (int) $attempt->user_id);
    }

    /**
     * @return array{status: string, payment_id: int, completed: bool, outstanding: int, message: string}
     */
    private function result(string $status, int $orderId, int $paymentId, string $message): array
    {
        $order = DB::table('orders')->find($orderId);

        return [
            'status' => $status,
            'payment_id' => $paymentId,
            'completed' => $order->status === 'completed',
            'outstanding' => OrderLedger::summary($order)['outstanding'],
            'message' => $message,
        ];
    }
}
