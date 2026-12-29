<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C08_Delivery\DeliveryIntegrationService;
use App\Domains\Operations\Services\C08_Delivery\DeliveryOrderService;
use App\Domains\Operations\Services\C08_Delivery\DeliveryStatsService;
use App\Domains\Operations\Services\C08_Delivery\DeliveryZoneService;
use App\Domains\Shared\DomainController;
use App\Support\ComboLines;
use App\Support\OrderItems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Module C08 — Quản lý giao hàng (C08.01..C08.12).
 */
final class C08_DeliveryController extends DomainController
{
    public function __construct(
        private readonly DeliveryOrderService $orders,
        private readonly DeliveryZoneService $zones,
        private readonly DeliveryIntegrationService $integrations,
        private readonly DeliveryStatsService $stats,
    ) {}

    /**
     * C08.01, C08.05 — Danh sách điều phối giao hàng (shipper chỉ xem đơn của mình).
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);

        $filters = $request->validate([
            'status' => 'nullable|in:waiting,dispatched,delivered,failed,returned',
            'zone_id' => 'nullable|integer',
            'reconciled' => 'nullable|in:pending,done',
            'q' => 'nullable|string|max:100',
        ]);

        $actor = Auth::guard('web')->user();
        $isCoordinator = $this->orders->isCoordinator($actor);
        $isAdmin = $this->orders->isAdmin($actor);
        $deliveries = $this->orders->listDeliveries($filters, $actor);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $deliveries->values(),
                'is_coordinator' => $isCoordinator,
            ]);
        }

        return view('ops.c08.index', [
            'deliveries' => $deliveries,
            'isCoordinator' => $isCoordinator,
            'isAdmin' => $isAdmin,
            'zones' => $isCoordinator ? $this->zones->listZones() : collect(),
            'unattachedOrders' => $isCoordinator ? $this->orders->listUnattachedDeliveryOrders() : collect(),
            'couriers' => $isCoordinator
                ? DB::table('users')
                    ->where('active', true)
                    ->whereIn('role', ['waiter', 'cashier', 'manager', 'owner'])
                    ->orderBy('name')
                    ->get(['id', 'name', 'role'])
                : collect(),
            'providers' => $isCoordinator ? $this->integrations->listProviders(true) : collect(),
            'filters' => $filters,
            'statusLabels' => DeliveryOrderService::STATUS_LABELS,
            'contactActions' => DeliveryOrderService::CONTACT_ACTIONS,
        ]);
    }

    /**
     * C08.01, C08.02 — Trang tạo đơn giao hàng mới, dùng chung trang gọi món của quầy (nhiều món, size, topping).
     */
    public function create(): View
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        return view('staff.order', [
            'table' => null, 'catalog' => OrderItems::catalog(false), 'combos' => ComboLines::catalog(ComboLines::DELIVERY), 'formAction' => route('c08.orders.store'),
            'backUrl' => route('c08.index'), 'heading' => 'Tạo đơn giao hàng', 'cartKey' => 'delivery',
            'deliveryZones' => $this->zones->listZones(true),
            'couriers' => DB::table('users')
                ->where('active', true)
                ->whereIn('role', ['waiter', 'cashier', 'manager', 'owner'])
                ->orderBy('name')
                ->get(['id', 'name', 'role']),
        ]);
    }

    /**
     * C08.01, C08.02, C08.04 — Lưu đơn giao hàng mới đã xác nhận.
     */
    public function storeOrder(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate(OrderItems::rules() + [
            'delivery_zone_id' => 'required|integer|exists:delivery_zones,id',
            'recipient' => 'required|string|max:80',
            'phone' => 'required|string|max:25',
            'address' => 'required|string|max:255',
            'distance_km' => 'nullable|numeric|min:0|max:200',
            'apply_surcharge' => 'nullable|boolean',
            'assigned_to' => 'nullable|integer|exists:users,id',
            'note' => 'nullable|string|max:255',
        ], [
            'delivery_zone_id.required' => 'Vui lòng chọn khu vực giao hàng.',
            'recipient.required' => 'Vui lòng nhập tên người nhận.',
            'phone.required' => 'Vui lòng nhập số điện thoại người nhận.',
            'address.required' => 'Vui lòng nhập địa chỉ giao hàng.',
        ]);

        $key = $this->resolveKey($request, (string) $data['request_key']);
        $result = $this->orders->storeOrder($data + [
            'apply_surcharge' => $request->boolean('apply_surcharge'),
        ], $key);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['message'],
                'data' => $result,
            ], ($result['_replayed'] ?? false) ? 200 : 201);
        }

        return redirect()->route('c08.show', $result['delivery_id'])->with('success', $result['message']);
    }

    /**
     * C08.01 — Tiếp nhận đơn orders.channel = 'delivery' có sẵn vào điều phối giao hàng.
     */
    public function attachOrder(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'delivery_zone_id' => 'required|integer|exists:delivery_zones,id',
            'recipient' => 'nullable|string|max:80',
            'phone' => 'nullable|string|max:25',
            'address' => 'required|string|max:255',
            'distance_km' => 'nullable|numeric|min:0|max:200',
            'apply_surcharge' => 'nullable|boolean',
            'recalculate_fee' => 'nullable|boolean',
        ]);

        $result = $this->orders->attachOrder($orderId, $data + [
            'apply_surcharge' => $request->boolean('apply_surcharge'),
            'recalculate_fee' => $request->boolean('recalculate_fee'),
        ], $this->resolveKey($request));

        return $this->respond($request, $result, route('c08.show', $result['delivery_id']));
    }

    /**
     * C08.02, C08.04 — Kiểm tra địa chỉ, vùng phục vụ và dự tính phí giao hàng bằng số nguyên VND.
     */
    public function verifyAddress(Request $request): JsonResponse|RedirectResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'delivery_zone_id' => 'required|integer',
            'phone' => 'required|string|max:25',
            'address' => 'required|string|max:255',
            'distance_km' => 'nullable|numeric|min:0|max:200',
            'order_subtotal' => 'nullable|integer|min:0|max:1000000000',
            'apply_surcharge' => 'nullable|boolean',
        ]);

        $verification = $this->zones->verifyAddress($data + [
            'apply_surcharge' => $request->boolean('apply_surcharge'),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $verification,
            ], $verification['serviceable'] ? 200 : 422);
        }

        if (! $verification['serviceable']) {
            return back()->withErrors(['address' => $verification['reason']])->withInput();
        }

        return back()->with('success', 'Địa chỉ hợp lệ trong khu vực '.$verification['zone']->name.'.');
    }

    /**
     * C08.03, C08.04 — Trang cấu hình khu vực và quy tắc phí giao hàng (chỉ owner, manager).
     */
    public function zones(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $zones = $this->zones->listZones();

        if ($request->expectsJson()) {
            return response()->json(['data' => $zones->values()]);
        }

        return view('ops.c08.zones', [
            'zones' => $zones,
        ]);
    }

    /**
     * C08.03 — Thêm khu vực giao hàng mới (chỉ owner, manager).
     */
    public function storeZone(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'required|string|max:255',
            'fee' => 'required|integer|min:0|max:10000000',
            'max_distance_km' => 'nullable|numeric|min:0|max:200',
            'boundary_notes' => 'nullable|string|max:255',
            'surcharge_amount' => 'nullable|integer|min:0|max:10000000',
            'surcharge_label' => 'nullable|string|max:120',
            'free_shipping_threshold' => 'nullable|integer|min:0|max:1000000000',
            'active' => 'nullable|boolean',
        ]);

        $zone = $this->zones->saveZone($data + [
            'active' => $request->has('active') ? $request->boolean('active') : true,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã thêm khu vực giao hàng '.$zone->name.'.', 'data' => $zone], 201);
        }

        return redirect()->route('c08.zones')->with('success', 'Đã thêm khu vực giao hàng '.$zone->name.'.');
    }

    /**
     * C08.03 — Cập nhật thông tin khu vực giao hàng (chỉ owner, manager).
     */
    public function updateZone(Request $request, int $zoneId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'required|string|max:255',
            'fee' => 'required|integer|min:0|max:10000000',
            'max_distance_km' => 'nullable|numeric|min:0|max:200',
            'boundary_notes' => 'nullable|string|max:255',
            'active' => 'nullable|boolean',
        ]);

        $payload = $data;
        if ($request->has('active') || $request->boolean('form_submitted')) {
            $payload['active'] = $request->boolean('active');
        }

        $zone = $this->zones->saveZone($payload, $zoneId);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật khu vực '.$zone->name.'.', 'data' => $zone]);
        }

        return redirect()->route('c08.zones')->with('success', 'Đã cập nhật khu vực '.$zone->name.'.');
    }

    /**
     * C08.03 — Bật / tắt khu vực giao hàng (chỉ owner, manager).
     */
    public function toggleZone(Request $request, int $zoneId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $active = $request->has('active') ? $request->boolean('active') : null;
        $zone = $this->zones->toggleZone($zoneId, $active);
        $message = $zone->active ? 'Đã bật khu vực '.$zone->name.'.' : 'Đã tạm ngừng khu vực '.$zone->name.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $zone]);
        }

        return back()->with('success', $message);
    }

    /**
     * C08.04 — Thiết lập phí cơ bản, phụ phí và ngưỡng miễn phí giao hàng (chỉ owner, manager).
     */
    public function saveFeeRules(Request $request, int $zoneId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $data = $request->validate([
            'fee' => 'nullable|integer|min:0|max:10000000',
            'surcharge_amount' => 'required|integer|min:0|max:10000000',
            'surcharge_label' => 'nullable|string|max:120',
            'free_shipping_threshold' => 'required|integer|min:0|max:1000000000',
            'max_distance_km' => 'nullable|numeric|min:0|max:200',
        ]);

        $zone = $this->zones->saveFeeRules($zoneId, $data);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu quy tắc phí cho khu vực '.$zone->name.'.', 'data' => $zone]);
        }

        return back()->with('success', 'Đã lưu quy tắc phí cho khu vực '.$zone->name.'.');
    }

    /**
     * C08.01, C08.05..C08.11 — Chi tiết đơn giao hàng (kiểm tra quyền riêng tư địa chỉ/SĐT).
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);

        $actor = Auth::guard('web')->user();
        $delivery = $this->orders->show($id, $actor);
        $isCoordinator = $this->orders->isCoordinator($actor);
        $isAdmin = $this->orders->isAdmin($actor);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $delivery,
                'is_coordinator' => $isCoordinator,
            ]);
        }

        return view('ops.c08.show', [
            'delivery' => $delivery,
            'isCoordinator' => $isCoordinator,
            'isAdmin' => $isAdmin,
            'couriers' => $isCoordinator
                ? DB::table('users')
                    ->where('active', true)
                    ->whereIn('role', ['waiter', 'cashier', 'manager', 'owner'])
                    ->orderBy('name')
                    ->get(['id', 'name', 'role'])
                : collect(),
            'providers' => $isCoordinator ? $this->integrations->listProviders(true) : collect(),
            'statusLabels' => DeliveryOrderService::STATUS_LABELS,
            'contactActions' => DeliveryOrderService::CONTACT_ACTIONS,
        ]);
    }

    /**
     * C08.05 — Phân công người giao hàng nội bộ hoặc đơn vị vận chuyển.
     */
    public function assign(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'assigned_to' => 'nullable|integer|exists:users,id',
            'provider_integration_id' => 'nullable|integer|exists:system_integrations,id',
            'tracking_code' => 'nullable|string|max:80',
        ]);

        $result = $this->orders->assign($id, $data);

        return $this->respond($request, $result);
    }

    /**
     * C08.06, C08.07 — Cập nhật trạng thái giao hàng tách biệt pha chế & tiền.
     */
    public function updateStatus(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);

        $data = $request->validate([
            'status' => 'required|in:dispatched,delivered,failed,returned',
            'assigned_to' => 'nullable|integer|exists:users,id',
            'cod_received' => 'nullable|integer|min:0|max:1000000000',
            'failure_reason' => 'nullable|required_if:status,failed,returned|string|max:255',
            'contact_action' => 'nullable|in:retry_contact,reschedule,return_to_shop',
            'contact_note' => 'nullable|string|max:255',
            'refund_action' => 'nullable|in:refund_now,pending_refund',
            'refund_method' => 'nullable|in:cash,transfer,card,ewallet',
        ]);

        $result = $this->orders->updateStatus(
            $id,
            $data,
            $this->optionalKey($request),
            Auth::guard('web')->user()
        );

        return $this->respond($request, $result);
    }

    /**
     * C08.08 — Ghi nhận giao hàng thất bại kèm lý do và phương án liên hệ lại.
     */
    public function markFailed(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);

        $data = $request->validate([
            'failure_reason' => 'required|string|max:255',
            'contact_action' => 'nullable|in:retry_contact,reschedule,return_to_shop',
            'contact_note' => 'nullable|string|max:255',
        ], [
            'failure_reason.required' => 'Vui lòng nhập lý do giao hàng thất bại.',
        ]);

        $result = $this->orders->markFailed(
            $id,
            $data,
            $this->optionalKey($request),
            Auth::guard('web')->user()
        );

        return $this->respond($request, $result);
    }

    /**
     * C08.09 — Xử lý đơn bị trả lại (hao hụt sau pha / trả giữ chỗ trước pha / hoàn tiền nếu đã thanh toán).
     */
    public function returnOrder(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'failure_reason' => 'required|string|max:255',
            'refund_action' => 'nullable|in:refund_now,pending_refund',
            'refund_method' => 'nullable|in:cash,transfer,card,ewallet',
        ], [
            'failure_reason.required' => 'Vui lòng nhập lý do hoàn trả đơn hàng.',
        ]);

        $result = $this->orders->returnOrder($id, $data, $this->optionalKey($request));

        return $this->respond($request, $result);
    }

    /**
     * C08.09 — Hoàn tất hoàn tiền đang ở trạng thái chờ hoàn (chỉ owner, manager).
     */
    public function completePendingRefund(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $data = $request->validate([
            'method' => 'required|in:cash,transfer,card,ewallet',
            'reason' => 'required|string|max:255',
        ]);

        $result = $this->orders->completePendingRefund(
            $id,
            $data['method'],
            $data['reason'],
            $this->resolveKey($request)
        );

        return $this->respond($request, $result);
    }

    /**
     * C08.10 — Đối soát tiền COD thực thu vào ca bán hàng đang mở.
     */
    public function reconcile(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'amount' => 'required|integer|min:1|max:1000000000',
            'received' => 'accepted',
        ], [
            'received.accepted' => 'Vui lòng xác nhận đã nhận và kiểm đếm đủ tiền COD.',
        ]);

        $result = $this->orders->reconcile(
            $id,
            (int) $data['amount'],
            $this->resolveKey($request)
        );

        return $this->respond($request, $result);
    }

    /**
     * C08.11 — Trang quản lý tích hợp đơn vị vận chuyển & hàng đợi retry (chỉ owner, manager).
     */
    public function integrations(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $providers = $this->integrations->listProviders();
        $retryQueue = $this->integrations->listRetryQueue();

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $providers->values(),
                'retry_queue' => $retryQueue->values(),
            ]);
        }

        return view('ops.c08.integrations', [
            'providers' => $providers,
            'retryQueue' => $retryQueue,
            'providerLabels' => DeliveryIntegrationService::PROVIDER_LABELS,
            'defaultStatusMap' => DeliveryIntegrationService::DEFAULT_STATUS_MAP,
        ]);
    }

    /**
     * C08.11 — Lưu cấu hình ĐVVC, mã hóa & che secret (chỉ owner, manager).
     */
    public function saveIntegration(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'provider_code' => 'required|in:ahamove,grab_express,ghn,lalamove,custom',
            'endpoint' => 'nullable|url:http,https|max:300',
            'api_key' => 'nullable|string|max:500',
            'mode' => 'nullable|in:sandbox,http',
            'timeout_seconds' => 'nullable|integer|min:1|max:60',
            'active' => 'nullable|boolean',
            'status_mapping' => 'nullable|array',
        ]);

        $provider = $this->integrations->saveProvider($data + [
            'active' => $request->has('active') ? $request->boolean('active') : true,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã lưu cấu hình đơn vị vận chuyển '.$provider->name.'.',
                'data' => $provider,
            ]);
        }

        return redirect()->route('c08.integrations')->with('success', 'Đã lưu cấu hình đơn vị vận chuyển '.$provider->name.'.');
    }

    /**
     * C08.11 — Tạo vận đơn qua adapter ĐVVC.
     */
    public function createShipment(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'integration_id' => 'required|integer|exists:system_integrations,id',
            'simulate_failure' => 'nullable|boolean',
        ]);

        $result = $this->integrations->createShipment(
            $id,
            (int) $data['integration_id'],
            $this->resolveKey($request),
            $request->boolean('simulate_failure')
        );

        return $this->respond($request, $result);
    }

    /**
     * C08.11 — Đồng bộ trạng thái từ ĐVVC qua bảng ánh xạ trạng thái.
     */
    public function syncProviderStatus(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $data = $request->validate([
            'integration_id' => 'required|integer|exists:system_integrations,id',
            'external_status' => 'required|string|max:60',
            'cod_received' => 'nullable|integer|min:0|max:1000000000',
            'failure_reason' => 'nullable|string|max:255',
        ]);

        $mappedStatus = $this->integrations->mapExternalStatus((int) $data['integration_id'], $data['external_status']);

        $meta = $this->integrations->getDeliveryMeta($id);
        $meta['external_status'] = strtoupper(trim($data['external_status']));
        $this->integrations->saveDeliveryMeta($id, $meta);

        $result = $this->orders->updateStatus($id, [
            'status' => $mappedStatus,
            'cod_received' => $data['cod_received'] ?? null,
            'failure_reason' => $data['failure_reason'] ?? ($mappedStatus === 'failed' || $mappedStatus === 'returned'
                ? 'ĐVVC báo trạng thái: '.$data['external_status']
                : null),
        ], $this->optionalKey($request), Auth::guard('web')->user());

        $result['mapped_status'] = $mappedStatus;
        $result['external_status'] = strtoupper(trim($data['external_status']));

        return $this->respond($request, $result);
    }

    /**
     * C08.11 — Thử gửi lại sự kiện vận đơn thất bại trong outbox_events (chỉ owner, manager).
     */
    public function retryOutbox(Request $request, int $outboxId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);

        $result = $this->integrations->retryOutbox($outboxId);

        if ($request->expectsJson()) {
            return response()->json(['message' => $result['message'], 'data' => $result], $result['ok'] ? 200 : 502);
        }

        return back()->with($result['ok'] ? 'success' : 'warning', $result['message']);
    }

    /**
     * C08.12 — Thống kê hiệu quả giao hàng.
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        $filters = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        $stats = $this->stats->summary($filters['from'] ?? null, $filters['to'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['data' => $stats]);
        }

        return view('ops.c08.stats', [
            'stats' => $stats,
            'filters' => $filters,
        ]);
    }

    private function resolveKey(Request $request, ?string $fallback = null): string
    {
        $raw = $request->header('Idempotency-Key') ?: $request->input('request_key') ?: $fallback;
        if (is_string($raw) && trim($raw) !== '') {
            return mb_substr(trim($raw), 0, 100);
        }

        return (string) Str::uuid();
    }

    private function optionalKey(Request $request): ?string
    {
        $raw = $request->header('Idempotency-Key') ?: $request->input('request_key');

        return is_string($raw) && trim($raw) !== '' ? mb_substr(trim($raw), 0, 100) : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(Request $request, array $result, ?string $redirectUrl = null): RedirectResponse|JsonResponse
    {
        $message = (string) ($result['message'] ?? 'Đã cập nhật.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result]);
        }

        return ($redirectUrl ? redirect($redirectUrl) : back())->with('success', $message);
    }
}
