<?php

namespace App\Domains\Website\Services\A05_QrOrder;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Support\OrderItems;
use App\Support\ProductImage;
use App\Support\TableGroup;
use App\Support\VietQr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gọi món bằng QR tại bàn (SRS A05.01..A05.15, BR-05).
 *
 * QR dán trên bàn (cafe_tables.qr_token) chỉ định danh bàn và mở menu. Gửi món tạo lượt gọi "chờ xác nhận"
 * để nhân viên duyệt; xem hóa đơn của bàn cần quyền phiên hiện hành: receipt_token của một lượt gọi trong phiên
 * đang mở, hoặc session_token của phiên (nhận qua link phiên hay mã phiên 6 ký tự do nhân viên cấp).
 * Đóng/chuyển phiên làm session_token đổi hoặc rỗng nên mọi quyền cũ bị thu hồi.
 */
final class QrOrderService
{
    /**
     * Số lượt gọi QR đang chờ xác nhận tối đa của một phiên bàn (A05.15 chống spam đơn giả).
     */
    public const MAX_PENDING_QR_BATCHES = 5;

    /**
     * A05.01, A05.02 — Bàn đang hoạt động theo định danh QR không đoán được; 404 khi sai hoặc bàn đã ngừng dùng.
     */
    public function resolveTable(string $qrToken, bool $lock = false): object
    {
        abort_if($qrToken === '' || strlen($qrToken) > 100, 404);
        $query = DB::table('cafe_tables')->where('qr_token', $qrToken)->where('active', true)->whereNull('deleted_at');
        $table = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_unless($table, 404);

        return $table;
    }

    /**
     * A05.03 — Trạng thái phiên của bàn cho khách: chưa có phiên, chờ nhân viên kích hoạt, hay đang phục vụ.
     * Không trả về token hay dữ liệu đơn.
     *
     * @return array{table: string, area: ?string, session: string, needs_staff: bool, can_order: bool, message: string}
     */
    public function sessionState(string $qrToken): array
    {
        $table = $this->resolveTable($qrToken);
        $session = TableGroup::openSessionFor((int) $table->id);
        $locked = ($table->locked_at ?? null) !== null;
        $state = match (true) {
            $session === null => 'none',
            $session->status === 'active' && $session->session_token !== null => 'active',
            default => 'pending',
        };
        $message = match (true) {
            $locked => 'Bàn đang tạm ngưng phục vụ. Vui lòng hỏi nhân viên.',
            $state === 'active' => 'Bàn đang được phục vụ. Bạn có thể gọi thêm món.',
            $state === 'pending' => 'Quán đang chờ nhân viên xác nhận bàn. Món bạn gửi sẽ được nhân viên duyệt.',
            default => 'Bạn có thể xem menu và gửi món; nhân viên sẽ xác nhận trước khi pha.',
        };

        return [
            'table' => (string) $table->name,
            'area' => $table->area ?? null,
            'session' => $state,
            'needs_staff' => $state !== 'active',
            'can_order' => ! $locked,
            'message' => $message,
        ];
    }

    /**
     * A05.04 — Menu dành cho khách tại bàn: món đang bán đúng chế độ demo/thật của bàn, kèm size, topping, tùy chọn.
     *
     * @return array{table: object, products: Collection<int, object>, categories: Collection<string, Collection<int, object>>, sizes: Collection<int, Collection<int, object>>, toppings: Collection<int, Collection<int, object>>, options: Collection<int, mixed>, photoCredits: mixed}
     */
    public function menu(string $qrToken): array
    {
        $table = $this->resolveTable($qrToken);
        [$products, $sizes, $toppings, $options] = $this->catalog($table);

        return [
            'table' => $table,
            'products' => $products,
            'categories' => $products->groupBy(fn (object $product) => $product->category ?: 'Món khác'),
            'sizes' => $sizes,
            'toppings' => $toppings,
            'options' => $options,
            'photoCredits' => ProductImage::credits($products->pluck('image_path')),
        ];
    }

