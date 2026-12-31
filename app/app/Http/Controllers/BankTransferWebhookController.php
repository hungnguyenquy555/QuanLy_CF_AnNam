<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Shared\AuditService;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\VietQr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles incoming bank transfers against open orders matching "DH<id>" in the transfer note (PR 2).
 * Accepts both SePay payloads and generic JSON webhooks, protected by a shared secret and strict idempotency.
 */
class BankTransferWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $secret = trim((string) config('cafe.bank_webhook.secret', ''));
        if ($secret === '') {
            return response()->json(['status' => 'disabled', 'message' => 'Webhook chưa được cấu hình.'], 503);
        }

        $presented = $this->extractSecret($request);
        if ($presented === '' || ! hash_equals($secret, $presented)) {
            return response()->json(['status' => 'unauthorized', 'message' => 'Khóa webhook không hợp lệ.'], 401);
        }

        $payload = $request->json()->all();
        if ($payload === []) {
            $payload = $request->all();
        }

        if (isset($payload['transferType']) && strtolower(trim((string) $payload['transferType'])) !== 'in') {
            return response()->json(['status' => 'ignored', 'reason' => 'not_incoming']);
        }

        $expectedAccount = preg_replace('/\D/', '', (string) config('cafe.bank_webhook.account_number', '')) ?: VietQr::accountNumber();
        $incomingAccountRaw = $payload['accountNumber'] ?? $payload['account_number'] ?? null;
        if ($expectedAccount !== '' && $incomingAccountRaw !== null && trim((string) $incomingAccountRaw) !== '') {
            $incomingAccount = preg_replace('/\D/', '', (string) $incomingAccountRaw) ?? '';
            if ($incomingAccount !== $expectedAccount) {
                return response()->json(['status' => 'ignored', 'reason' => 'account_mismatch']);
            }
        }

        $rawAmount = $payload['transferAmount'] ?? $payload['amount'] ?? null;
        if (! $this->isPositiveIntegerAmount($rawAmount)) {
            return response()->json(['status' => 'invalid', 'message' => 'Số tiền phải là số nguyên VND dương.'], 422);
        }
        $amount = (int) $rawAmount;

        $reference = trim((string) ($payload['referenceCode'] ?? $payload['reference'] ?? $payload['transaction_id'] ?? $payload['id'] ?? ''));
        if ($reference === '' || mb_strlen($reference) > 80) {
            return response()->json(['status' => 'invalid', 'message' => 'Thiếu hoặc sai mã giao dịch ngân hàng.'], 422);
        }

        $content = trim((string) ($payload['content'] ?? $payload['description'] ?? ''));
        if (preg_match('/\bDH(\d{1,9})\b/i', $content, $match) !== 1) {
            AuditService::record('bank_webhook.unmatched', 'order', 0, [
                'reference' => $reference,
                'amount' => $amount,
                'content' => mb_substr($content, 0, 200),
            ], actorId: null);

            return response()->json(['status' => 'unmatched', 'reason' => 'order_code_not_found']);
        }

        $orderId = (int) $match[1];

        return DB::transaction(function () use ($orderId, $amount, $reference, $content): JsonResponse {
            $existing = DB::table('payments')->where('bank_transaction_id', $reference)->first();
            if ($existing) {
                return response()->json([
                    'status' => 'duplicate',
                    'order_id' => (int) $existing->order_id,
                    'payment_id' => (int) $existing->id,
                ]);
            }

            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (! $order) {
                AuditService::record('bank_webhook.mismatch', 'order', $orderId, [
                    'reference' => $reference,
                    'amount' => $amount,
                    'reason' => 'order_not_found',
                ], actorId: null);

                return response()->json(['status' => 'mismatch', 'reason' => 'order_not_found']);
            }

            if ($order->status !== 'open') {
                return $this->mismatch($orderId, $reference, $amount, 'order_not_open');
            }

            if (DB::table('order_batches')->where('order_id', $orderId)->where('status', 'pending')->exists()) {
                return $this->mismatch($orderId, $reference, $amount, 'pending_batches');
            }

            $summary = OrderLedger::summary($order);
            if ($summary['outstanding'] <= 0) {
                return $this->mismatch($orderId, $reference, $amount, 'already_paid');
            }

            if ($amount > $summary['outstanding']) {
                return $this->mismatch($orderId, $reference, $amount, 'overpaid');
            }

            $shift = CashDrawer::current(true);
            $pending = DB::table('payments')
                ->where('order_id', $orderId)
                ->where('method', 'transfer')
                ->where('status', 'pending')
                ->where('amount', $amount)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($pending) {
                DB::table('payments')->where('id', $pending->id)->update([
                    'status' => 'succeeded',
                    'reference' => $reference,
                    'bank_transaction_id' => $reference,
                    'cash_shift_id' => $pending->cash_shift_id ?? $shift?->id,
                    'updated_at' => now(),
                ]);
                $paymentId = (int) $pending->id;
            } else {
                $recorderId = DB::table('users')->where('role', 'owner')->where('active', true)->orderBy('id')->value('id')
                    ?? DB::table('users')->where('active', true)->orderBy('id')->value('id')
                    ?? DB::table('users')->orderBy('id')->value('id');
                if ($recorderId === null) {
                    return response()->json(['status' => 'error', 'message' => 'Chưa có tài khoản hệ thống để ghi nhận thanh toán.'], 503);
                }

                $paymentId = (int) DB::table('payments')->insertGetId([
                    'order_id' => $orderId,
                    'user_id' => (int) $recorderId,
                    'cash_shift_id' => $shift?->id,
                    'method' => 'transfer',
                    'amount' => $amount,
                    'reference' => $reference,
                    'bank_transaction_id' => $reference,
                    'request_key' => 'webhook:'.substr(hash('sha256', $reference), 0, 56),
                    'status' => 'succeeded',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record('order.paid_webhook', 'order', $orderId, [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'reference' => $reference,
                'content' => mb_substr($content, 0, 200),
            ], actorId: null);

            $completed = OrderLedger::tryComplete($orderId);
            ReceiptPrinter::queueAfterPayment($paymentId);
            $freshOrder = DB::table('orders')->find($orderId);

            return response()->json([
                'status' => 'reconciled',
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'completed' => $completed,
                'outstanding' => OrderLedger::summary($freshOrder)['outstanding'],
            ]);
        }, 3);
    }

    private function extractSecret(Request $request): string
    {
        $header = trim((string) $request->header('X-Webhook-Secret', ''));
        if ($header !== '') {
            return $header;
        }

        $auth = trim((string) $request->header('Authorization', ''));
        if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', $auth, $match) === 1) {
            return trim($match[1]);
        }

        return '';
    }

    private function isPositiveIntegerAmount(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }
        if (is_string($value) && preg_match('/^[1-9]\d*$/', trim($value)) === 1) {
            return true;
        }

        return false;
    }

    private function mismatch(int $orderId, string $reference, int $amount, string $reason): JsonResponse
    {
        AuditService::record('bank_webhook.mismatch', 'order', $orderId, [
            'reference' => $reference,
            'amount' => $amount,
            'reason' => $reason,
        ], actorId: null);

        return response()->json(['status' => 'mismatch', 'order_id' => $orderId, 'reason' => $reason]);
    }
}
