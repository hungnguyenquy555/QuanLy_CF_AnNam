<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Support\ComboLines;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\Stock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DeliveryController extends Controller
{
    private function manager(): bool
    {
        return in_array(auth()->user()->role, ['owner', 'manager', 'cashier'], true);
    }

    public function index(): View
    {
        $deliveries = DB::table('deliveries as d')->join('orders as o', 'o.id', '=', 'd.order_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.assigned_to')->join('delivery_zones as z', 'z.id', '=', 'd.delivery_zone_id')
            ->when(! $this->manager(), fn ($query) => $query->where('d.assigned_to', auth()->id()))
            ->select('d.*', 'o.delivery_fee', 'u.name as courier', 'z.name as zone_name')->orderByDesc('d.id')->limit(60)->get();

        return view('staff.deliveries', [
            'deliveries' => $deliveries, 'manager' => $this->manager(),
            'zones' => $this->manager() ? DB::table('delivery_zones')->get() : collect(),
            'staff' => $this->manager() ? DB::table('users')->where('active', true)->get(['id', 'name']) : collect(),
        ]);
    }

    public function zone(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:100|unique:delivery_zones,name', 'description' => 'required|string|max:255', 'fee' => 'required|integer|min:0|max:1000000']);
        DB::table('delivery_zones')->insert($data + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Đã thêm vùng giao hàng và mức phí.');
    }

    public function create(): View
    {
        $this->role(['owner', 'manager', 'cashier']);

        return view('staff.order', [
            'table' => null, 'catalog' => OrderItems::catalog(false), 'combos' => ComboLines::catalog(ComboLines::DELIVERY), 'formAction' => route('staff.deliveries.store'),
            'backUrl' => route('staff.deliveries'), 'heading' => 'Tạo đơn giao hàng', 'cartKey' => 'delivery',
            'deliveryZones' => DB::table('delivery_zones')->where('active', true)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(OrderItems::rules() + [
            'delivery_zone_id' => 'required|integer|exists:delivery_zones,id', 'recipient' => 'required|string|max:80',
            'phone' => 'required|string|max:25', 'address' => 'required|string|max:255', 'address_verified' => 'accepted',
        ]);
        DB::transaction(function () use ($data) {
            if (DB::table('order_batches')->where('request_key', $data['request_key'])->exists()) {
                return;
            }
            $zone = DB::table('delivery_zones')->where('id', $data['delivery_zone_id'])->where('active', true)->lockForUpdate()->first();
            abort_unless($zone, 409, 'Khu vực không nhận giao hàng.');
            $orderId = DB::table('orders')->insertGetId([
                'channel' => 'delivery', 'source' => 'pos', 'status' => 'open', 'delivery_fee' => $zone->fee,
                'contact_name' => $data['recipient'], 'contact_phone' => $data['phone'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $batch = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'source' => 'pos', 'request_key' => $data['request_key'], 'receipt_token' => Str::random(48),
                'status' => 'confirmed', 'confirmed_by' => auth()->id(), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderItems::insert($batch, $data['items'], false, ComboLines::DELIVERY);
            Stock::reserveForBatch($batch);
            $id = DB::table('deliveries')->insertGetId([
                'order_id' => $orderId, 'delivery_zone_id' => $zone->id, 'recipient' => $data['recipient'], 'phone' => $data['phone'], 'address' => $data['address'],
                'status' => 'waiting', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('delivery.created', 'delivery', $id);
            ReceiptPrinter::queueTicket($batch);
        }, 3);

        return redirect()->route('staff.deliveries')->with('success', 'Đã tạo đơn giao và chuyển món tới pha chế.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'status' => 'required|in:waiting,dispatched,delivered,failed,returned',
            'assigned_to' => 'nullable|integer|exists:users,id', 'failure_reason' => 'nullable|required_if:status,failed,returned|string|max:255',
            'cod_received' => 'nullable|integer|min:0|max:1000000000',
        ]);
        DB::transaction(function () use ($id, $data) {
            $initial = DB::table('deliveries')->find($id);
            abort_unless($initial, 404);
            $order = DB::table('orders')->where('id', $initial->order_id)->lockForUpdate()->first();
            $delivery = DB::table('deliveries')->where('id', $id)->lockForUpdate()->first();
            abort_unless($this->manager() || $delivery->assigned_to === auth()->id(), 403);
            abort_unless($order->status === 'open', 409);
            if ($delivery->status === $data['status'] && $data['status'] !== 'waiting') {
                return;
            }
            $allowed = ['waiting' => ['waiting'], 'dispatched' => ['waiting', 'failed'], 'delivered' => ['dispatched'], 'failed' => ['dispatched'], 'returned' => ['failed']];
            abort_unless(in_array($delivery->status, $allowed[$data['status']], true), 409, 'Trạng thái giao không hợp lệ.');
            $assignee = $this->manager() ? ($data['assigned_to'] ?? $delivery->assigned_to) : $delivery->assigned_to;
            if ($assignee) {
                abort_unless(DB::table('users')->where('id', $assignee)->where('active', true)->exists(), 422);
            }
            $changes = ['status' => $data['status'], 'assigned_to' => $assignee, 'failure_reason' => $data['failure_reason'] ?? null, 'updated_at' => now()];
            $batchIds = DB::table('order_batches')->where('order_id', $order->id)->where('status', 'confirmed')->pluck('id');
            if ($data['status'] === 'dispatched') {
                abort_unless($assignee, 422, 'Chọn người giao hàng.');
                abort_if(DB::table('order_items')->whereIn('order_batch_id', $batchIds)->whereNotIn('status', ['ready', 'served', 'cancelled'])->exists(), 409, 'Món chưa pha xong.');
                $changes['dispatched_at'] = now();
            }
            if ($data['status'] === 'delivered') {
                $due = OrderLedger::summary($order)['outstanding'];
                abort_unless((int) ($data['cod_received'] ?? 0) === $due, 422, 'Số tiền COD thực thu phải bằng số tiền còn phải trả.');
                $changes['cod_received'] = $due;
                $changes['delivered_at'] = now();
                DB::table('order_items')->whereIn('order_batch_id', $batchIds)->where('status', 'ready')->update(['status' => 'served', 'updated_at' => now()]);
            }
            if ($data['status'] === 'returned') {
                DB::table('order_items')->whereIn('order_batch_id', $batchIds)->where('status', '!=', 'cancelled')->update([
                    'status' => 'cancelled', 'cancel_reason' => $data['failure_reason'], 'cancelled_by' => auth()->id(), 'cancelled_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('orders')->where('id', $order->id)->update(['delivery_fee' => 0, 'status' => OrderLedger::summary($order)['net_paid'] === 0 ? 'cancelled' : 'open', 'updated_at' => now()]);
            }
            DB::table('deliveries')->where('id', $id)->update($changes);
            if ($data['status'] === 'delivered') {
                OrderLedger::tryComplete($order->id);
            }
            $this->audit('delivery.'.$data['status'], 'delivery', $id, ['cod_received' => $changes['cod_received'] ?? null]);
        }, 3);

        return back()->with('success', 'Đã cập nhật giao hàng.');
    }

    public function reconcile(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $request->validate(['amount' => 'required|integer|min:1|max:1000000000', 'received' => 'accepted']);

        return DB::transaction(function () use ($request, $id) {
            $initial = DB::table('deliveries')->find($id);
            abort_unless($initial, 404);
            DB::table('orders')->where('id', $initial->order_id)->lockForUpdate()->first();
            $delivery = DB::table('deliveries')->where('id', $id)->lockForUpdate()->first();
            abort_unless($delivery->status === 'delivered', 409);
            if ($delivery->reconciled_at) {
                return back()->with('success', 'COD đã đối soát trước đó.');
            }
            abort_unless((int) $request->input('amount') === $delivery->cod_received && $delivery->cod_received > 0, 422, 'Tiền bàn giao không khớp COD thực thu.');
            $request->merge(['method' => 'cash', 'request_key' => (string) Str::uuid(), 'tendered' => $delivery->cod_received]);
            $request->attributes->set('delivery.reconcile_id', $id);
            $response = app(OrderController::class)->pay($request, $delivery->order_id);
            DB::table('deliveries')->where('id', $id)->update(['reconciled_at' => now(), 'updated_at' => now()]);
            $this->audit('delivery.reconciled', 'delivery', $id);

            return $response;
        }, 3);
    }
}