    /**
     * Dữ liệu màn giỏ của khách (giá chỉ để hiển thị, server tính lại khi gửi).
     *
     * @return array{table: object, products: Collection<int, array<string, mixed>>, sizes: Collection<int, mixed>, toppings: Collection<int, mixed>, options: Collection<int, mixed>}
     */
    public function cart(string $qrToken): array
    {
        $table = $this->resolveTable($qrToken);
        [$products, $sizes, $toppings, $options] = $this->catalog($table);

        return [
            'table' => $table,
            'products' => $products->map(fn (object $product) => [
                'id' => $product->id, 'name' => $product->name, 'price' => (int) $product->price, 'image' => ProductImage::url($product->image_path),
            ])->values(),
            'sizes' => $sizes->map(fn (Collection $rows) => $rows->map(fn (object $size) => ['id' => $size->id, 'name' => $size->name, 'price' => (int) $size->price])->values()),
            'toppings' => $toppings->map(fn (Collection $rows) => $rows->map(fn (object $topping) => ['id' => $topping->id, 'name' => $topping->name, 'price' => (int) $topping->price])->values()),
            'options' => $options,
        ];
    }

    /**
     * Giá do server tính cho các dòng khách chọn (E2E-03). Giá client gửi không bao giờ được dùng.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{lines: list<array<string, mixed>>, total: int}
     */
    public function quote(string $qrToken, array $items): array
    {
        $table = $this->resolveTable($qrToken);
        $rows = OrderItems::price($items, (bool) $table->is_demo);

        return ['lines' => $rows, 'total' => (int) array_sum(array_column($rows, 'line_total'))];
    }

