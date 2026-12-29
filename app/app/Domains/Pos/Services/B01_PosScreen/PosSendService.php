<?php

namespace App\Domains\Pos\Services\B01_PosScreen;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\RbacService;
use App\Support\TableGroup;
use App\Support\Voucher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gửi đơn từ POS đến quầy pha chế: xác nhận đơn, giữ nguyên liệu, phát sự kiện KDS đúng một lần (SRS B01.20, B01.07, B01.08).
 */
final class PosSendService
{
    public function __construct(private readonly PosDraftService $drafts) {}

    /**
     * @param  array{channel: string, table_id?: int|null, delivery?: array<string, mixed>|null, lines: array<int, array<string, mixed>>, cart_key?: string|null}  $data
     * @return array<string, mixed>
     */
    public function send(array $data, string $requestKey, int $branchId): array
    {
        $lines = $this->drafts->normalize($data['lines']);
        abort_if($lines === [], 422, 'Đơn chưa có món nào.');
        $channel = $data['channel'];
        $tableId = $channel === 'dine_in' ? (int) ($data['table_id'] ?? 0) : null;
        $delivery = $channel === 'delivery' ? (array) ($data['delivery'] ?? []) : null;
        abort_if($channel === 'dine_in' && ! $tableId, 422, 'Vui lòng chọn bàn phục vụ.');
        if ($channel === 'delivery') {
            abort_unless(! empty($delivery['zone_id']) && ! empty($delivery['recipient']) && ! empty($delivery['phone']) && ! empty($delivery['address']), 422, 'Đơn giao hàng cần khu vực, người nhận, số điện thoại và địa chỉ.');
        }

        $payload = ['channel' => $channel, 'table_id' => $tableId, 'delivery' => $delivery, 'lines' => $lines];

        return IdempotencyService::run('b01.send', $requestKey, $payload, function () use ($channel, $tableId, $delivery, $lines, $requestKey, $branchId, $data): array {
            // Cùng khóa đã được màn gọi món cũ ghi nhận: không tạo thêm lượt thứ hai.
            $existingBatch = DB::table('order_batches')->where('request_key', $requestKey)->first();
            if ($existingBatch) {
                return $this->result((int) $existingBatch->order_id, (int) $existingBatch->id);
            }

            $actorId = (int) Auth::guard('web')->id();
            $isDemo = false;
            $resolvedBranch = $branchId;
            $sessionId = null;
            if ($channel === 'dine_in') {
                $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
                abort_unless($table, 404, 'Không tìm thấy bàn.');
                abort_unless((bool) $table->active, 409, 'Bàn đang ngừng sử dụng.');
                abort_if($table->locked_at !== null, 409, 'Bàn đang bị khóa bảo trì.');
                $resolvedBranch = (int) ($table->branch_id ?? $branchId);
                RbacService::requireBranchAccess($resolvedBranch);
                $isDemo = (bool) $table->is_demo;
            }

            $priced = $this->drafts->price($lines, $channel, $isDemo, $resolvedBranch, isset($delivery['zone_id']) ? (int) $delivery['zone_id'] : null);

            if ($channel === 'dine_in') {
                $orderId = $this->openOrderForTable($table, $resolvedBranch, $actorId, $sessionId);
            } else {
                $orderId = $this->createCounterOrder($channel, $resolvedBranch, $actorId, $priced['delivery_fee']);
            }
            abort_unless(DB::table('orders')->where('id', $orderId)->value('status') === 'open', 409, 'Đơn này đã đóng hoặc đã bị hủy.');

            $batchId = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $requestKey, 'receipt_token' => Str::random(48),
                'source' => 'pos', 'status' => 'confirmed', 'confirmed_by' => $actorId, 'confirmed_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $rows = MoneyService::priceLines($lines, $isDemo, $channel, $resolvedBranch);
            foreach ($rows as $row) {
                $stationCode = DB::table('products')->where('id', $row['product_id'])->value('station_code');
                DB::table('order_items')->insert(['order_batch_id' => $batchId] + $row + [
                    'station_code' => $stationCode, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            InventoryService::reserveForBatch($batchId);
            Voucher::refresh($orderId);
            ReceiptPrinter::queueTicket($batchId);

            if ($channel === 'delivery') {
                DB::table('deliveries')->insert([
                    'order_id' => $orderId, 'delivery_zone_id' => (int) $delivery['zone_id'], 'recipient' => mb_substr((string) $delivery['recipient'], 0, 80),
                    'phone' => mb_substr((string) $delivery['phone'], 0, 25), 'address' => mb_substr((string) $delivery['address'], 0, 255),
                    'status' => 'waiting', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if ($sessionId !== null) {
                DB::table('table_sessions')->where('id', $sessionId)->update(['status' => 'active', 'updated_at' => now()]);
            }

            OutboxService::publish('kds.batch_confirmed', 'order_batch', $batchId, [
                'order_id' => $orderId, 'channel' => $channel, 'table_id' => $tableId, 'items' => count($rows),
            ], $resolvedBranch);
            AuditService::record('pos.order_sent', 'order_batch', $batchId, [
                'order_id' => $orderId, 'channel' => $channel, 'table_id' => $tableId, 'lines' => count($rows), 'subtotal' => $priced['subtotal'],
            ], branchId: $resolvedBranch);

            if (! empty($data['cart_key'])) {
                DB::table('pos_drafts')->where('user_id', $actorId)->where('cart_key', $data['cart_key'])->delete();
            }
            DB::table('pos_drafts')->where('user_id', $actorId)->where('request_key', $requestKey)->delete();

            return $this->result($orderId, $batchId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function result(int $orderId, int $batchId): array
    {
        $order = DB::table('orders')->find($orderId);
        $summary = MoneyService::summarizeOrder($order);

        return [
            'resource_type' => 'order',
            'resource_id' => $orderId,
            'order_id' => $orderId,
            'batch_id' => $batchId,
            'order_code' => $order->order_code,
            'channel' => $order->channel,
            'pickup_number' => $order->pickup_number,
            'subtotal' => $summary['subtotal'],
            'payable' => $summary['payable'],
        ];
    }

    private function openOrderForTable(object $table, int $branchId, int $actorId, ?int &$newSessionId): int
    {
        $session = TableGroup::openSessionFor((int) $table->id, true);
        if ($session) {
            $orderId = DB::table('orders')->where('table_session_id', $session->id)->value('id');
            abort_unless($orderId, 409, 'Phiên bàn chưa có đơn.');

            return (int) $orderId;
        }
        DB::table('cafe_tables')->where('id', $table->id)->whereNotNull('joined_session_id')->update(['joined_session_id' => null]);
        $newSessionId = (int) DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $table->id, 'opened_by' => $actorId, 'session_token' => Str::random(48),
            'guests_count' => 1, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('orders')->insertGetId([
            'order_code' => DocumentSequenceService::next('ORD', $branchId), 'branch_id' => $branchId,
            'table_session_id' => $newSessionId, 'waiter_id' => $actorId, 'channel' => 'dine_in', 'source' => 'pos',
            'is_demo' => (bool) $table->is_demo, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createCounterOrder(string $channel, int $branchId, int $actorId, int $deliveryFee): int
    {
        $today = now()->toDateString();
        $pickupNumber = $channel === 'takeaway' ? (int) DB::table('orders')->where('pickup_date', $today)->lockForUpdate()->max('pickup_number') + 1 : null;

        return (int) DB::table('orders')->insertGetId([
            'order_code' => DocumentSequenceService::next('ORD', $branchId), 'branch_id' => $branchId,
            'table_session_id' => null, 'waiter_id' => $actorId, 'channel' => $channel, 'source' => 'pos',
            'pickup_date' => $channel === 'takeaway' ? $today : null, 'pickup_number' => $pickupNumber,
            'delivery_fee' => $deliveryFee, 'is_demo' => false, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
