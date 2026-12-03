<?php

namespace App\Http\Controllers;

use App\Models\User;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CafeController extends Controller
{
    private function role(array $allowed): void
    {
        abort_unless(Auth::check() && in_array(Auth::user()->role, $allowed, true), 403);
    }

    private function audit(string $action, string $type, int $id, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => Auth::id(), 'action' => $action, 'subject_type' => $type,
            'subject_id' => $id, 'details' => json_encode($details),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function loginPage(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        if (! Auth::attempt($data)) {
            return back()->withErrors(['email' => 'Email hoặc mật khẩu chưa đúng.'])->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended('/staff');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function passwordPage(): View
    {
        return view('auth.password');
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => 'required|current_password',
            'password' => 'required|string|min:12|confirmed',
        ]);
        $user = User::findOrFail(Auth::id());
        $user->password = $data['password'];
        $user->save();
        $request->session()->regenerate();
        $this->audit('user.password_changed', 'user', $user->id);

        return back()->with('success', 'Đã đổi mật khẩu.');
    }

    public function menu(string $token): View
    {
        $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->first();
        abort_unless($table, 404);
        $products = DB::table('products')->where('available', true)->where('is_demo', $table->is_demo)->orderBy('category')->orderBy('sort_order')->orderBy('name')->get();
        $configuredSizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->orderBy('price')->get();
        $sizes = $configuredSizes->where('available', true)->groupBy('product_id');
        $toppings = DB::table('product_toppings')->whereIn('product_id', $products->pluck('id'))->where('available', true)->orderBy('name')->get()->groupBy('product_id');
        $products = $products->reject(fn ($product) => $configuredSizes->contains('product_id', $product->id) && ! isset($sizes[$product->id]))->values();
        $photoCatalog = config('menu_photos.photos');
        $photoProducts = config('menu_photos.products');
        foreach ($products as $product) {
            $photoKey = $photoProducts[$product->name] ?? null;
            $product->photo = $photoKey ? ($photoCatalog[$photoKey] ?? null) : null;
        }
        $photoCredits = $products->pluck('photo')->filter()->unique('file')->values();

        return view('guest.menu', compact('table', 'products', 'sizes', 'toppings', 'photoCredits'));
    }

    public function cart(string $token): View
    {
        $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->first();
        abort_unless($table, 404);
        $products = DB::table('products')->where('available', true)->where('is_demo', $table->is_demo)->get(['id', 'name', 'price']);
        $configuredSizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->get(['id', 'product_id', 'name', 'price', 'available']);
        $sizes = $configuredSizes->where('available', true)->groupBy('product_id');
        $toppings = DB::table('product_toppings')->whereIn('product_id', $products->pluck('id'))->where('available', true)->orderBy('name')->get(['id', 'product_id', 'name', 'price'])->groupBy('product_id');
        $products = $products->reject(fn ($product) => $configuredSizes->contains('product_id', $product->id) && ! isset($sizes[$product->id]))->values();

        return view('guest.cart', compact('table', 'products', 'sizes', 'toppings'));
    }

    public function submitOrder(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'request_key' => 'required|uuid',
            'items' => 'required|array|min:1|max:30',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.size_id' => 'nullable|integer',
            'items.*.topping_ids' => 'nullable|array|max:5',
            'items.*.topping_ids.*' => 'integer|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:20',
            'items.*.note' => 'nullable|string|max:300',
        ]);
        $receipt = DB::transaction(function () use ($data, $token) {
            $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            $existing = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
                ->where('b.request_key', $data['request_key'])
                ->select('b.id', 'b.receipt_token', 's.cafe_table_id')->first();
            if ($existing) {
                abort_unless($existing->cafe_table_id === $table->id, 409);
                $stored = DB::table('order_items')->where('order_batch_id', $existing->id)->orderBy('id')->get(['product_id', 'product_size_id', 'topping_ids', 'quantity', 'note']);
                abort_unless($stored->count() === count($data['items']), 409);
                foreach ($stored as $index => $item) {
                    $incoming = $data['items'][$index];
                    $incomingToppingIds = collect($incoming['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
                    abort_unless($item->product_id === (int) $incoming['product_id'] && $item->product_size_id === (isset($incoming['size_id']) ? (int) $incoming['size_id'] : null) && (json_decode($item->topping_ids ?? '[]', true) ?: []) === $incomingToppingIds && $item->quantity === (int) $incoming['quantity'] && ($item->note ?? '') === ($incoming['note'] ?? ''), 409);
                }

                return $existing->receipt_token;
            }
            $session = DB::table('table_sessions')->where('cafe_table_id', $table->id)->whereNull('closed_at')->lockForUpdate()->first();
            if (! $session) {
                $sessionId = DB::table('table_sessions')->insertGetId([
                    'cafe_table_id' => $table->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $orderId = DB::table('orders')->insertGetId([
                    'table_session_id' => $sessionId, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $orderId = DB::table('orders')->where('table_session_id', $session->id)->value('id');
            }
            $receipt = Str::random(48);
            $batchId = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => $receipt,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['items'] as $line) {
                $product = DB::table('products')->where('id', $line['product_id'])->where('available', true)->where('is_demo', $table->is_demo)->first();
                abort_unless($product, 422, 'Món vừa chọn hiện không còn bán.');
                $sizeId = isset($line['size_id']) ? (int) $line['size_id'] : null;
                $size = $sizeId ? DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $product->id)->where('available', true)->first() : null;
                abort_if($sizeId !== null && ! $size, 422, 'Size đã chọn không còn bán.');
                abort_if($sizeId === null && DB::table('product_sizes')->where('product_id', $product->id)->exists(), 422, 'Vui lòng chọn size.');
                $toppingIds = collect($line['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
                $toppings = DB::table('product_toppings')->where('product_id', $product->id)->where('available', true)->whereIn('id', $toppingIds)->orderBy('id')->get();
                abort_unless($toppings->count() === count($toppingIds), 422, 'Topping đã chọn không còn bán.');
                $unitPrice = ($size?->price ?? $product->price) + $toppings->sum('price');
                DB::table('order_items')->insert([
                    'order_batch_id' => $batchId, 'product_id' => $product->id, 'product_size_id' => $size?->id,
                    'name_snapshot' => $product->name, 'size_name_snapshot' => $size?->name, 'unit_price' => $unitPrice,
                    'topping_ids' => json_encode($toppingIds),
                    'toppings_snapshot' => json_encode($toppings->map(fn ($topping) => ['name' => $topping->name, 'price' => $topping->price])->all()),
                    'quantity' => $line['quantity'], 'line_total' => $unitPrice * $line['quantity'],
                    'note' => $line['note'] ?? null, 'status' => 'pending',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $receipt;
        }, 3);

        return redirect()->route('qr.receipt', $receipt);
    }

    public function receipt(string $receipt): View
    {
        $batch = DB::table('order_batches as b')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.receipt_token', $receipt)
            ->select('b.*', 't.name as table_name', 't.qr_token', 's.closed_at')->first();
        abort_unless($batch, 404);
        abort_if($batch->closed_at, 410, 'Phiên bàn đã kết thúc.');
        $items = DB::table('order_items')->where('order_batch_id', $batch->id)->get();

        return view('guest.receipt', compact('batch', 'items'));
    }

    public function dashboard(): View
    {
        $this->role(['owner', 'cashier', 'barista']);
        $tables = DB::table('cafe_tables as t')
            ->leftJoin('table_sessions as s', fn ($join) => $join->on('s.cafe_table_id', '=', 't.id')->whereNull('s.closed_at'))
            ->where('t.active', true)->whereNull('t.deleted_at')->select('t.*', 's.id as session_id', 's.status as session_status')
            ->orderBy('t.name')->get();
        $batches = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'pending')->whereNull('s.closed_at')->whereNull('t.deleted_at')
            ->select('b.*', 't.name as table_name', 't.is_demo')->orderBy('b.created_at')->get();
        $tickets = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')->whereNull('t.deleted_at')->whereIn('i.status', ['pending', 'preparing', 'ready'])
            ->select('i.*', 't.name as table_name', 't.is_demo', 'b.created_at as ordered_at')->orderBy('b.created_at')->get();
        $batchItems = DB::table('order_items')->whereIn('order_batch_id', $batches->pluck('id'))->get()->groupBy('order_batch_id');

        return view('staff.dashboard', compact('tables', 'batches', 'tickets', 'batchItems'));
    }

    public function tableDetail(int $id): View
    {
        $this->role(['owner', 'cashier', 'barista']);
        $table = DB::table('cafe_tables')->whereNull('deleted_at')->find($id);
        abort_unless($table, 404);
        $session = DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->first();
        $order = $session ? DB::table('orders')->where('table_session_id', $session->id)->first() : null;
        $batches = $order ? DB::table('order_batches')->where('order_id', $order->id)->orderBy('created_at')->get() : collect();
        $items = $batches->isNotEmpty() ? DB::table('order_items')->whereIn('order_batch_id', $batches->pluck('id'))->get()->groupBy('order_batch_id') : collect();
        $payments = $order ? DB::table('payments')->where('order_id', $order->id)->where('status', 'succeeded')->get() : collect();
        $total = $batches->where('status', 'confirmed')->sum(fn ($b) => ($items[$b->id] ?? collect())->where('status', '!=', 'cancelled')->sum('line_total'));
        $paid = $payments->sum('amount');

        return view('staff.table', compact('table', 'session', 'order', 'batches', 'items', 'payments', 'total', 'paid'));
    }

    public function printTicket(int $id): View
    {
        $this->role(['owner', 'cashier', 'barista']);
        $batch = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.id', $id)->where('b.status', 'confirmed')
            ->select('b.*', 't.name as table_name')->first();
        abort_unless($batch, 404);
        $items = DB::table('order_items')->where('order_batch_id', $id)->where('status', '!=', 'cancelled')->get();

        return view('staff.print-ticket', compact('batch', 'items'));
    }

    public function printReceipt(int $id): View
    {
        $this->role(['owner', 'cashier']);
        $order = DB::table('orders as o')->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('o.id', $id)->select('o.*', 't.name as table_name', 't.is_demo')->first();
        abort_unless($order, 404);
        $items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $id)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->select('i.*')->get();
        $payments = DB::table('payments')->where('order_id', $id)->where('status', 'succeeded')->get();
        $total = $items->sum('line_total');
        $paid = $payments->sum('amount');

        return view('staff.print-receipt', compact('order', 'items', 'payments', 'total', 'paid'));
    }

    public function closeEmptyTable(int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            $session = DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->lockForUpdate()->first();
            abort_unless($session, 409);
            $order = DB::table('orders')->where('table_session_id', $session->id)->first();
            abort_if(DB::table('order_batches')->where('order_id', $order->id)->where('status', '!=', 'rejected')->exists(), 409, 'Bàn có món chưa xử lý.');
            abort_if(DB::table('payments')->where('order_id', $order->id)->exists(), 409, 'Bàn có thanh toán.');
            DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('table_sessions')->where('id', $session->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            $this->audit('table.closed_empty', 'cafe_table', $id);
        }, 3);

        return redirect()->route('staff.dashboard')->with('success', 'Đã giải phóng bàn không có món.');
    }

    public function confirmBatch(int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        DB::transaction(function () use ($id) {
            $batch = DB::table('order_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && $batch->status === 'pending', 409);
            $items = DB::table('order_items')->where('order_batch_id', $id)->get();
            foreach ($items as $item) {
                $product = DB::table('products')->find($item->product_id);
                $size = $item->product_size_id ? DB::table('product_sizes')->find($item->product_size_id) : null;
                $toppingIds = json_decode($item->topping_ids ?? '[]', true) ?: [];
                $toppings = DB::table('product_toppings')->where('product_id', $item->product_id)->where('available', true)->whereIn('id', $toppingIds)->get();
                $price = ($size?->price ?? $product?->price ?? 0) + $toppings->sum('price');
                $sizeValid = $size ? $size->available && $size->product_id === $item->product_id : ! DB::table('product_sizes')->where('product_id', $item->product_id)->exists();
                abort_unless($product && $product->available && $sizeValid && $toppings->count() === count($toppingIds) && $price == $item->unit_price, 409, 'Giá hoặc tình trạng món đã đổi. Hãy từ chối để khách chọn lại.');
            }
            $requirements = DB::table('product_recipes as r')->join('order_items as i', 'i.product_id', '=', 'r.product_id')
                ->where('i.order_batch_id', $id)->select('r.ingredient_id')
                ->selectRaw('SUM(r.quantity_milli * i.quantity) as required_milli')
                ->groupBy('r.ingredient_id')->orderBy('r.ingredient_id')->get();
            foreach ($requirements as $requirement) {
                $ingredient = DB::table('ingredients')->where('id', $requirement->ingredient_id)->lockForUpdate()->first();
                abort_unless($ingredient && $ingredient->stock_milli >= $requirement->required_milli, 409, 'Không đủ nguyên liệu trong kho để xác nhận lượt gọi.');
                DB::table('ingredients')->where('id', $ingredient->id)->update([
                    'stock_milli' => $ingredient->stock_milli - $requirement->required_milli, 'updated_at' => now(),
                ]);
                DB::table('stock_movements')->insert([
                    'ingredient_id' => $ingredient->id, 'user_id' => Auth::id(), 'order_batch_id' => $id,
                    'change_milli' => -$requirement->required_milli, 'reason' => 'Pha chế lượt #'.$id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('order_batches')->where('id', $id)->update(['status' => 'confirmed', 'confirmed_by' => Auth::id(), 'updated_at' => now()]);
            $order = DB::table('orders')->find($batch->order_id);
            DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'active', 'updated_at' => now()]);
            $this->audit('batch.confirmed', 'order_batch', $id);
        }, 3);

        return back()->with('success', 'Đã xác nhận và chuyển món đến pha chế.');
    }

    public function rejectBatch(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        DB::transaction(function () use ($id, $data) {
            $batch = DB::table('order_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && $batch->status === 'pending', 409);
            DB::table('order_batches')->where('id', $id)->update(['status' => 'rejected', 'rejection_reason' => $data['reason'], 'updated_at' => now()]);
            DB::table('order_items')->where('order_batch_id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit('batch.rejected', 'order_batch', $id, ['reason' => $data['reason']]);
        }, 3);

        return back()->with('success', 'Đã từ chối lượt gọi.');
    }

    public function itemStatus(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier', 'barista']);
        $data = $request->validate(['status' => 'required|in:preparing,ready,served']);
        DB::transaction(function () use ($id, $data) {
            $item = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('i.id', $id)->select('i.*', 'b.status as batch_status')->lockForUpdate()->first();
            abort_unless($item && $item->batch_status === 'confirmed', 409);
            $next = ['pending' => 'preparing', 'preparing' => 'ready', 'ready' => 'served'];
            abort_unless(($next[$item->status] ?? null) === $data['status'], 409);
            if ($data['status'] === 'served') {
                $this->role(['owner', 'cashier']);
            }
            DB::table('order_items')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);
            $this->audit('item.'.$data['status'], 'order_item', $id);
        }, 3);

        return back()->with('success', 'Đã cập nhật trạng thái món.');
    }

    public function pay(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate([
            'method' => 'required|in:cash,transfer', 'amount' => 'required|integer|min:1',
            'request_key' => 'required|uuid', 'transfer_verified' => 'accepted_if:method,transfer',
        ]);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            $existing = DB::table('payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->order_id === $id && $existing->amount === (int) $data['amount'] && $existing->method === $data['method'], 409);

                return;
            }
            abort_unless($order->status === 'open', 409);
            $batches = DB::table('order_batches')->where('order_id', $id)->get();
            abort_if($batches->contains('status', 'pending'), 409, 'Bàn còn món chờ xác nhận.');
            $items = DB::table('order_items')->whereIn('order_batch_id', $batches->where('status', 'confirmed')->pluck('id'))->get();
            abort_if($items->isEmpty() || $items->contains(fn ($item) => ! in_array($item->status, ['served', 'cancelled'], true)), 409, 'Còn món chưa giao.');
            $total = $items->where('status', '!=', 'cancelled')->sum('line_total');
            $paid = DB::table('payments')->where('order_id', $id)->where('status', 'succeeded')->sum('amount');
            abort_unless($total - $paid === (int) $data['amount'], 422, 'Số tiền phải bằng số dư còn lại.');
            DB::table('payments')->insert([
                'order_id' => $id, 'user_id' => Auth::id(), 'method' => $data['method'],
                'amount' => $data['amount'], 'request_key' => $data['request_key'],
                'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('orders')->where('id', $id)->update(['status' => 'completed', 'updated_at' => now()]);
            DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            $this->audit('order.paid', 'order', $id, ['method' => $data['method'], 'amount' => $data['amount']]);
        }, 3);

        return redirect()->route('staff.dashboard')->with('success', 'Đã thanh toán và đóng bàn.');
    }

    public function admin(): View
    {
        $this->role(['owner']);
        $tables = DB::table('cafe_tables')->whereNull('deleted_at')->orderBy('name')->get();
        $tableIdsWithOpenSession = DB::table('table_sessions')->whereIn('cafe_table_id', $tables->pluck('id'))->whereNull('closed_at')->distinct()->pluck('cafe_table_id')->all();
        $products = DB::table('products')->orderBy('category')->orderBy('name')->get();
        $sizes = DB::table('product_sizes')->orderBy('sort_order')->orderBy('price')->get()->groupBy('product_id');
        $toppings = DB::table('product_toppings')->orderBy('name')->get()->groupBy('product_id');
        $users = DB::table('users')->select('id', 'name', 'email', 'role')->orderBy('name')->get();
        $todayPayments = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('t.is_demo', false)->where('p.status', 'succeeded')->whereDate('p.created_at', now()->toDateString())
            ->select('p.*')->get();
        $todayCash = $todayPayments->where('method', 'cash')->sum('amount');
        $todayTransfer = $todayPayments->where('method', 'transfer')->sum('amount');
        $todayOrders = DB::table('orders as o')->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('t.is_demo', false)->where('o.status', 'completed')->whereDate('o.updated_at', now()->toDateString())->count();

        return view('admin.dashboard', compact('tables', 'tableIdsWithOpenSession', 'products', 'sizes', 'toppings', 'users', 'todayCash', 'todayTransfer', 'todayOrders'));
    }

    public function addTable(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:40|unique:cafe_tables,live_name', 'area' => 'nullable|string|max:80']);
        $id = DB::table('cafe_tables')->insertGetId([
            'name' => $data['name'], 'live_name' => $data['name'], 'area' => $data['area'] ?? null, 'qr_token' => Str::random(40),
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('table.created', 'cafe_table', $id);

        return back()->with('success', 'Đã thêm bàn và tạo mã QR.');
    }

    public function tableQr(int $id): Response
    {
        $this->role(['owner']);
        $table = DB::table('cafe_tables')->whereNull('deleted_at')->find($id);
        abort_unless($table, 404);
        $svg = (new SvgWriter)->write(new QrCode(data: route('qr.menu', $table->qr_token), size: 350, margin: 15))->getString();

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Content-Disposition' => 'inline; filename="ban-'.$id.'.svg"']);
    }

    public function toggleTable(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            if ($table->active) {
                abort_if(DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->exists(), 409, 'Bàn còn phiên đang mở.');
            }
            DB::table('cafe_tables')->where('id', $id)->update(['active' => ! $table->active, 'updated_at' => now()]);
            $this->audit('table.toggled', 'cafe_table', $id, ['active' => ! $table->active]);
        });

        return back()->with('success', 'Đã cập nhật bàn.');
    }

    public function deleteTable(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            abort_if(DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->exists(), 409, 'Bàn đang có phiên phục vụ. Hãy kết thúc phiên trước khi xóa bàn.');
            DB::table('cafe_tables')->where('id', $id)->update(['active' => false, 'live_name' => null, 'deleted_at' => now(), 'updated_at' => now()]);
            $this->audit('table.deleted', 'cafe_table', $id, ['name' => $table->name]);
        });

        return redirect()->route('admin.dashboard')->with('success', 'Đã xóa bàn và vô hiệu mã QR của bàn.');
    }

    public function addProduct(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:120', 'category' => 'required|string|max:80', 'description' => 'nullable|string|max:1000', 'price' => 'required|integer|min:0|max:100000000']);
        $id = DB::table('products')->insertGetId($data + ['available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('product.created', 'product', $id);

        return back()->with('success', 'Đã thêm món.');
    }

    public function updateProduct(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:120', 'category' => 'required|string|max:80', 'description' => 'nullable|string|max:1000', 'price' => 'required|integer|min:0|max:100000000', 'available' => 'required|boolean']);
        abort_unless(DB::table('products')->where('id', $id)->exists(), 404);
        DB::table('products')->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->audit('product.updated', 'product', $id);

        return back()->with('success', 'Đã cập nhật món.');
    }

    public function addSize(Request $request, int $productId): RedirectResponse
    {
        $this->role(['owner']);
        abort_unless(DB::table('products')->where('id', $productId)->exists(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('product_sizes')->where('product_id', $productId)],
            'price' => 'required|integer|min:0|max:100000000',
        ]);
        $id = DB::table('product_sizes')->insertGetId($data + [
            'product_id' => $productId, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('product_size.created', 'product_size', $id);

        return back()->with('success', 'Đã thêm size cho món.');
    }

    public function updateSize(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $size = DB::table('product_sizes')->find($id);
        abort_unless($size, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('product_sizes')->where('product_id', $size->product_id)->ignore($id)],
            'price' => 'required|integer|min:0|max:100000000',
            'available' => 'required|boolean',
        ]);
        DB::table('product_sizes')->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->audit('product_size.updated', 'product_size', $id);

        return back()->with('success', 'Đã cập nhật size.');
    }

    public function addTopping(Request $request, int $productId): RedirectResponse
    {
        $this->role(['owner']);
        abort_unless(DB::table('products')->where('id', $productId)->exists(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('product_toppings')->where('product_id', $productId)],
            'price' => 'required|integer|min:0|max:100000000',
        ]);
        $id = DB::table('product_toppings')->insertGetId($data + [
            'product_id' => $productId, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('product_topping.created', 'product_topping', $id);

        return back()->with('success', 'Đã thêm topping cho món.');
    }

    public function updateTopping(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $topping = DB::table('product_toppings')->find($id);
        abort_unless($topping, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('product_toppings')->where('product_id', $topping->product_id)->ignore($id)],
            'price' => 'required|integer|min:0|max:100000000',
            'available' => 'required|boolean',
        ]);
        DB::table('product_toppings')->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->audit('product_topping.updated', 'product_topping', $id);

        return back()->with('success', 'Đã cập nhật topping.');
    }

    public function addUser(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|unique:users,email', 'password' => 'required|string|min:12', 'role' => 'required|in:cashier,barista']);
        $user = User::create($data);
        $user->role = $data['role'];
        $user->save();
        $this->audit('user.created', 'user', $user->id, ['role' => $data['role']]);

        return back()->with('success', 'Đã tạo tài khoản nhân viên.');
    }
}