    /**
     * A05.05, A05.06, A05.09, A05.15 — Gửi một lượt gọi món chờ nhân viên xác nhận.
     *
     * - Cùng request_key + cùng nội dung trả lại đúng lượt gọi cũ; khác nội dung hoặc khác bàn → 409 (BR-06).
     * - Giá tính ở server; nếu client gửi kèm unit_price/expected_total khác giá server → 422 (E2E-03).
     * - Nếu khách gửi kèm quyền phiên (session_token) mà phiên đã đóng/chuyển → 409, không đặt vào phiên cũ (E2E-22).
     * - Bàn bị khóa → 409; quá MAX_PENDING_QR_BATCHES lượt chờ → 429.
     *
     * @param  array<string, mixed>  $data  Đã qua OrderItems::rules()
     * @return array{receipt_token: string, batch_id: int, replayed: bool}
     */
    public function submitOrder(string $qrToken, array $data, ?string $sessionGrant = null): array
    {
        return DB::transaction(function () use ($qrToken, $data, $sessionGrant): array {
            $table = $this->resolveTable($qrToken, true);
            $existing = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
                ->where('b.request_key', $data['request_key'])
                ->select('b.id', 'b.receipt_token', 's.cafe_table_id')->first();
            if ($existing) {
                $this->assertSameRequest($existing, $table, $data['items']);

                return ['receipt_token' => (string) $existing->receipt_token, 'batch_id' => (int) $existing->id, 'replayed' => true];
            }

            abort_if(($table->locked_at ?? null) !== null, 409, 'Bàn đang tạm ngưng phục vụ. Vui lòng hỏi nhân viên.');
            $session = TableGroup::openSessionFor((int) $table->id, true);
            if ($sessionGrant !== null) {
                abort_unless(
                    $session && $session->session_token !== null && hash_equals((string) $session->session_token, $sessionGrant),
                    409,
                    'Phiên bàn đã kết thúc hoặc đã chuyển. Vui lòng quét lại mã QR trên bàn.'
                );
            }

            $rows = OrderItems::price($data['items'], (bool) $table->is_demo);
            $this->assertClientPrices($rows, $data);

            if ($session) {
                $pending = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                    ->where('o.table_session_id', $session->id)->where('b.source', 'qr')->where('b.status', 'pending')->count();
                abort_if($pending >= self::MAX_PENDING_QR_BATCHES, 429, 'Bàn đang có nhiều lượt gọi chờ xác nhận. Vui lòng đợi nhân viên.');
            }

            $orderId = $this->openOrderForTable((int) $table->id, $session);
            $receipt = Str::random(48);
            $batchId = (int) DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => $receipt,
                'status' => 'pending', 'source' => 'qr', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($rows as $row) {
                DB::table('order_items')->insert(['order_batch_id' => $batchId] + $row + ['status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            }
            OutboxService::publish('qr.batch_submitted', 'order_batch', $batchId, [
                'table_id' => (int) $table->id,
                'order_id' => $orderId,
                'total' => (int) array_sum(array_column($rows, 'line_total')),
            ], $table->branch_id ?? null);

            return ['receipt_token' => $receipt, 'batch_id' => $batchId, 'replayed' => false];
        }, 3);
    }

    /**
     * A05.07, A05.08, A05.10 — Dữ liệu trang theo dõi một lượt gọi: chỉ món của lượt đó, cùng hóa đơn tạm tính
     * (chỉ dòng đã xác nhận, không có dữ liệu cá nhân) của phiên đang mở. Phiên đã đóng → 410.
     *
     * @return array{batch: object, items: Collection<int, object>, table: object, billItems: Collection<int, object>, bill: array<string, mixed>}
     */
    public function receipt(string $receiptToken): array
    {
        $batch = $this->batchByReceipt($receiptToken);
        $items = DB::table('order_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_batch_id', $batch->id)->orderBy('i.id')->select('i.*', 'p.image_path')->get();
        $table = (object) ['name' => $batch->table_name, 'area' => $batch->table_area, 'qr_token' => $batch->qr_token];
        $order = DB::table('orders')->find($batch->order_id);

        return [
            'batch' => $batch,
            'items' => $items,
            'table' => $table,
            'billItems' => $this->billLines((int) $order->id),
            'bill' => MoneyService::summarizeOrder($order),
        ];
    }

    /**
     * A05.07, A05.08 — Trạng thái xác nhận và pha chế của đúng một lượt gọi (dùng cho polling).
     *
     * @return array{batch_status: string, rejection_reason: ?string, items: list<array{name: string, size: ?string, quantity: int, status: string}>}
     */
    public function batchStatus(string $receiptToken): array
    {
        $batch = $this->batchByReceipt($receiptToken);
        $items = DB::table('order_items')->where('order_batch_id', $batch->id)->orderBy('id')
            ->get(['name_snapshot', 'size_name_snapshot', 'quantity', 'status']);

        return [
            'batch_status' => (string) $batch->status,
            'rejection_reason' => $batch->status === 'rejected' ? ($batch->rejection_reason ?: 'Quán chưa nhận được yêu cầu này.') : null,
            'items' => $items->map(fn (object $item) => [
                'name' => (string) $item->name_snapshot,
                'size' => $item->size_name_snapshot,
                'quantity' => (int) $item->quantity,
                'status' => (string) $item->status,
            ])->values()->all(),
        ];
    }

    /**
     * A05.10 — Hóa đơn tạm tính của bàn theo quyền phiên hiện hành (session_token). Sai/thu hồi → 403.
     *
     * @return array{table: object, lines: Collection<int, object>, bill: array<string, mixed>}
     */
    public function tableBill(string $qrToken, ?string $sessionGrant): array
    {
        $table = $this->resolveTable($qrToken);
        $session = $this->grantedSession($table, $sessionGrant);
        $order = DB::table('orders')->where('table_session_id', $session->id)->first();
        abort_unless($order, 404, 'Bàn chưa có món nào.');

        return [
            'table' => (object) ['name' => $table->name, 'area' => $table->area ?? null, 'qr_token' => $table->qr_token],
            'lines' => $this->billLines((int) $order->id),
            'bill' => MoneyService::summarizeOrder($order),
        ];
    }

    /**
     * A05.05, A05.15 — Đổi mã phiên 6 ký tự (nhân viên đọc cho khách) lấy quyền phiên hiện hành.
     * Trả về session_token để lưu trong phiên trình duyệt; mã sai hoặc bàn chưa có phiên → 403.
     */
    public function grantFromCode(string $qrToken, string $code): string
    {
        $table = $this->resolveTable($qrToken);
        $session = TableGroup::openSessionFor((int) $table->id);
        $token = $session?->session_token;
        abort_unless(
            $token !== null && hash_equals(self::accessCode((string) $token), strtoupper(trim($code))),
            403,
            'Mã phiên không đúng hoặc đã hết hiệu lực. Vui lòng hỏi nhân viên.'
        );

        return (string) $token;
    }

    /**
     * Kiểm tra một quyền phiên (session_token) còn hiệu lực cho bàn; trả về token hợp lệ.
     */
    public function validateGrant(string $qrToken, string $sessionGrant): string
    {
        $table = $this->resolveTable($qrToken);

        return (string) $this->grantedSession($table, $sessionGrant)->session_token;
    }

    /**
     * Mã phiên ngắn 6 ký tự suy ra từ session_token; đổi/thu hồi token thì mã cũ hết hiệu lực.
     */
    public static function accessCode(string $sessionToken): string
    {
        return strtoupper(substr(hash_hmac('sha256', $sessionToken, (string) config('app.key')), 0, 6));
    }

    /**
     * A05.03, A05.05 — Màn nhân viên: phiên đang mở của bàn, mã phiên và link phiên để cấp quyền cho khách.
     *
     * @return array{table: object, session: ?object, code: ?string, link: ?string, pending_batches: int}
     */
    public function staffAccess(int $tableId): array
    {
        $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->first();
        abort_unless($table, 404, 'Không tìm thấy bàn.');
        $session = TableGroup::openSessionFor($tableId);
        $token = $session?->session_token;
        $pending = $session ? DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('o.table_session_id', $session->id)->where('b.status', 'pending')->count() : 0;

        return [
            'table' => $table,
            'session' => $session,
            'code' => $token ? self::accessCode((string) $token) : null,
            'link' => $token ? url('/web/a05/'.$table->qr_token.'/join/'.$token) : null,
            'pending_batches' => $pending,
        ];
    }

    /**
     * A05.03 — Nhân viên kích hoạt phiên bàn do khách quét QR tạo ra (trạng thái chờ) và cấp session_token.
     * Gọi lại khi phiên đã kích hoạt không đổi gì (idempotent).
     *
     * @return array{session_id: int, activated: bool}
     */
    public function activateSession(int $tableId, ?int $actorId): array
    {
        return DB::transaction(function () use ($tableId, $actorId): array {
            $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $session = TableGroup::openSessionFor($tableId, true);
            abort_unless($session, 409, 'Bàn chưa có phiên phục vụ. Hãy mở bàn trên POS.');
            if ($session->status === 'active' && $session->session_token !== null) {
                return ['session_id' => (int) $session->id, 'activated' => false];
            }
            DB::table('table_sessions')->where('id', $session->id)->update([
                'status' => 'active',
                'session_token' => Str::random(48),
                'opened_by' => $session->opened_by ?? $actorId,
                'updated_at' => now(),
            ]);
            AuditService::record('a05.session.activated', 'table_session', (int) $session->id, ['cafe_table_id' => $tableId], branchId: $table->branch_id ?? null, actorId: $actorId);

            return ['session_id' => (int) $session->id, 'activated' => true];
        }, 3);
    }

    /**
     * A05.15 — Thu hồi mọi quyền phiên đã cấp (link phiên, mã phiên) bằng cách đổi session_token.
     *
     * @return array{session_id: int}
     */
    public function revokeAccess(int $tableId, ?int $actorId, string $reason): array
    {
        return DB::transaction(function () use ($tableId, $actorId, $reason): array {
            $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $session = TableGroup::openSessionFor($tableId, true);
            abort_unless($session, 409, 'Bàn chưa có phiên phục vụ.');
            DB::table('table_sessions')->where('id', $session->id)->update([
                'session_token' => Str::random(48),
                'updated_at' => now(),
            ]);
            AuditService::record('a05.session.access_revoked', 'table_session', (int) $session->id, ['cafe_table_id' => $tableId], reason: $reason, branchId: $table->branch_id ?? null, actorId: $actorId);

            return ['session_id' => (int) $session->id];
        }, 3);
    }

    /**
     * A05.11, A05.12 — Khách gọi nhân viên hoặc yêu cầu thanh toán. Bấm lặp khi yêu cầu cũ còn mở không tạo thêm.
     * Yêu cầu thanh toán chỉ đặt cờ cho thu ngân, không đóng đơn.
     *
     * @return array{created: bool, message: string}
     */
    public function serviceRequest(string $qrToken, string $type): array
    {
        abort_unless(in_array($type, ['call_staff', 'request_bill'], true), 422, 'Loại yêu cầu không hợp lệ.');
        $created = DB::transaction(function () use ($qrToken, $type): bool {
            $table = $this->resolveTable($qrToken, true);
            $session = TableGroup::openSessionFor((int) $table->id);
            abort_if($type === 'request_bill' && ! $session, 409, 'Bàn chưa có món để thanh toán.');
            $open = DB::table('service_requests')->where('cafe_table_id', $table->id)->where('type', $type)->where('status', 'open')->exists();
            if ($open) {
                return false;
            }
            DB::table('service_requests')->insert([
                'cafe_table_id' => $table->id, 'table_session_id' => $session?->id, 'type' => $type,
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return true;
        }, 3);
        $label = $type === 'request_bill' ? 'Đã báo quầy chuẩn bị thanh toán.' : 'Đã gọi nhân viên.';

        return [
            'created' => $created,
            'message' => $created ? $label.' Nhân viên sẽ đến ngay.' : 'Yêu cầu đã được gửi trước đó, nhân viên đang đến.',
        ];
    }

    /**
     * A05.13 — Mã VietQR chuyển khoản đúng số còn phải trả của phiên đang mở. Chỉ tạo yêu cầu; giao dịch
     * được ghi nhận khi thu ngân/đối soát xác nhận tiền về (B04), không tự đóng đơn.
     *
     * @return array{amount: int, payload: string}
     */
    public function paymentQr(string $receiptToken): array
    {
        $batch = $this->batchByReceipt($receiptToken);
        abort_unless(VietQr::isConfigured(), 404, 'Quán chưa bật thanh toán chuyển khoản qua QR.');
        $order = DB::table('orders')->find($batch->order_id);
        abort_unless($order && $order->status === 'open', 409, 'Đơn không còn mở.');
        $outstanding = (int) MoneyService::summarizeOrder($order)['outstanding'];
        abort_if($outstanding <= 0, 409, 'Bàn chưa có khoản cần thanh toán.');

        return ['amount' => $outstanding, 'payload' => VietQr::payload($outstanding, VietQr::note($order))];
    }

    /**
     * Lượt gọi theo receipt_token của phiên còn mở; 404 khi sai, 410 khi phiên đã đóng.
     */
    private function batchByReceipt(string $receiptToken): object
    {
        abort_if($receiptToken === '' || strlen($receiptToken) > 100, 404);
        $batch = DB::table('order_batches as b')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.receipt_token', $receiptToken)
            ->select('b.*', 't.name as table_name', 't.area as table_area', 't.qr_token', 's.closed_at')->first();
        abort_unless($batch, 404);
        abort_if($batch->closed_at, 410, 'Phiên bàn đã kết thúc.');

        return $batch;
    }

    /**
     * Phiên đang mở của bàn mà quyền khách đưa ra còn khớp; ngược lại 403.
     */
    private function grantedSession(object $table, ?string $sessionGrant): object
    {
        $session = TableGroup::openSessionFor((int) $table->id);
        abort_unless(
            $session && $session->session_token !== null && $sessionGrant !== null && $sessionGrant !== ''
                && hash_equals((string) $session->session_token, $sessionGrant),
            403,
            'Bạn chưa có quyền xem phiên hiện tại của bàn. Vui lòng hỏi nhân viên mã phiên.'
        );

        return $session;
    }

    /**
     * Dòng hóa đơn tạm tính: chỉ món đã xác nhận, chưa hủy; không kèm thông tin khách.
     *
     * @return Collection<int, object>
     */
    private function billLines(int $orderId): Collection
    {
        return DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')->select('i.name_snapshot', 'i.size_name_snapshot', 'i.quantity', 'i.line_total')->get();
    }

    /**
     * Cùng request_key phải cùng bàn và cùng nội dung; khác → 409.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function assertSameRequest(object $existing, object $table, array $items): void
    {
        abort_unless(in_array((int) $existing->cafe_table_id, [(int) $table->id, TableGroup::hostTableId((int) $table->id)], true), 409, 'Khóa yêu cầu đã dùng cho bàn khác.');
        $stored = DB::table('order_items')->where('order_batch_id', $existing->id)->orderBy('id')
            ->get(['product_id', 'product_size_id', 'topping_ids', 'option_value_ids', 'quantity', 'note']);
        abort_unless($stored->count() === count($items), 409, 'Khóa yêu cầu đã dùng với nội dung khác.');
        foreach ($stored->values() as $index => $item) {
            $incoming = $items[$index];
            $incomingToppingIds = collect($incoming['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $incomingOptionIds = collect($incoming['option_value_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $same = (int) $item->product_id === (int) $incoming['product_id']
                && ($item->product_size_id === null ? null : (int) $item->product_size_id) === (isset($incoming['size_id']) ? (int) $incoming['size_id'] : null)
                && (json_decode($item->topping_ids ?? '[]', true) ?: []) === $incomingToppingIds
                && (json_decode($item->option_value_ids ?? '[]', true) ?: []) === $incomingOptionIds
                && (int) $item->quantity === (int) $incoming['quantity']
                && ($item->note ?? '') === ($incoming['note'] ?? '');
            abort_unless($same, 409, 'Khóa yêu cầu đã dùng với nội dung khác.');
        }
    }

    /**
     * Nếu client gửi kèm giá (unit_price từng dòng hoặc expected_total) mà khác giá server → 422.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $data
     */
    private function assertClientPrices(array $rows, array $data): void
    {
        foreach ($data['items'] as $index => $line) {
            if (array_key_exists('unit_price', $line) && $line['unit_price'] !== null) {
                abort_unless((string) $line['unit_price'] === (string) $rows[$index]['unit_price'], 422, 'Giá món đã thay đổi hoặc không hợp lệ. Vui lòng tải lại menu.');
            }
        }
        if (array_key_exists('expected_total', $data) && $data['expected_total'] !== null) {
            $total = (int) array_sum(array_column($rows, 'line_total'));
            abort_unless((string) $data['expected_total'] === (string) $total, 422, 'Tổng tiền đã thay đổi hoặc không hợp lệ. Vui lòng tải lại menu.');
        }
    }

    /**
     * Đơn của phiên đang mở; nếu bàn chưa có phiên thì tạo phiên "chờ" (nhân viên xác nhận lượt gọi/kích hoạt sau).
     * Không bao giờ gắn vào phiên đã đóng.
     */
    private function openOrderForTable(int $tableId, ?object $session): int
    {
        if ($session) {
            $orderId = DB::table('orders')->where('table_session_id', $session->id)->value('id');
            if ($orderId) {
                return (int) $orderId;
            }
        } else {
            DB::table('cafe_tables')->where('id', $tableId)->whereNotNull('joined_session_id')->update(['joined_session_id' => null]);
            $session = (object) ['id' => DB::table('table_sessions')->insertGetId([
                'cafe_table_id' => $tableId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ])];
        }

        return (int) DB::table('orders')->insertGetId([
            'table_session_id' => $session->id, 'channel' => 'dine_in',
            'is_demo' => (bool) DB::table('cafe_tables')->where('id', $tableId)->value('is_demo'),
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Món đang bán theo thứ tự danh mục, kèm size/topping/tùy chọn còn bán. Món có size nhưng mọi size đều ngừng bán bị loại.
     *
     * @return array{0: Collection<int, object>, 1: Collection<int, Collection<int, object>>, 2: Collection<int, Collection<int, object>>, 3: Collection<int, mixed>}
     */
    private function catalog(object $table): array
    {
        $products = DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.available', true)->where('p.is_demo', $table->is_demo)
            ->orderByRaw('c.sort_order is null')->orderBy('c.sort_order')->orderBy('p.sort_order')->orderBy('p.name')
            ->select('p.*', 'c.icon as category_icon')->get();
        $configuredSizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->orderBy('price')->get();
        $sizes = $configuredSizes->where('available', true)->groupBy('product_id');
        $toppings = DB::table('product_toppings')->whereIn('product_id', $products->pluck('id'))->where('available', true)->orderBy('price')->orderBy('name')->get()->groupBy('product_id');
        $products = $products->reject(fn ($product) => $configuredSizes->contains('product_id', $product->id) && ! isset($sizes[$product->id]))->values();

        return [$products, $sizes, $toppings, OrderItems::optionGroups($products->pluck('id'))];
    }
}
