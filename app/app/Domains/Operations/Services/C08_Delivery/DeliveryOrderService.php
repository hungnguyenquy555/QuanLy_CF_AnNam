<?php

namespace App\Domains\Operations\Services\C08_Delivery;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use App\Support\OrderLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C08.01, C08.05..C08.10 — Điều phối đơn giao hàng, phân công, tách biệt trạng thái pha/giao/tiền,
 * COD, thất bại, trả hàng (hao hụt sau pha / hoàn tiền) và đối soát ca bán hàng.
 */
final class DeliveryOrderService
{
    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'waiting' => 'Chờ lấy món',
        'dispatched' => 'Đang giao',
        'delivered' => 'Đã giao',
        'failed' => 'Giao thất bại',
        'returned' => 'Đã trả về',
    ];

    /**
     * @var array<string, string>
     */
    public const CONTACT_ACTIONS = [
        'retry_contact' => 'Liên hệ lại khách để giao lại',
        'reschedule' => 'Hẹn lại khung giờ giao',
        'return_to_shop' => 'Chuyển hoàn về quán',
    ];

    public function __construct(
        private readonly DeliveryZoneService $zones,
        private readonly DeliveryIntegrationService $integrations,
    ) {}

    public function isCoordinator(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager', 'cashier'], $user);
    }

    public function isAdmin(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager'], $user);
    }

    /**
     * C08.01, C08.05 — Danh sách đơn giao hàng; shipper chỉ thấy đơn được phân công cho chính mình.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function listDeliveries(array $filters = [], ?object $actor = null): Collection
    {
        $actor ??= Auth::guard('web')->user();
        abort_unless($actor !== null, 403);

        $coordinator = $this->isCoordinator($actor);
        $status = trim((string) ($filters['status'] ?? ''));
        $zoneId = isset($filters['zone_id']) && $filters['zone_id'] !== '' ? (int) $filters['zone_id'] : null;
        $reconciled = trim((string) ($filters['reconciled'] ?? ''));
        $q = trim((string) ($filters['q'] ?? ''));

        $rows = DB::table('deliveries as d')
            ->join('orders as o', 'o.id', '=', 'd.order_id')
            ->join('delivery_zones as z', 'z.id', '=', 'd.delivery_zone_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.assigned_to')
            ->when(! $coordinator, fn ($query) => $query->where('d.assigned_to', (int) $actor->id))
            ->when($status !== '', fn ($query) => $query->where('d.status', $status))
            ->when($zoneId !== null, fn ($query) => $query->where('d.delivery_zone_id', $zoneId))
            ->when($reconciled === 'pending', fn ($query) => $query->where('d.status', 'delivered')->where('d.cod_received', '>', 0)->whereNull('d.reconciled_at'))
            ->when($reconciled === 'done', fn ($query) => $query->whereNotNull('d.reconciled_at'))
            ->when($q !== '', function ($query) use ($q): void {
                $like = '%'.$q.'%';
                $query->where(function ($sub) use ($like, $q): void {
                    $sub->where('o.order_code', 'like', $like)
                        ->orWhere('d.recipient', 'like', $like)
                        ->orWhere('d.phone', 'like', $like)
                        ->orWhere('z.name', 'like', $like);
                    if (is_numeric(ltrim($q, '#'))) {
                        $sub->orWhere('d.id', (int) ltrim($q, '#'))
                            ->orWhere('o.id', (int) ltrim($q, '#'));
                    }
                });
            })
            ->select(
                'd.*',
                'o.order_code',
                'o.branch_id',
                'o.channel as order_channel',
                'o.source as order_source',
                'o.status as order_status',
                'o.delivery_fee',
                'o.discount_amount',
                'o.points_discount',
                'o.surcharge_amount',
                'o.tax_amount',
                'o.note as order_note',
                'o.created_at as order_created_at',
                'o.completed_at as order_completed_at',
                'z.name as zone_name',
                'z.active as zone_active',
                'u.name as courier_name'
            )
            ->orderByDesc('d.id')
            ->limit(100)
            ->get();

        return $this->hydrateCollection($rows);
    }

    /**
     * C08.01 — Các đơn channel = 'delivery' đã xác nhận nhưng chưa gắn bản ghi deliveries.
     *
     * @return Collection<int, object>
     */
    public function listUnattachedDeliveryOrders(): Collection
    {
        $orders = DB::table('orders as o')
            ->where('o.channel', 'delivery')
            ->where('o.status', 'open')
            ->whereNotExists(fn ($q) => $q->from('deliveries')->whereColumn('deliveries.order_id', 'o.id'))
            ->whereExists(fn ($q) => $q->from('order_batches')->whereColumn('order_batches.order_id', 'o.id')->where('order_batches.status', 'confirmed'))
            ->orderByDesc('o.id')
            ->limit(30)
            ->get();

        $prepMap = $this->prepStatusByOrder($orders->pluck('id')->all());

        return $orders->map(function (object $order) use ($prepMap): object {
            $summary = MoneyService::summarizeOrder($order);
            $order->prep_status = $prepMap[(int) $order->id] ?? $this->emptyPrepStatus();
            $order->payment_summary = $summary + ['status_label' => OrderLedger::PAYMENT_STATUS_LABELS[$summary['status']] ?? $summary['status']];

            return $order;
        });
    }

    /**
     * C08.01, C08.05 — Chi tiết một đơn giao hàng; kiểm tra nghiêm ngặt quyền riêng tư địa chỉ/SĐT.
     */
    public function show(int $deliveryId, ?object $actor = null): object
    {
        $actor ??= Auth::guard('web')->user();
        abort_unless($actor !== null, 403);

        $row = DB::table('deliveries as d')
            ->join('orders as o', 'o.id', '=', 'd.order_id')
            ->join('delivery_zones as z', 'z.id', '=', 'd.delivery_zone_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.assigned_to')
            ->where('d.id', $deliveryId)
            ->select(
                'd.*',
                'o.order_code',
                'o.branch_id',
                'o.channel as order_channel',
                'o.source as order_source',
                'o.status as order_status',
                'o.delivery_fee',
                'o.discount_amount',
                'o.points_discount',
                'o.surcharge_amount',
                'o.tax_amount',
                'o.note as order_note',
                'o.created_at as order_created_at',
                'o.completed_at as order_completed_at',
                'z.name as zone_name',
                'z.active as zone_active',
                'u.name as courier_name'
            )
            ->first();

        abort_unless($row !== null, 404, 'Không tìm thấy đơn giao hàng.');

        if (! $this->isCoordinator($actor)) {
            abort_unless(
                (int) $row->assigned_to === (int) $actor->id,
                403,
                'Bạn chỉ được phép xem thông tin giao hàng của đơn được phân công cho mình.'
            );
        }

        $hydrated = $this->hydrateCollection(collect([$row]))->first();

        $orderObj = (object) [
            'id' => (int) $row->order_id,
            'status' => (string) $row->order_status,
            'channel' => (string) $row->order_channel,
            'discount_amount' => (int) $row->discount_amount,
            'points_discount' => (int) ($row->points_discount ?? 0),
            'surcharge_amount' => (int) ($row->surcharge_amount ?? 0),
            'tax_amount' => (int) ($row->tax_amount ?? 0),
            'delivery_fee' => (int) ($row->delivery_fee ?? 0),
        ];
        $context = OrderLedger::context($orderObj);
        $confirmedBatchIds = $context['batches']->where('status', 'confirmed')->pluck('id');
        $hydrated->items = DB::table('order_items')
            ->whereIn('order_batch_id', $confirmedBatchIds)
            ->orderBy('id')
            ->get();
        $hydrated->payments = $context['payments'];
        $hydrated->refunds = $context['refunds'];

        return $hydrated;
    }

    /**
     * C08.01, C08.02, C08.04 — Tạo đơn giao hàng mới đã xác nhận (giá và phí tính bằng BIGINT VND trên server, giữ chỗ kho).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function storeOrder(array $data, string $idempotencyKey): array
    {
        return IdempotencyService::run(
            'c08.order.create',
            $idempotencyKey,
            [
                'delivery_zone_id' => (int) $data['delivery_zone_id'],
                'recipient' => trim((string) $data['recipient']),
                'phone' => trim((string) $data['phone']),
                'address' => trim((string) $data['address']),
                'items' => $data['items'],
                'apply_surcharge' => (bool) ($data['apply_surcharge'] ?? false),
            ],
            function () use ($data, $idempotencyKey): array {
                $branchId = RbacService::defaultBranchId();
                $rows = MoneyService::priceLines($data['items'], false, 'delivery', $branchId);
                $subtotal = (int) array_sum(array_column($rows, 'line_total'));

                $verification = $this->zones->verifyAddress([
                    'delivery_zone_id' => (int) $data['delivery_zone_id'],
                    'phone' => $data['phone'],
                    'address' => $data['address'],
                    'distance_km' => $data['distance_km'] ?? null,
                    'order_subtotal' => $subtotal,
                    'apply_surcharge' => (bool) ($data['apply_surcharge'] ?? false),
                ]);

                if (! $verification['serviceable']) {
                    $status = $verification['zone'] !== null && ! $verification['zone']->active ? 409 : 422;
                    abort($status, (string) $verification['reason']);
                }

                $feeInfo = $verification['fee_breakdown'];
                $actorId = Auth::guard('web')->id();
                $orderCode = DocumentSequenceService::next('ORD', $branchId);

                $orderId = (int) DB::table('orders')->insertGetId([
                    'order_code' => $orderCode,
                    'branch_id' => $branchId,
                    'channel' => 'delivery',
                    'source' => 'pos',
                    'status' => 'open',
                    'delivery_fee' => (int) $feeInfo['total_fee'],
                    'contact_name' => trim((string) $data['recipient']),
                    'contact_phone' => trim((string) $data['phone']),
                    'note' => isset($data['note']) ? trim((string) $data['note']) : null,
                    'is_demo' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $batchId = (int) DB::table('order_batches')->insertGetId([
                    'order_id' => $orderId,
                    'source' => 'pos',
                    'request_key' => $idempotencyKey,
                    'receipt_token' => Str::random(48),
                    'status' => 'confirmed',
                    'confirmed_by' => $actorId,
                    'confirmed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($rows as $row) {
                    DB::table('order_items')->insert([
                        'order_batch_id' => $batchId,
                        'status' => 'pending',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ] + $row);
                }

                InventoryService::reserveForBatch($batchId);
                ReceiptPrinter::queueTicket($batchId);

                $assignedTo = ! empty($data['assigned_to']) ? (int) $data['assigned_to'] : null;
                if ($assignedTo !== null) {
                    abort_unless(
                        DB::table('users')->where('id', $assignedTo)->where('active', true)->exists(),
                        422,
                        'Người giao hàng được chọn không tồn tại hoặc đã bị khóa.'
                    );
                }

                $deliveryId = (int) DB::table('deliveries')->insertGetId([
                    'order_id' => $orderId,
                    'delivery_zone_id' => (int) $data['delivery_zone_id'],
                    'assigned_to' => $assignedTo,
                    'recipient' => trim((string) $data['recipient']),
                    'phone' => trim((string) $data['phone']),
                    'address' => trim((string) $data['address']),
                    'status' => 'waiting',
                    'cod_received' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->integrations->saveDeliveryMeta($deliveryId, [
                    'fee_breakdown' => $feeInfo,
                    'distance_km' => $data['distance_km'] ?? null,
                    'assigned_at' => $assignedTo !== null ? now()->toIso8601String() : null,
                ]);

                OutboxService::publish('delivery.created', 'delivery', $deliveryId, [
                    'delivery_id' => $deliveryId,
                    'order_id' => $orderId,
                    'order_code' => $orderCode,
                    'delivery_fee' => (int) $feeInfo['total_fee'],
                ], $branchId);

                AuditService::record('c08.order.created', 'delivery', $deliveryId, [
                    'order_id' => $orderId,
                    'order_code' => $orderCode,
                    'zone_id' => (int) $data['delivery_zone_id'],
                    'delivery_fee' => (int) $feeInfo['total_fee'],
                ], branchId: $branchId);

                return [
                    'resource_type' => 'delivery',
                    'resource_id' => $deliveryId,
                    'delivery_id' => $deliveryId,
                    'order_id' => $orderId,
                    'order_code' => $orderCode,
                    'delivery_fee' => (int) $feeInfo['total_fee'],
                    'message' => 'Đã tiếp nhận đơn giao hàng '.$orderCode.' và chuyển món tới pha chế.',
                ];
            }
        );
    }

    /**
     * C08.01 — Tiếp nhận một đơn orders.channel = 'delivery' có sẵn vào điều phối giao hàng.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attachOrder(int $orderId, array $data, string $idempotencyKey): array
    {
        return IdempotencyService::run(
            'c08.order.attach',
            $idempotencyKey,
            ['order_id' => $orderId, 'delivery_zone_id' => (int) $data['delivery_zone_id'], 'address' => trim((string) $data['address'])],
            function () use ($orderId, $data): array {
                $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
                abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
                abort_unless($order->channel === 'delivery' && $order->status === 'open', 409, 'Đơn hàng không phải kênh giao hàng đang mở.');
                abort_if(DB::table('deliveries')->where('order_id', $orderId)->exists(), 409, 'Đơn hàng này đã được tiếp nhận giao hàng.');
                abort_unless(
                    DB::table('order_batches')->where('order_id', $orderId)->where('status', 'confirmed')->exists(),
                    409,
                    'Đơn hàng chưa có lượt món nào được xác nhận.'
                );

                $recipient = trim((string) ($data['recipient'] ?? $order->contact_name ?? ''));
                $phone = trim((string) ($data['phone'] ?? $order->contact_phone ?? ''));
                abort_if($recipient === '', 422, 'Vui lòng nhập tên người nhận.');

                $summary = MoneyService::summarizeOrder($order);
                $verification = $this->zones->verifyAddress([
                    'delivery_zone_id' => (int) $data['delivery_zone_id'],
                    'phone' => $phone,
                    'address' => $data['address'],
                    'distance_km' => $data['distance_km'] ?? null,
                    'order_subtotal' => (int) $summary['subtotal'],
                    'apply_surcharge' => (bool) ($data['apply_surcharge'] ?? false),
                ]);

                if (! $verification['serviceable']) {
                    $status = $verification['zone'] !== null && ! $verification['zone']->active ? 409 : 422;
                    abort($status, (string) $verification['reason']);
                }

                $feeInfo = $verification['fee_breakdown'];
                if ((int) ($order->delivery_fee ?? 0) === 0 || ! empty($data['recalculate_fee'])) {
                    DB::table('orders')->where('id', $orderId)->update([
                        'delivery_fee' => (int) $feeInfo['total_fee'],
                        'contact_name' => $recipient,
                        'contact_phone' => $phone,
                        'updated_at' => now(),
                    ]);
                }

                $deliveryId = (int) DB::table('deliveries')->insertGetId([
                    'order_id' => $orderId,
                    'delivery_zone_id' => (int) $data['delivery_zone_id'],
                    'recipient' => $recipient,
                    'phone' => $phone,
                    'address' => trim((string) $data['address']),
                    'status' => 'waiting',
                    'cod_received' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->integrations->saveDeliveryMeta($deliveryId, [
                    'fee_breakdown' => $feeInfo,
                    'distance_km' => $data['distance_km'] ?? null,
                ]);

                AuditService::record('c08.order.attached', 'delivery', $deliveryId, [
                    'order_id' => $orderId,
                    'zone_id' => (int) $data['delivery_zone_id'],
                ]);

                return [
                    'resource_type' => 'delivery',
                    'resource_id' => $deliveryId,
                    'delivery_id' => $deliveryId,
                    'order_id' => $orderId,
                    'message' => 'Đã tiếp nhận đơn #'.$orderId.' vào điều phối giao hàng.',
                ];
            }
        );
    }

    /**
     * C08.05 — Phân công người giao hàng nội bộ hoặc đơn vị vận chuyển.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function assign(int $deliveryId, array $data): array
    {
        return DB::transaction(function () use ($deliveryId, $data): array {
            $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
            $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
            abort_unless($order !== null && $order->status === 'open', 409, 'Đơn hàng đã đóng.');
            abort_unless(in_array($delivery->status, ['waiting', 'failed'], true), 409, 'Chỉ phân công khi đơn đang chờ lấy hoặc giao lại.');

            $assignedTo = ! empty($data['assigned_to']) ? (int) $data['assigned_to'] : null;
            $providerId = ! empty($data['provider_integration_id']) ? (int) $data['provider_integration_id'] : null;

            abort_if($assignedTo === null && $providerId === null, 422, 'Vui lòng chọn nhân viên giao hàng hoặc đơn vị vận chuyển.');

            if ($assignedTo !== null) {
                abort_unless(
                    DB::table('users')->where('id', $assignedTo)->where('active', true)->exists(),
                    422,
                    'Nhân viên giao hàng không tồn tại hoặc đang bị khóa.'
                );
            }

            $meta = $this->integrations->getDeliveryMeta($deliveryId);
            if ($providerId !== null) {
                $provider = DB::table('system_integrations')
                    ->where('id', $providerId)
                    ->where('kind', DeliveryIntegrationService::KIND)
                    ->where('active', true)
                    ->first();
                abort_unless($provider !== null, 422, 'Đơn vị vận chuyển không tồn tại hoặc chưa kích hoạt.');
                $meta['provider_integration_id'] = (int) $provider->id;
                $meta['provider_name'] = (string) $provider->name;
                if (! empty($data['tracking_code'])) {
                    $meta['tracking_code'] = trim((string) $data['tracking_code']);
                }
            } else {
                unset($meta['provider_integration_id'], $meta['provider_name']);
            }

            $meta['assigned_at'] = now()->toIso8601String();
            $meta['assigned_by'] = Auth::guard('web')->id();

            DB::table('deliveries')->where('id', $deliveryId)->update([
                'assigned_to' => $assignedTo,
                'updated_at' => now(),
            ]);
            $this->integrations->saveDeliveryMeta($deliveryId, $meta);

            OutboxService::publish('delivery.assigned', 'delivery', $deliveryId, [
                'delivery_id' => $deliveryId,
                'assigned_to' => $assignedTo,
                'provider_integration_id' => $providerId,
            ], $order->branch_id ? (int) $order->branch_id : null);

            AuditService::record('c08.delivery.assigned', 'delivery', $deliveryId, [
                'assigned_to' => $assignedTo,
                'provider_integration_id' => $providerId,
            ], ['assigned_to' => $delivery->assigned_to], ['assigned_to' => $assignedTo, 'provider_integration_id' => $providerId]);

            return [
                'delivery_id' => $deliveryId,
                'assigned_to' => $assignedTo,
                'provider_integration_id' => $providerId,
                'message' => 'Đã phân công giao hàng.',
            ];
        }, 3);
    }

    /**
     * C08.06, C08.07, C08.08, C08.09 — Cập nhật trạng thái giao hàng tách biệt trạng thái pha chế & tiền.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateStatus(int $deliveryId, array $data, ?string $idempotencyKey = null, ?object $actor = null): array
    {
        $actor ??= Auth::guard('web')->user();
        abort_unless($actor !== null, 403);

        $status = (string) $data['status'];
        if ($status === 'failed') {
            return $this->markFailed($deliveryId, $data, $idempotencyKey, $actor);
        }
        if ($status === 'returned') {
            abort_unless($this->isCoordinator($actor), 403, 'Chỉ điều phối viên hoặc quản lý mới được chuyển hoàn đơn.');

            return $this->returnOrder($deliveryId, $data, $idempotencyKey);
        }

        $runner = function () use ($deliveryId, $data, $status, $actor): array {
            $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
            $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

            $coordinator = $this->isCoordinator($actor);
            if (! $coordinator) {
                abort_unless((int) $delivery->assigned_to === (int) $actor->id, 403, 'Bạn chỉ được cập nhật đơn giao hàng được phân công cho mình.');
            }
            abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng, không thể thay đổi trạng thái giao.');

            $allowed = [
                'dispatched' => ['waiting', 'failed'],
                'delivered' => ['dispatched'],
            ];
            abort_unless(
                isset($allowed[$status]) && in_array($delivery->status, $allowed[$status], true),
                409,
                'Chuyển trạng thái giao hàng không hợp lệ ('.$delivery->status.' → '.$status.').'
            );

            $assignee = $coordinator && array_key_exists('assigned_to', $data) && $data['assigned_to'] !== null && $data['assigned_to'] !== ''
                ? (int) $data['assigned_to']
                : ($delivery->assigned_to !== null ? (int) $delivery->assigned_to : null);

            if ($assignee !== null) {
                abort_unless(DB::table('users')->where('id', $assignee)->where('active', true)->exists(), 422, 'Người giao hàng không hợp lệ.');
            }

            $meta = $this->integrations->getDeliveryMeta($deliveryId);
            $batchIds = DB::table('order_batches')->where('order_id', $order->id)->where('status', 'confirmed')->pluck('id');

            $changes = [
                'status' => $status,
                'assigned_to' => $assignee,
                'failure_reason' => null,
                'updated_at' => now(),
            ];
            $completedOrder = false;

            if ($status === 'dispatched') {
                abort_unless(
                    $assignee !== null || ! empty($meta['provider_integration_id']),
                    422,
                    'Vui lòng chọn người giao hàng hoặc đơn vị vận chuyển trước khi xuất giao.'
                );
                abort_if(
                    DB::table('order_batches')->where('order_id', $order->id)->where('status', 'pending')->exists(),
                    409,
                    'Đơn còn lượt gọi món chờ xác nhận.'
                );
                abort_if($batchIds->isEmpty(), 409, 'Đơn chưa có lượt món nào được xác nhận.');
                $liveCount = DB::table('order_items')->whereIn('order_batch_id', $batchIds)->where('status', '!=', 'cancelled')->count();
                abort_if($liveCount === 0, 409, 'Đơn không còn món hợp lệ để xuất giao.');
                abort_if(
                    DB::table('order_items')->whereIn('order_batch_id', $batchIds)->whereNotIn('status', ['ready', 'served', 'cancelled'])->exists(),
                    409,
                    'Món chưa pha xong, chưa thể xuất giao.'
                );

                $changes['dispatched_at'] = $delivery->dispatched_at ?? now();
                $meta['last_dispatched_at'] = now()->toIso8601String();
                $this->integrations->saveDeliveryMeta($deliveryId, $meta);
            }

            if ($status === 'delivered') {
                $due = MoneyService::summarizeOrder($order)['outstanding'];
                $codReceived = (int) ($data['cod_received'] ?? 0);
                abort_unless(
                    $codReceived === $due,
                    422,
                    'Số tiền người giao đã thu phải bằng số tiền còn phải trả ('.MoneyService::formatVnd($due).').'
                );

                $changes['cod_received'] = $codReceived;
                $changes['delivered_at'] = now();

                DB::table('order_items')
                    ->whereIn('order_batch_id', $batchIds)
                    ->where('status', 'ready')
                    ->update([
                        'status' => 'served',
                        'served_by' => (int) $actor->id,
                        'served_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            DB::table('deliveries')->where('id', $deliveryId)->update($changes);

            if ($status === 'delivered') {
                $completedOrder = MoneyService::tryCompleteOrder((int) $order->id);
            }

            OutboxService::publish('delivery.'.$status, 'delivery', $deliveryId, [
                'delivery_id' => $deliveryId,
                'order_id' => (int) $order->id,
                'status' => $status,
                'cod_received' => $changes['cod_received'] ?? null,
            ], $order->branch_id ? (int) $order->branch_id : null);

            AuditService::record(
                'c08.delivery.'.$status,
                'delivery',
                $deliveryId,
                ['cod_received' => $changes['cod_received'] ?? null, 'order_completed' => $completedOrder],
                ['status' => $delivery->status],
                ['status' => $status],
                branchId: $order->branch_id ? (int) $order->branch_id : null,
                actorId: (int) $actor->id
            );

            return [
                'resource_type' => 'delivery',
                'resource_id' => $deliveryId,
                'delivery_id' => $deliveryId,
                'status' => $status,
                'cod_received' => $changes['cod_received'] ?? (int) $delivery->cod_received,
                'order_completed' => $completedOrder,
                'message' => $status === 'dispatched'
                    ? 'Đã xuất giao đơn hàng.'
                    : 'Đã xác nhận giao hàng thành công.',
            ];
        };

        if ($idempotencyKey !== null) {
            return IdempotencyService::run(
                'c08.delivery.status',
                $idempotencyKey,
                ['delivery_id' => $deliveryId, 'status' => $status, 'cod_received' => $data['cod_received'] ?? null],
                $runner,
                actorId: (int) $actor->id
            );
        }

        return DB::transaction($runner, 3);
    }

    /**
     * C08.08 — Ghi nhận giao hàng thất bại kèm lý do bắt buộc & phương án liên hệ/xử lý lại.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function markFailed(int $deliveryId, array $data, ?string $idempotencyKey = null, ?object $actor = null): array
    {
        $actor ??= Auth::guard('web')->user();
        abort_unless($actor !== null, 403);

        $reason = trim((string) ($data['failure_reason'] ?? $data['reason'] ?? ''));
        abort_if($reason === '', 422, 'Vui lòng nhập lý do giao hàng thất bại.');

        $contactAction = trim((string) ($data['contact_action'] ?? 'retry_contact'));
        $contactNote = trim((string) ($data['contact_note'] ?? ''));

        $runner = function () use ($deliveryId, $reason, $contactAction, $contactNote, $actor): array {
            $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
            $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
            abort_unless($order !== null, 404);

            if (! $this->isCoordinator($actor)) {
                abort_unless((int) $delivery->assigned_to === (int) $actor->id, 403, 'Bạn chỉ được cập nhật đơn được phân công cho mình.');
            }
            abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng.');
            abort_unless($delivery->status === 'dispatched', 409, 'Chỉ đơn đang giao mới được ghi nhận giao thất bại.');

            $meta = $this->integrations->getDeliveryMeta($deliveryId);
            $history = is_array($meta['failure_history'] ?? null) ? $meta['failure_history'] : [];
            $history[] = [
                'reason' => $reason,
                'contact_action' => $contactAction,
                'contact_note' => $contactNote,
                'recorded_by' => (int) $actor->id,
                'recorded_at' => now()->toIso8601String(),
            ];

            $meta['contact_action'] = $contactAction;
            $meta['contact_note'] = $contactNote;
            $meta['failed_at'] = now()->toIso8601String();
            $meta['failure_history'] = $history;

            DB::table('deliveries')->where('id', $deliveryId)->update([
                'status' => 'failed',
                'failure_reason' => mb_substr($reason, 0, 255),
                'updated_at' => now(),
            ]);
            $this->integrations->saveDeliveryMeta($deliveryId, $meta);

            OutboxService::publish('delivery.failed', 'delivery', $deliveryId, [
                'delivery_id' => $deliveryId,
                'order_id' => (int) $order->id,
                'failure_reason' => $reason,
                'contact_action' => $contactAction,
            ], $order->branch_id ? (int) $order->branch_id : null);

            AuditService::record(
                'c08.delivery.failed',
                'delivery',
                $deliveryId,
                ['contact_action' => $contactAction, 'contact_note' => $contactNote],
                ['status' => $delivery->status],
                ['status' => 'failed'],
                reason: $reason,
                branchId: $order->branch_id ? (int) $order->branch_id : null,
                actorId: (int) $actor->id
            );

            return [
                'resource_type' => 'delivery',
                'resource_id' => $deliveryId,
                'delivery_id' => $deliveryId,
                'status' => 'failed',
                'failure_reason' => $reason,
                'contact_action' => $contactAction,
                'message' => 'Đã ghi nhận giao hàng thất bại. Có thể phân công giao lại hoặc chuyển trả về.',
            ];
        };

        if ($idempotencyKey !== null) {
            return IdempotencyService::run(
                'c08.delivery.fail',
                $idempotencyKey,
                ['delivery_id' => $deliveryId, 'reason' => $reason, 'contact_action' => $contactAction],
                $runner,
                actorId: (int) $actor->id
            );
        }

        return DB::transaction($runner, 3);
    }

    /**
     * C08.09 — Xử lý đơn bị trả lại (`returned`):
     * - Món chưa pha (pending): releaseForItem (trả giữ chỗ).
     * - Món đã pha (preparing/ready/served): classifyCancelledAfterPrep (ghi hao hụt, KHÔNG cộng lại tồn kho).
     * - Nếu đã thanh toán trước (net_paid > 0): chỉ owner/manager xử lý; tạo hoàn tiền qua PaymentService::recordRefund hoặc ghi chờ hoàn.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function returnOrder(int $deliveryId, array $data, ?string $idempotencyKey = null): array
    {
        $reason = trim((string) ($data['failure_reason'] ?? $data['reason'] ?? ''));
        abort_if($reason === '', 422, 'Vui lòng nhập lý do hoàn trả đơn hàng.');

        $refundAction = (string) ($data['refund_action'] ?? 'refund_now');
        $refundMethod = (string) ($data['refund_method'] ?? 'transfer');
        $actorId = (int) Auth::guard('web')->id();

        $runner = function () use ($deliveryId, $reason, $refundAction, $refundMethod, $actorId, $idempotencyKey): array {
            $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
            $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng, không thể trả lại.');
            abort_unless($delivery->status === 'failed', 409, 'Chỉ xử lý trả hàng sau khi đã ghi nhận giao thất bại.');

            $summaryBefore = MoneyService::summarizeOrder($order);
            $netPaid = (int) $summaryBefore['net_paid'];

            if ($netPaid > 0) {
                abort_unless(
                    RbacService::hasAnyRole(['owner', 'manager']),
                    403,
                    'Chỉ chủ quán hoặc quản lý mới được xử lý hoàn đơn có hoàn tiền.'
                );
            }

            $confirmedBatchIds = DB::table('order_batches')
                ->where('order_id', $order->id)
                ->where('status', 'confirmed')
                ->pluck('id');

            $items = DB::table('order_items')
                ->whereIn('order_batch_id', $confirmedBatchIds)
                ->where('status', '!=', 'cancelled')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $releasedCount = 0;
            $wasteRecordedCount = 0;

            foreach ($items as $item) {
                if ($item->status === 'pending') {
                    if (InventoryService::releaseForItem((int) $item->id)) {
                        $releasedCount++;
                    }
                } elseif (in_array($item->status, ['preparing', 'ready', 'served'], true)) {
                    $wasteRecordedCount += InventoryService::classifyCancelledAfterPrep((int) $item->id, $reason, $actorId);
                }

                DB::table('order_items')->where('id', $item->id)->update([
                    'status' => 'cancelled',
                    'cancel_reason' => mb_substr($reason, 0, 255),
                    'cancelled_by' => $actorId,
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('order_batches')
                ->where('order_id', $order->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'rejection_reason' => mb_substr($reason, 0, 255),
                    'updated_at' => now(),
                ]);

            DB::table('orders')->where('id', $order->id)->update([
                'delivery_fee' => 0,
                'updated_at' => now(),
            ]);

            $refundId = null;
            $pendingRefund = false;
            $meta = $this->integrations->getDeliveryMeta($deliveryId);
            $meta['returned_at'] = now()->toIso8601String();
            $meta['return_reason'] = $reason;

            if ($netPaid > 0) {
                if ($refundAction === 'pending_refund') {
                    $pendingRefund = true;
                    $meta['pending_refund'] = true;
                    $meta['pending_refund_amount'] = $netPaid;
                } else {
                    $refundKey = 'c08-ret-'.$deliveryId.'-'.($idempotencyKey ? substr(md5($idempotencyKey), 0, 16) : (string) Str::uuid());
                    $refundId = PaymentService::recordRefund((int) $order->id, [
                        'method' => $refundMethod,
                        'amount' => $netPaid,
                        'reason' => 'Hoàn tiền đơn giao trả về: '.$reason,
                        'request_key' => $refundKey,
                        'approved_by' => $actorId,
                    ], $actorId);

                    $meta['pending_refund'] = false;
                    $meta['refund_id'] = $refundId;
                    DB::table('orders')->where('id', $order->id)->update([
                        'status' => 'cancelled',
                        'updated_at' => now(),
                    ]);
                }
            } else {
                DB::table('orders')->where('id', $order->id)->update([
                    'status' => 'cancelled',
                    'updated_at' => now(),
                ]);
            }

            DB::table('deliveries')->where('id', $deliveryId)->update([
                'status' => 'returned',
                'failure_reason' => mb_substr($reason, 0, 255),
                'updated_at' => now(),
            ]);
            $this->integrations->saveDeliveryMeta($deliveryId, $meta);

            OutboxService::publish('delivery.returned', 'delivery', $deliveryId, [
                'delivery_id' => $deliveryId,
                'order_id' => (int) $order->id,
                'released_count' => $releasedCount,
                'waste_recorded' => $wasteRecordedCount,
                'refund_id' => $refundId,
                'pending_refund' => $pendingRefund,
            ], $order->branch_id ? (int) $order->branch_id : null);

            AuditService::record(
                'c08.delivery.returned',
                'delivery',
                $deliveryId,
                [
                    'released_count' => $releasedCount,
                    'waste_recorded' => $wasteRecordedCount,
                    'net_paid_before' => $netPaid,
                    'refund_id' => $refundId,
                    'pending_refund' => $pendingRefund,
                ],
                ['status' => $delivery->status],
                ['status' => 'returned'],
                reason: $reason,
                branchId: $order->branch_id ? (int) $order->branch_id : null,
                actorId: $actorId
            );

            return [
                'resource_type' => 'delivery',
                'resource_id' => $deliveryId,
                'delivery_id' => $deliveryId,
                'status' => 'returned',
                'released_count' => $releasedCount,
                'waste_recorded' => $wasteRecordedCount,
                'refund_id' => $refundId,
                'pending_refund' => $pendingRefund,
                'message' => $pendingRefund
                    ? 'Đã hoàn trả đơn và ghi nhận hao hụt; khoản tiền đã thu đang ở trạng thái chờ hoàn.'
                    : 'Đã xử lý trả đơn, ghi nhận hao hụt/trả giữ chỗ và cập nhật hoàn tiền.',
            ];
        };

        if ($idempotencyKey !== null) {
            return IdempotencyService::run(
                'c08.delivery.return',
                $idempotencyKey,
                [
                    'delivery_id' => $deliveryId,
                    'reason' => $reason,
                    'refund_action' => $refundAction,
                    'refund_method' => $refundMethod,
                ],
                $runner,
                actorId: $actorId
            );
        }

        return DB::transaction($runner, 3);
    }

    /**
     * C08.09 — Hoàn tất hoàn tiền cho đơn đã trả về đang ở trạng thái chờ hoàn.
     *
     * @return array<string, mixed>
     */
    public function completePendingRefund(int $deliveryId, string $method, string $reason, string $idempotencyKey): array
    {
        $actorId = (int) Auth::guard('web')->id();

        return IdempotencyService::run(
            'c08.delivery.complete_refund',
            $idempotencyKey,
            ['delivery_id' => $deliveryId, 'method' => $method, 'reason' => $reason],
            function () use ($deliveryId, $method, $reason, $actorId, $idempotencyKey): array {
                $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
                abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
                abort_unless($delivery->status === 'returned', 409, 'Chỉ hoàn tiền chờ xử lý cho đơn đã trả về.');

                $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
                abort_unless($order !== null && $order->status === 'open', 409, 'Đơn hàng không còn số dư chờ hoàn.');

                $summary = MoneyService::summarizeOrder($order);
                $netPaid = (int) $summary['net_paid'];
                abort_if($netPaid <= 0, 409, 'Đơn hàng không còn số dư cần hoàn.');

                $refundId = PaymentService::recordRefund((int) $order->id, [
                    'method' => $method,
                    'amount' => $netPaid,
                    'reason' => $reason,
                    'request_key' => 'c08-pr-'.$deliveryId.'-'.substr(md5($idempotencyKey), 0, 16),
                    'approved_by' => $actorId,
                ], $actorId);

                DB::table('orders')->where('id', $order->id)->update([
                    'status' => 'cancelled',
                    'updated_at' => now(),
                ]);

                $meta = $this->integrations->getDeliveryMeta($deliveryId);
                $meta['pending_refund'] = false;
                $meta['refund_id'] = $refundId;
                $this->integrations->saveDeliveryMeta($deliveryId, $meta);

                AuditService::record('c08.delivery.refund_completed', 'delivery', $deliveryId, [
                    'refund_id' => $refundId,
                    'amount' => $netPaid,
                    'method' => $method,
                ], reason: $reason);

                return [
                    'resource_type' => 'delivery',
                    'resource_id' => $deliveryId,
                    'refund_id' => $refundId,
                    'amount' => $netPaid,
                    'message' => 'Đã hoàn tiền '.MoneyService::formatVnd($netPaid).' và đóng đơn trả hàng.',
                ];
            }
        );
    }

    /**
     * C08.10 — Đối soát tiền COD giao hàng + phí vào ca bán hàng đang mở, chặn đối soát 2 lần.
     *
     * @return array<string, mixed>
     */
    public function reconcile(int $deliveryId, int $amount, string $idempotencyKey): array
    {
        return IdempotencyService::run(
            'c08.delivery.reconcile',
            $idempotencyKey,
            ['delivery_id' => $deliveryId, 'amount' => $amount],
            function () use ($deliveryId, $amount): array {
                $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
                abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
                $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
                abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

                abort_unless($delivery->status === 'delivered', 409, 'Đơn giao thành công rồi mới nhận tiền về quầy được.');
                abort_if($delivery->reconciled_at !== null, 409, 'Tiền của đơn giao này đã nhận về quầy trước đó.');
                abort_unless(
                    (int) $delivery->cod_received > 0 && $amount === (int) $delivery->cod_received,
                    422,
                    'Số tiền người giao nộp không khớp số tiền đã thu của khách.'
                );

                $paymentResult = PaymentService::recordPayment((int) $order->id, [
                    'method' => 'cash',
                    'amount' => $amount,
                    'tendered' => $amount,
                    'request_key' => (string) Str::uuid(),
                ]);

                $reconciledAt = now();
                DB::table('deliveries')->where('id', $deliveryId)->update([
                    'reconciled_at' => $reconciledAt,
                    'updated_at' => $reconciledAt,
                ]);

                DB::table('payments')->where('id', $paymentResult['payment_id'])->update([
                    'reconciled_at' => $reconciledAt,
                    'reconciled_by' => Auth::guard('web')->id(),
                    'reconcile_status' => 'reconciled',
                    'updated_at' => $reconciledAt,
                ]);

                OutboxService::publish('delivery.reconciled', 'delivery', $deliveryId, [
                    'delivery_id' => $deliveryId,
                    'order_id' => (int) $order->id,
                    'payment_id' => $paymentResult['payment_id'],
                    'amount' => $amount,
                ], $order->branch_id ? (int) $order->branch_id : null);

                AuditService::record('c08.delivery.reconciled', 'delivery', $deliveryId, [
                    'order_id' => (int) $order->id,
                    'payment_id' => $paymentResult['payment_id'],
                    'amount' => $amount,
                    'order_completed' => $paymentResult['completed'],
                ], branchId: $order->branch_id ? (int) $order->branch_id : null);

                return [
                    'resource_type' => 'delivery',
                    'resource_id' => $deliveryId,
                    'delivery_id' => $deliveryId,
                    'payment_id' => $paymentResult['payment_id'],
                    'amount' => $amount,
                    'completed' => $paymentResult['completed'],
                    'message' => 'Đã nhận '.MoneyService::formatVnd($amount).' người giao nộp vào ca đang mở.',
                ];
            }
        );
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function hydrateCollection(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $orderIds = $rows->pluck('order_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $deliveryIds = $rows->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $prepMap = $this->prepStatusByOrder($orderIds);
        $metaRows = DB::table('settings')
            ->whereIn('key', array_map(fn (int $id): string => 'c08.delivery_meta.'.$id, $deliveryIds))
            ->pluck('value', 'key');

        return $rows->map(function (object $row) use ($prepMap, $metaRows): object {
            $orderObj = (object) [
                'id' => (int) $row->order_id,
                'status' => (string) $row->order_status,
                'channel' => (string) $row->order_channel,
                'discount_amount' => (int) $row->discount_amount,
                'points_discount' => (int) ($row->points_discount ?? 0),
                'surcharge_amount' => (int) ($row->surcharge_amount ?? 0),
                'tax_amount' => (int) ($row->tax_amount ?? 0),
                'delivery_fee' => (int) ($row->delivery_fee ?? 0),
            ];
            $summary = MoneyService::summarizeOrder($orderObj);
            $metaRaw = $metaRows['c08.delivery_meta.'.(int) $row->id] ?? null;
            $meta = is_string($metaRaw) ? (json_decode($metaRaw, true) ?: []) : [];

            $row->id = (int) $row->id;
            $row->order_id = (int) $row->order_id;
            $row->delivery_zone_id = (int) $row->delivery_zone_id;
            $row->assigned_to = $row->assigned_to !== null ? (int) $row->assigned_to : null;
            $row->delivery_fee = (int) ($row->delivery_fee ?? 0);
            $row->cod_received = (int) ($row->cod_received ?? 0);
            $row->status_label = self::STATUS_LABELS[$row->status] ?? (string) $row->status;
            $row->prep_status = $prepMap[$row->order_id] ?? $this->emptyPrepStatus();
            $row->payment_summary = $summary + [
                'status_label' => OrderLedger::PAYMENT_STATUS_LABELS[$summary['status']] ?? $summary['status'],
            ];
            $row->meta = $meta;

            return $row;
        });
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, array<string, mixed>>
     */
    private function prepStatusByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $items = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orderIds)
            ->where('b.status', 'confirmed')
            ->get(['b.order_id', 'i.status', 'i.quantity'])
            ->groupBy('order_id');

        $pendingBatches = DB::table('order_batches')
            ->whereIn('order_id', $orderIds)
            ->where('status', 'pending')
            ->pluck('order_id')
            ->unique()
            ->all();

        $map = [];
        foreach ($orderIds as $orderId) {
            $lines = $items[$orderId] ?? collect();
            $counts = [
                'pending' => (int) $lines->where('status', 'pending')->sum('quantity'),
                'preparing' => (int) $lines->where('status', 'preparing')->sum('quantity'),
                'ready' => (int) $lines->where('status', 'ready')->sum('quantity'),
                'served' => (int) $lines->where('status', 'served')->sum('quantity'),
                'cancelled' => (int) $lines->where('status', 'cancelled')->sum('quantity'),
            ];
            $activeCount = $counts['pending'] + $counts['preparing'] + $counts['ready'] + $counts['served'];
            $hasPendingBatch = in_array($orderId, $pendingBatches, true);
            $allReady = ! $hasPendingBatch && $activeCount > 0 && $counts['pending'] === 0 && $counts['preparing'] === 0;

            $label = match (true) {
                $hasPendingBatch => 'Có lượt chờ xác nhận',
                $activeCount === 0 && $counts['cancelled'] > 0 => 'Đã hủy hết món',
                $activeCount === 0 => 'Chưa có món',
                $allReady && $counts['ready'] === 0 => 'Đã bàn giao hết',
                $allReady => 'Sẵn sàng giao',
                $counts['preparing'] > 0 || $counts['ready'] > 0 => 'Đang pha chế',
                default => 'Chờ pha chế',
            };

            $map[$orderId] = $counts + [
                'total_active' => $activeCount,
                'all_ready' => $allReady,
                'label' => $label,
            ];
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPrepStatus(): array
    {
        return [
            'pending' => 0,
            'preparing' => 0,
            'ready' => 0,
            'served' => 0,
            'cancelled' => 0,
            'total_active' => 0,
            'all_ready' => false,
            'label' => 'Chưa có món',
        ];
    }
}
