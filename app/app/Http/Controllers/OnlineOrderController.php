<?php

namespace App\Http\Controllers;

use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\Website;
use App\Support\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Online pickup orders from the website (SRS A06). The order waits for the counter to accept it, like a QR
 * order, and is paid when the guest collects it. Delivery stays off until the shop has a real delivery process.
 */
class OnlineOrderController extends Controller
{
    /**
     * A pickup time the cart page offered stays valid this many minutes, so a guest who picked the earliest time
     * can finish the form. The shop still confirms the order before the time is promised (SRS A06).
     */
    private const SLOT_GRACE_MINUTES = 10;

    private const GUEST_CANCEL_REASON = 'Khách đã hủy đơn';

    /**
     * Vietnamese messages for the checkout form. Item errors only happen with an old or damaged cart.
     */
    private const MESSAGES = [
        'request_key.*' => 'Trang giỏ hàng đã cũ. Hãy tải lại trang rồi gửi đơn lại.',
        'items.required' => 'Giỏ hàng đang trống. Hãy chọn món trước khi đặt.',
        'items.min' => 'Giỏ hàng đang trống. Hãy chọn món trước khi đặt.',
        'items.max' => 'Mỗi đơn có tối đa :max dòng món.',
        'items.*' => 'Giỏ hàng chưa hợp lệ. Hãy tải lại trang giỏ hàng.',
        'items.*.product_id.*' => 'Có món trong giỏ không còn trong thực đơn. Hãy xem lại giỏ hàng.',
        'items.*.quantity.*' => 'Số lượng mỗi món từ 1 đến 20.',
        'items.*.topping_ids.max' => 'Mỗi món chọn tối đa :max topping.',
        'items.*.note.*' => 'Ghi chú mỗi món tối đa 300 ký tự.',
        'items.*.*.*' => 'Có món trong giỏ chưa hợp lệ. Hãy xem lại giỏ hàng.',
        'items.*.*.*.*' => 'Có món trong giỏ chưa hợp lệ. Hãy xem lại giỏ hàng.',
        'name.required' => 'Hãy nhập tên người nhận.',
        'name.*' => 'Tên người nhận tối đa 80 ký tự.',
        'phone.required' => 'Hãy nhập số điện thoại.',
        'phone.*' => 'Số điện thoại chưa đúng (8 đến 15 chữ số).',
        'pickup_at.required' => 'Hãy chọn giờ đến lấy món.',
        'pickup_at.*' => 'Giờ lấy món chưa hợp lệ. Hãy chọn lại.',
        'pay_method.*' => 'Hãy chọn cách thanh toán khi nhận món.',
        'expected_total.*' => 'Hãy tải lại trang giỏ hàng để kiểm tra tổng tiền rồi gửi lại.',
        'website.*' => 'Không gửi được đơn. Hãy tải lại trang rồi thử lại.',
    ];

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(OrderItems::rules() + [
            'name' => 'required|string|max:80',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 .]{8,15}$/'],
            'pickup_at' => 'required|date_format:Y-m-d H:i',
            'pay_method' => 'required|in:cash,transfer',
            'expected_total' => 'required|integer|min:0',
            'voucher_code' => 'nullable|string|max:40',
            'website' => 'prohibited',
        ], self::MESSAGES);
        // The same request sent again (double tap, retry on a slow network) gives back the same order (BR-06).
        if ($token = $this->replayed($data)) {
            return $this->placed($token);
        }
        $now = CarbonImmutable::now();
        $slots = collect(Website::pickupSlots($now))->merge(Website::pickupSlots($now->subMinutes(self::SLOT_GRACE_MINUTES)))
            ->map(fn (CarbonImmutable $slot) => $slot->format('Y-m-d H:i'))->unique();
        abort_if($slots->isEmpty(), 409, 'Quán hiện không nhận đặt món trực tuyến (ngoài giờ mở cửa hoặc đã tạm dừng). Bạn có thể gọi điện cho quán.');
        abort_unless($slots->contains($data['pickup_at']), 422, 'Giờ lấy món này không còn nhận. Hãy chọn giờ khác.');
        $customerId = Auth::guard('customer')->id();

        for ($attempt = 1; ; $attempt++) {
            try {
                $token = DB::transaction(fn () => $this->create($data, $customerId), 3);
                break;
            } catch (UniqueConstraintViolationException $exception) {
                // Two requests at the same moment: the same order sent twice, or two orders given the same number.
                $token = $this->replayed($data);
                if ($token !== null) {
                    break;
                }
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }

        return $this->placed($token);
    }

    public function show(string $token): Response
    {
        $order = DB::table('orders')->where('tracking_token', $token)->where('source', 'web')->first();
        abort_unless($order, 404);
        $batch = DB::table('order_batches')->where('order_id', $order->id)->orderBy('id')->first();
        abort_unless($batch, 404);
        $items = DB::table('order_items')->where('order_batch_id', $batch->id)->orderBy('id')->get();
        $summary = OrderLedger::summary($order);
        $stage = $this->stage($order, $batch, $items);

        // The link alone opens the order, so browsers and proxies must not keep a copy.
        return response()->view('site.order', compact('order', 'batch', 'items', 'summary', 'stage'))
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Cancel while the shop has not accepted the order yet (SRS A06.12). After that the guest contacts the shop.
     */
    public function cancel(string $token): RedirectResponse
    {
        DB::transaction(function () use ($token) {
            $order = DB::table('orders')->where('tracking_token', $token)->where('source', 'web')->lockForUpdate()->first();
            abort_unless($order, 404);
            $batch = DB::table('order_batches')->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->first();
            abort_unless($batch, 404);
            abort_unless($order->status === 'open' && $batch->status === 'pending', 409, 'Quán đã nhận đơn nên không hủy trực tuyến được. Hãy gọi cho quán để được hỗ trợ.');
            DB::table('order_batches')->where('id', $batch->id)->update(['status' => 'rejected', 'rejection_reason' => self::GUEST_CANCEL_REASON, 'updated_at' => now()]);
            DB::table('order_items')->where('order_batch_id', $batch->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('audit_logs')->insert([
                'user_id' => null, 'action' => 'order.web_cancelled', 'subject_type' => 'order', 'subject_id' => $order->id,
                'details' => json_encode(['by' => 'guest']), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return redirect()->route('site.order', $token)->with('guest_notice', 'Đã hủy đơn.');
    }

    /**
     * Price the cart again, check the pickup time still has room, then save the order with one pending batch.
     * Call inside a transaction.
     *
     * @param  array<string, mixed>  $data
     */
    private function create(array $data, ?int $customerId): string
    {
        $rows = OrderItems::price($data['items'], false);
        $total = (int) array_sum(array_column($rows, 'line_total'));
        abort_if($total !== (int) $data['expected_total'], 409, 'Giá món vừa thay đổi. Tổng mới là '.number_format($total, 0, ',', '.').' ₫. Hãy xem lại giỏ hàng rồi đặt lại.');
        $pickupAt = CarbonImmutable::createFromFormat('Y-m-d H:i|', $data['pickup_at']);
        // Optional cap on online orders per pickup time (SRS A06.04); 0 or unset means no cap.
        $capacity = ShopSettings::int('pickup_slot_capacity');
        if ($capacity > 0) {
            $taken = DB::table('orders')->where('source', 'web')->where('status', '!=', 'cancelled')
                ->where('pickup_at', $pickupAt->format('Y-m-d H:i:s'))->count();
            abort_if($taken >= $capacity, 422, 'Giờ '.$pickupAt->format('H:i').' quán đã nhận đủ đơn mang đi. Hãy chọn giờ khác.');
        }
        $pickupDate = $pickupAt->toDateString();
        $pickupNumber = (int) DB::table('orders')->where('pickup_date', $pickupDate)->lockForUpdate()->max('pickup_number') + 1;
        $token = Str::random(40);
        $orderId = DB::table('orders')->insertGetId([
            'table_session_id' => null, 'channel' => 'takeaway', 'source' => 'web', 'customer_id' => $customerId,
            'contact_name' => $data['name'], 'contact_phone' => $data['phone'],
            'pickup_date' => $pickupDate, 'pickup_number' => $pickupNumber, 'pickup_at' => $pickupAt,
            'pay_method' => $data['pay_method'], 'tracking_token' => $token,
            'is_demo' => false, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (filled($data['voucher_code'] ?? null)) {
            Voucher::applyToOrder($orderId, (string) $data['voucher_code']);
        }
        $batchId = DB::table('order_batches')->insertGetId([
            'source' => 'web',
            'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => Str::random(48),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($rows as $row) {
            DB::table('order_items')->insert(['order_batch_id' => $batchId] + $row + ['status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('audit_logs')->insert([
            'user_id' => null, 'action' => 'order.web_created', 'subject_type' => 'order', 'subject_id' => $orderId,
            'details' => json_encode(['pickup_number' => $pickupNumber, 'total' => $total], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $token;
    }

    /**
     * Tracking token of the order already made with this request key, or null. The same key with a different
     * cart or contact is refused (BR-06).
     *
     * @param  array<string, mixed>  $data
     */
    private function replayed(array $data): ?string
    {
        $existing = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('b.request_key', $data['request_key'])
            ->select('b.id as batch_id', 'o.source', 'o.tracking_token', 'o.contact_name', 'o.contact_phone', 'o.pickup_at', 'o.pay_method')
            ->first();
        if (! $existing) {
            return null;
        }
        abort_unless($existing->source === 'web' && $existing->tracking_token && $this->sameRequest($existing, $data), 409,
            'Giỏ hàng này vừa được gửi thành đơn với thông tin khác. Hãy tải lại trang giỏ hàng rồi đặt lại.');

        return $existing->tracking_token;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function sameRequest(object $existing, array $data): bool
    {
        if ($existing->contact_name !== $data['name'] || $existing->contact_phone !== $data['phone']
            || $existing->pay_method !== $data['pay_method'] || ! $existing->pickup_at
            || CarbonImmutable::parse($existing->pickup_at)->format('Y-m-d H:i') !== $data['pickup_at']) {
            return false;
        }
        $stored = DB::table('order_items')->where('order_batch_id', $existing->batch_id)->orderBy('id')
            ->get(['product_id', 'product_size_id', 'topping_ids', 'option_value_ids', 'quantity', 'note'])->values();
        $lines = array_values($data['items']);
        if ($stored->count() !== count($lines)) {
            return false;
        }
        $ids = fn ($values): array => collect(is_array($values) ? $values : [])->map(fn ($id) => (int) $id)->sort()->values()->all();
        foreach ($lines as $index => $line) {
            $item = $stored[$index];
            $sizeId = isset($line['size_id']) ? (int) $line['size_id'] : null;
            if ((int) $item->product_id !== (int) $line['product_id']
                || ($item->product_size_id === null ? null : (int) $item->product_size_id) !== $sizeId
                || $ids(json_decode($item->topping_ids ?? '[]', true)) !== $ids($line['topping_ids'] ?? [])
                || $ids(json_decode($item->option_value_ids ?? '[]', true)) !== $ids($line['option_value_ids'] ?? [])
                || (int) $item->quantity !== (int) $line['quantity']
                || (string) ($item->note ?? '') !== (string) ($line['note'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    private function placed(string $token): RedirectResponse
    {
        return redirect()->route('site.order', $token)->with('guest_notice', 'Đã gửi đơn. Quán sẽ xác nhận trong ít phút.')->with('clear_cart', true);
    }

    /**
     * Where the order is, in the words shown to the guest (SRS A06.11).
     *
     * @param  Collection<int, object>  $items
     * @return array{key: string, label: string, step: int}
     */
    private function stage(object $order, object $batch, $items): array
    {
        $live = $items->where('status', '!=', 'cancelled');

        return match (true) {
            $batch->status === 'rejected' => ['key' => 'rejected', 'label' => $batch->rejection_reason === self::GUEST_CANCEL_REASON ? 'Đã hủy' : 'Quán không nhận đơn', 'step' => 0],
            // Accepted, then cancelled by the shop: the whole order, or every dish in it.
            $order->status === 'cancelled' || ($batch->status === 'confirmed' && $items->isNotEmpty() && $live->isEmpty()) => ['key' => 'rejected', 'label' => 'Quán đã hủy đơn', 'step' => 0],
            $batch->status === 'pending' => ['key' => 'pending', 'label' => 'Chờ quán xác nhận', 'step' => 1],
            $order->status === 'completed' => ['key' => 'done', 'label' => 'Đã nhận món', 'step' => 5],
            $live->isNotEmpty() && $live->every(fn ($item) => $item->status === 'served') => ['key' => 'served', 'label' => 'Đã giao món', 'step' => 5],
            $live->isNotEmpty() && $live->every(fn ($item) => in_array($item->status, ['ready', 'served'], true)) => ['key' => 'ready', 'label' => 'Món đã sẵn sàng, mời bạn đến lấy', 'step' => 4],
            $live->contains(fn ($item) => in_array($item->status, ['preparing', 'ready', 'served'], true)) => ['key' => 'preparing', 'label' => 'Đang pha chế', 'step' => 3],
            default => ['key' => 'confirmed', 'label' => 'Quán đã nhận đơn', 'step' => 2],
        };
    }
}
