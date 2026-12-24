<?php

namespace App\Http\Controllers;

use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Domains\Shared\InventoryService;
use App\Domains\System\Services\F01_Auth\LoginAttemptService;
use App\Models\User;
use App\Support\CashDrawer;
use App\Support\DashboardStats;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\ProductImage;
use App\Support\ReceiptSnapshot;
use App\Support\ShopMailbox;
use App\Support\StaffEmailVerification;
use App\Support\StaffMenu;
use App\Support\StaffRoles;
use App\Support\Stock;
use App\Support\TableBoard;
use App\Support\TableGroup;
use App\Support\TableQrCard;
use App\Support\TwoFactorEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CafeController extends Controller
{
    /**
     * Photo on the sign-in page, falling back to the first dish photo when it is missing.
     */
    private const LOGIN_HERO_PHOTO = 'menu-images/coffee-vietnamese.jpg';

    public function loginPage(): View
    {
        $dishes = DB::table('products')->whereNotNull('image_path')->where('available', true)
            ->orderBy('sort_order')->orderBy('id')->limit(12)->get(['name', 'image_path', 'price']);
        $heroPath = is_file(public_path(self::LOGIN_HERO_PHOTO)) ? self::LOGIN_HERO_PHOTO : $dishes->first()?->image_path;

        return view('auth.login', [
            'heroImage' => ProductImage::url($heroPath),
            'heroCredit' => ProductImage::credits([$heroPath])->first(),
            'dishes' => $dishes->reject(fn (object $dish): bool => pathinfo((string) $dish->image_path, PATHINFO_FILENAME) === pathinfo((string) $heroPath, PATHINFO_FILENAME))->take(3)->values(),
            'demoAccounts' => StaffRoles::quickAccounts(),
            'canResetPassword' => ShopMailbox::configured(),
        ]);
    }

    public function login(Request $request, LoginAttemptService $attempts): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $passwordIsRight = Auth::validate($data);
        $user = Auth::getLastAttempted();
        // While an account is temporarily locked even the right password is refused, so guessing on teaches nothing.
        if ($user && ($lockedUntil = $attempts->lockedUntil($user))) {
            $this->auditFor(null, 'auth.login_blocked', $user->id, ['reason' => 'temp_locked'] + $this->signInSource($request));

            return back()->withErrors(['email' => LoginAttemptService::lockedMessage($lockedUntil)])->onlyInput('email');
        }
        if (! $passwordIsRight) {
            $this->auditFor(null, 'auth.login_failed', $user?->id ?? 0, ['email' => mb_substr($data['email'], 0, 120)] + $this->signInSource($request));
            $lockedUntil = $user ? $attempts->countFailure((int) $user->id, $request->userAgent()) : null;

            return back()->withErrors(['email' => $lockedUntil ? LoginAttemptService::lockedMessage($lockedUntil) : 'Email hoặc mật khẩu chưa đúng.'])->onlyInput('email');
        }
        if (! $user->active) {
            $this->auditFor(null, 'auth.login_blocked', $user->id, $this->signInSource($request));

            return back()->withErrors(['email' => 'Tài khoản đã bị khóa. Hãy liên hệ chủ quán.'])->onlyInput('email');
        }
        if ($user->role !== 'owner' && $user->email_verified_at === null && StaffEmailVerification::required()) {
            // At most one new link every 10 minutes, so repeated sign-in attempts do not flood the inbox.
            $sent = false;
            if (! RateLimiter::tooManyAttempts('staff-verify-link:'.$user->id, 1)) {
                RateLimiter::hit('staff-verify-link:'.$user->id, 600);
                $sent = StaffEmailVerification::send($user);
            }
            $this->auditFor(null, 'auth.login_unverified_email', $user->id, $this->signInSource($request));

            return back()->withErrors(['email' => 'Email của bạn chưa được xác thực. '.($sent ? 'Đã gửi link xác thực đến '.TwoFactorEmail::masked($user->email).'. Bấm vào link trong email rồi đăng nhập lại.' : 'Mở email xác thực đã gửi trước đó (kiểm tra cả Thư rác), hoặc nhờ chủ quán gửi lại.')])->onlyInput('email');
        }
        if ($user->two_factor_confirmed_at !== null) {
            $request->session()->forget(['two_factor.email_code', 'two_factor.email_sent_at']);
            $request->session()->put('two_factor.pending', ['id' => $user->id, 'expires' => now()->addMinutes(TwoFactorController::CHALLENGE_MINUTES)->timestamp]);

            return redirect()->route('two-factor.challenge');
        }
        Auth::login($user);
        $request->session()->regenerate();
        $this->recordSignIn($request, $user->id, ['two_factor' => false]);

        return redirect()->intended(StaffMenu::home($user));
    }

    public function logout(Request $request): RedirectResponse
    {
        if (Auth::id()) {
            $this->audit('auth.logout', 'user', (int) Auth::id());
        }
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
        [$products, $sizes, $toppings, $options] = $this->guestCatalog($table);
        $categories = $products->groupBy(fn (object $product) => $product->category ?: 'Món khác');
        $photoCredits = ProductImage::credits($products->pluck('image_path'));

        return view('guest.menu', compact('table', 'products', 'categories', 'sizes', 'toppings', 'options', 'photoCredits'));
    }

    public function cart(string $token): View
    {
        $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->first();
        abort_unless($table, 404);
        [$products, $sizes, $toppings, $options] = $this->guestCatalog($table);
        $products = $products->map(fn (object $product) => [
            'id' => $product->id, 'name' => $product->name, 'price' => (int) $product->price, 'image' => ProductImage::url($product->image_path),
        ])->values();
        $sizes = $sizes->map(fn (Collection $rows) => $rows->map(fn (object $size) => ['id' => $size->id, 'name' => $size->name, 'price' => (int) $size->price])->values());
        $toppings = $toppings->map(fn (Collection $rows) => $rows->map(fn (object $topping) => ['id' => $topping->id, 'name' => $topping->name, 'price' => (int) $topping->price])->values());

        return view('guest.cart', compact('table', 'products', 'sizes', 'toppings', 'options'));
    }

    /**
     * Orderable menu for a table in category order, with available sizes, toppings and option groups.
     * A product whose sizes are all unavailable is left out.
     *
     * @return array{0: Collection<int, object>, 1: Collection<int, Collection<int, object>>, 2: Collection<int, Collection<int, object>>, 3: Collection<int, mixed>}
     */
    private function guestCatalog(object $table): array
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

    public function submitOrder(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(OrderItems::rules());
        $receipt = DB::transaction(function () use ($data, $token) {
            $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            $existing = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
                ->where('b.request_key', $data['request_key'])
                ->select('b.id', 'b.receipt_token', 's.cafe_table_id')->first();
            if ($existing) {
                abort_unless(in_array($existing->cafe_table_id, [$table->id, TableGroup::hostTableId($table->id)], true), 409);
                $stored = DB::table('order_items')->where('order_batch_id', $existing->id)->orderBy('id')->get(['product_id', 'product_size_id', 'topping_ids', 'option_value_ids', 'quantity', 'note']);
                abort_unless($stored->count() === count($data['items']), 409);
                foreach ($stored as $index => $item) {
                    $incoming = $data['items'][$index];
                    $incomingToppingIds = collect($incoming['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
                    $incomingOptionIds = collect($incoming['option_value_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
                    abort_unless($item->product_id === (int) $incoming['product_id'] && $item->product_size_id === (isset($incoming['size_id']) ? (int) $incoming['size_id'] : null) && (json_decode($item->topping_ids ?? '[]', true) ?: []) === $incomingToppingIds && (json_decode($item->option_value_ids ?? '[]', true) ?: []) === $incomingOptionIds && $item->quantity === (int) $incoming['quantity'] && ($item->note ?? '') === ($incoming['note'] ?? ''), 409);
                }

                return $existing->receipt_token;
            }
            $orderId = $this->openOrderForTable($table->id);
            $receipt = Str::random(48);
            $batchId = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => $receipt,
                'status' => 'pending', 'source' => 'qr', 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderItems::insert($batchId, $data['items'], (bool) $table->is_demo);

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
            ->select('b.*', 't.name as table_name', 't.area as table_area', 't.qr_token', 's.closed_at')->first();
        abort_unless($batch, 404);
        abort_if($batch->closed_at, 410, 'Phiên bàn đã kết thúc.');
        $items = DB::table('order_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_batch_id', $batch->id)->orderBy('i.id')->select('i.*', 'p.image_path')->get();
        $table = (object) ['name' => $batch->table_name, 'area' => $batch->table_area, 'qr_token' => $batch->qr_token];
        // Running bill of the table's current visit (SRS A05.10): confirmed lines only, no guest details.
        $order = DB::table('orders')->find($batch->order_id);
        $billItems = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $order->id)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')->select('i.name_snapshot', 'i.size_name_snapshot', 'i.quantity', 'i.line_total')->get();
        $bill = OrderLedger::summary($order);

        return view('guest.receipt', compact('batch', 'items', 'table', 'billItems', 'bill'));
    }

    public function dashboard(): View|RedirectResponse
    {
        if (! StaffRoles::can(Auth::user()->role, 'dashboard')) {
            return redirect(StaffMenu::home(Auth::user()));
        }
        $board = TableBoard::build();
        $batches = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->join('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'pending')->whereNull('s.closed_at')->whereNull('t.deleted_at')
            ->select('b.*', 't.name as table_name', 't.is_demo', 's.id as session_id')->orderBy('b.created_at')->get();
        $tickets = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')->where('o.status', 'open')->whereNull('t.deleted_at')->whereIn('i.status', ['pending', 'preparing', 'ready'])
            ->select('i.*', 't.name as table_name', 's.id as session_id', 'o.is_demo', 'o.channel', 'o.pickup_number', 'o.source', 'o.pickup_at', 'o.id as order_id', 'b.created_at as ordered_at', 'b.confirmed_at')
            ->orderBy('b.confirmed_at')->orderBy('b.id')->get();
        $partyLabels = TableGroup::labels($batches->pluck('session_id')->merge($tickets->pluck('session_id')));
        foreach ($batches as $batch) {
            $batch->table_name = $partyLabels[$batch->session_id] ?? $batch->table_name;
        }
        foreach ($tickets as $ticket) {
            $ticket->place = OrderLedger::label($ticket, $partyLabels[$ticket->session_id] ?? $ticket->table_name).KitchenController::onlineNote($ticket);
        }
        $onlineBatches = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('b.status', 'pending')->where('o.source', 'web')->where('o.status', 'open')
            ->select('b.*', 'o.pickup_number', 'o.pickup_at', 'o.contact_name', 'o.contact_phone', 'o.pay_method')->orderBy('o.pickup_at')->get();
        $batchItems = DB::table('order_items')->whereIn('order_batch_id', $batches->pluck('id')->merge($onlineBatches->pluck('id')))->get()->groupBy('order_batch_id');
        $takeaways = DB::table('orders')->where('channel', 'takeaway')->where('status', 'open')
            ->whereNotExists(fn ($query) => $query->from('order_batches')->whereColumn('order_batches.order_id', 'orders.id')->where('order_batches.status', 'pending'))
            ->orderBy('id')->get();
        foreach ($takeaways as $takeaway) {
            $takeaway->summary = OrderLedger::summary($takeaway);
            $takeaway->open_items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('b.order_id', $takeaway->id)->whereIn('i.status', ['pending', 'preparing', 'ready'])->pluck('i.status');
        }
        $shift = CashDrawer::current();
        $guestRequests = DB::table('service_requests as r')->join('cafe_tables as t', 't.id', '=', 'r.cafe_table_id')
            ->where('r.status', 'open')->select('r.*', 't.name as table_name')->orderBy('r.created_at')->get();

        $pendingBookings = DB::table('reservations')->where('status', 'pending')->where('reserved_at', '>=', now()->startOfDay())->count();

        return view('staff.dashboard', compact('board', 'batches', 'onlineBatches', 'tickets', 'batchItems', 'takeaways', 'shift', 'guestRequests', 'pendingBookings'));
    }

    public function tableDetail(int $id): View|RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $table = DB::table('cafe_tables')->whereNull('deleted_at')->find($id);
        abort_unless($table, 404);
        $table->area_name = $table->area_id ? DB::table('areas')->where('id', $table->area_id)->value('name') : $table->area;
        $session = DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->first();
        if (! $session && ($hostSession = TableGroup::openSessionFor($id))) {
            return redirect()->route('staff.table', $hostSession->cafe_table_id)
                ->with('info', $table->name.' đang ghép với bàn này, món và hóa đơn được tính chung.');
        }
        $order = $session ? DB::table('orders')->where('table_session_id', $session->id)->first() : null;
        $context = $order ? OrderLedger::context($order) : null;
        $shift = CashDrawer::current();
        $joinedTables = $session ? TableGroup::joinedTo($session->id) : collect();
        $openSessionIds = DB::table('table_sessions')->whereNull('closed_at')->pluck('id');
        $otherTables = DB::table('cafe_tables as t')
            ->leftJoin('table_sessions as s', fn ($join) => $join->on('s.cafe_table_id', '=', 't.id')->whereNull('s.closed_at'))
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->where('t.id', '!=', $id)->where('t.active', true)->whereNull('t.deleted_at')->where('t.is_demo', $table->is_demo)
            ->select('t.id', 't.name', 't.capacity', 't.joined_session_id', 's.id as session_id', 'a.name as area_name')
            ->orderByRaw('a.sort_order is null')->orderBy('a.sort_order')->orderBy('t.name')->get();
        $freeTables = $otherTables->filter(fn ($other) => ! $other->session_id && ! $openSessionIds->contains($other->joined_session_id))->values();
        $servingTables = $otherTables->whereNotNull('session_id')->values();
        $groupTableIds = $joinedTables->pluck('id')->push($id)->all();
        $guestRequests = DB::table('service_requests as r')->join('cafe_tables as t', 't.id', '=', 'r.cafe_table_id')
            ->whereIn('r.cafe_table_id', $groupTableIds)->where('r.status', 'open')->orderBy('r.created_at')->select('r.*', 't.name as table_name')->get();

        return view('staff.table', compact('table', 'session', 'order', 'context', 'shift', 'joinedTables', 'freeTables', 'servingTables', 'guestRequests'));
    }

    public function counterOrderPage(int $id): View
    {
        $this->role(['owner', 'cashier']);
        $table = DB::table('cafe_tables')->where('id', $id)->where('active', true)->whereNull('deleted_at')->first();
        abort_unless($table, 404);
        $catalog = OrderItems::catalog((bool) $table->is_demo);

        return view('staff.order', [
            'table' => $table, 'catalog' => $catalog, 'formAction' => url('/staff/tables/'.$table->id.'/order'),
            'backUrl' => route('staff.table', $table->id), 'heading' => 'Gọi món cho '.$table->name, 'cartKey' => 'table-'.$table->id,
        ]);
    }

    public function submitCounterOrder(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate(OrderItems::rules());
        DB::transaction(function () use ($data, $id) {
            $table = DB::table('cafe_tables')->where('id', $id)->where('active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            $existing = DB::table('order_batches')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                return;
            }
            $orderId = $this->openOrderForTable($table->id);
            $batchId = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => Str::random(48),
                'status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderItems::insert($batchId, $data['items'], (bool) $table->is_demo);
            Stock::reserveForBatch($batchId);
            $order = DB::table('orders')->find($orderId);
            DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'active', 'updated_at' => now()]);
            $this->audit('batch.created_at_counter', 'order_batch', $batchId);
        }, 3);

        DB::table('pos_drafts')->where('user_id', Auth::id())->where('request_key', $data['request_key'])->delete();

        return redirect()->route('staff.table', $id)->with('success', 'Đã ghi món tại quầy và chuyển đến pha chế.');
    }

    public function printTicket(int $id): View
    {
        $this->role(['owner', 'cashier', 'barista']);
        $batch = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.id', $id)->where('b.status', 'confirmed')
            ->select('b.*', 't.name as table_name', 'o.channel', 'o.pickup_number', 'o.source', 'o.pickup_at')->first();
        abort_unless($batch, 404);
        $batch->place = OrderLedger::label($batch, $batch->table_name).KitchenController::onlineNote($batch);
        $items = DB::table('order_items')->where('order_batch_id', $id)->where('status', '!=', 'cancelled')->get();

        return view('staff.print-ticket', compact('batch', 'items'));
    }

    public function printReceipt(int $id): View
    {
        $this->role(['owner', 'cashier']);
        ReceiptSnapshot::capture($id);
        $snapshot = DB::table('receipt_snapshots')->where('order_id', $id)->first();
        if ($snapshot) {
            $data = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
            $order = (object) $data['order'];
            $order->place = $data['place'];
            $items = collect($data['items'])->map(fn ($item) => (object) $item);
            $payments = collect($data['payments'])->map(fn ($payment) => (object) $payment);
            $refunds = collect($data['refunds'])->map(fn ($refund) => (object) $refund);

            return view('staff.print-receipt', [
                'order' => $order, 'items' => $items, 'payments' => $payments, 'refunds' => $refunds,
                'summary' => $data['summary'], 'receiptShop' => $data['shop'],
                'issuedAt' => $data['issued_at'], 'receiptNumber' => 'POS-'.str_pad((string) $snapshot->id, 8, '0', STR_PAD_LEFT),
            ]);
        }
        $order = DB::table('orders as o')->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('o.id', $id)->select('o.*', 't.name as table_name')->first();
        abort_unless($order, 404);
        $partyName = $order->status === 'open' && $order->table_session_id ? (TableGroup::labels([$order->table_session_id])[$order->table_session_id] ?? null) : null;
        $order->place = OrderLedger::label($order, $partyName ?? $order->table_name);
        $items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $id)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->select('i.*')->get();
        $payments = DB::table('payments')->where('order_id', $id)->where('status', 'succeeded')->get();
        $refunds = DB::table('refunds')->where('order_id', $id)->get();
        $summary = OrderLedger::summary($order);

        return view('staff.print-receipt', compact('order', 'items', 'payments', 'refunds', 'summary'));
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
            abort_if(DB::table('order_batches')->where('order_id', $order->id)->where('status', 'pending')->exists(), 409, 'Bàn còn lượt gọi chờ xác nhận.');
            $items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('b.order_id', $order->id)->where('b.status', 'confirmed')->select('i.status', 'i.line_total')->get();
            abort_if($items->contains(fn ($item) => ! in_array($item->status, ['served', 'cancelled'], true)), 409, 'Bàn còn món chưa giao.');
            abort_if($items->where('status', '!=', 'cancelled')->sum('line_total') > 0, 409, 'Bàn còn tiền cần thu. Hãy thanh toán thay vì giải phóng bàn.');
            abort_if(OrderLedger::summary($order)['net_paid'] !== 0, 409, 'Bàn còn tiền khách đã trả. Hãy hoàn tiền trước khi giải phóng bàn.');
            DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('table_sessions')->where('id', $session->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            OrderLedger::closeGuestRequests($session->id);
            TableGroup::release($session->id);
            $this->audit('table.closed_empty', 'cafe_table', $id);
        }, 3);

        return redirect()->route('staff.dashboard')->with('success', 'Đã giải phóng bàn không có tiền cần thu.');
    }

    public function confirmBatch(int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $isOnline = DB::transaction(function () use ($id) {
            $batch = DB::table('order_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch, 409);
            $order = DB::table('orders')->find($batch->order_id);
            $isOnline = ($order->source ?? 'pos') === 'web';
            abort_if($isOnline && $order->status === 'cancelled', 409, 'Đơn online này đã bị hủy.');
            abort_unless($batch->status === 'pending', 409);
            abort_unless($order->status === 'open', 409, 'Đơn này đã đóng hoặc đã bị hủy.');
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
            Stock::reserveForBatch($id);
            DB::table('order_batches')->where('id', $id)->update(['status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now(), 'updated_at' => now()]);
            // An online pickup order has no table session to wake up.
            if ($order->table_session_id) {
                DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'active', 'updated_at' => now()]);
            }
            $this->audit('batch.confirmed', 'order_batch', $id);

            return $isOnline;
        }, 3);

        return back()->with('success', $isOnline ? 'Đã nhận đơn online và chuyển món đến pha chế.' : 'Đã xác nhận và chuyển món đến pha chế.');
    }

    public function rejectBatch(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $isOnline = DB::transaction(function () use ($id, $data) {
            $batch = DB::table('order_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && $batch->status === 'pending', 409);
            DB::table('order_batches')->where('id', $id)->update(['status' => 'rejected', 'rejection_reason' => $data['reason'], 'updated_at' => now()]);
            DB::table('order_items')->where('order_batch_id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            // An online order is a single request: refusing it ends the order (SRS A06).
            $cancelled = DB::table('orders')->where('id', $batch->order_id)->where('source', 'web')->where('status', 'open')
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit('batch.rejected', 'order_batch', $id, ['reason' => $data['reason']]);

            return $cancelled > 0;
        }, 3);

        return back()->with('success', $isOnline ? 'Đã từ chối đơn online. Khách thấy lý do trên trang theo dõi đơn.' : 'Đã từ chối lượt gọi.');
    }

    public function cancelItem(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $restored = DB::transaction(function () use ($id, $data) {
            $item = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id')
                ->where('i.id', $id)->select('i.*', 'b.status as batch_status', 'b.order_id', 'o.status as order_status')->lockForUpdate()->first();
            abort_unless($item, 404);
            abort_unless($item->batch_status === 'confirmed' && $item->order_status === 'open', 409, 'Chỉ hủy được món của bàn đang phục vụ.');
            abort_if($item->status === 'cancelled', 409, 'Món này đã được hủy trước đó.');
            abort_if($item->status === 'served' && Auth::user()->role !== 'owner', 409, 'Món đã giao chỉ chủ quán mới được hủy.');
            $restored = Stock::releaseForItem($id);
            if (! $restored && in_array($item->status, ['preparing', 'ready', 'served'], true)) {
                InventoryService::classifyCancelledAfterPrep($id, $data['reason']);
            }
            DB::table('order_items')->where('id', $id)->update([
                'status' => 'cancelled', 'cancel_reason' => $data['reason'], 'cancelled_by' => Auth::id(),
                'cancelled_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('item.cancelled', 'order_item', $id, ['reason' => $data['reason'], 'previous_status' => $item->status, 'stock_released' => $restored]);
            OrderLedger::tryComplete($item->order_id);
            $this->cancelEmptyWebOrder($item->order_id);

            return $restored;
        }, 3);

        return back()->with('success', $restored ? 'Đã hủy món và trả lại nguyên liệu đang giữ.' : 'Đã hủy món. Nguyên liệu đã pha được tính là hao hụt.');
    }

    /**
     * A website pickup order whose every dish was cancelled at the counter has nothing left to hand over: close it
     * as cancelled so it leaves the open list and the guest's tracking page says so. Call inside a transaction.
     * An order holding money stays open until the money is refunded.
     */
    private function cancelEmptyWebOrder(int $orderId): void
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if (! $order || ($order->source ?? 'pos') !== 'web' || $order->status !== 'open') {
            return;
        }
        $batches = DB::table('order_batches')->where('order_id', $orderId)->get();
        if ($batches->contains('status', 'pending')) {
            return;
        }
        $hasDishes = DB::table('order_items')->whereIn('order_batch_id', $batches->where('status', 'confirmed')->pluck('id'))
            ->where('status', '!=', 'cancelled')->exists();
        if ($hasDishes || OrderLedger::summary($order)['net_paid'] !== 0) {
            return;
        }
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    public function itemStatus(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier', 'barista']);
        $data = $request->validate(['status' => 'required|in:preparing,ready,served']);
        $completed = DB::transaction(function () use ($id, $data) {
            $item = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('i.id', $id)->select('i.*', 'b.status as batch_status', 'b.order_id')->lockForUpdate()->first();
            abort_unless($item && $item->batch_status === 'confirmed', 409);
            $next = ['pending' => 'preparing', 'preparing' => 'ready', 'ready' => 'served'];
            abort_unless(($next[$item->status] ?? null) === $data['status'], 409);
            if ($data['status'] === 'served') {
                $this->role(['owner', 'cashier']);
            }
            DB::table('order_items')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);
            if ($data['status'] === 'preparing') {
                Stock::consumeForItem($id);
            }
            $this->audit('item.'.$data['status'], 'order_item', $id);

            return $data['status'] === 'served' && OrderLedger::tryComplete($item->order_id);
        }, 3);

        return back()->with('success', $completed ? 'Đã giao món. Đơn đã thanh toán đủ nên được hoàn tất.' : 'Đã cập nhật trạng thái món.');
    }

    public function admin(): View
    {
        $this->role(['owner']);
        $todayPayments = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.is_demo', false)->where('p.status', 'succeeded')->whereDate('p.created_at', now()->toDateString())
            ->select('p.*')->get();
        $todayRefunds = DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('o.is_demo', false)->whereDate('r.created_at', now()->toDateString())->select('r.*')->get();
        $todayCash = $todayPayments->where('method', 'cash')->sum('amount') - $todayRefunds->where('method', 'cash')->sum('amount');
        $todayTransfer = $todayPayments->where('method', 'transfer')->sum('amount') - $todayRefunds->where('method', 'transfer')->sum('amount');
        $todayOrders = DB::table('orders')->where('is_demo', false)->where('status', 'completed')->whereDate('completed_at', now()->toDateString())->count();
        $tables = DB::table('cafe_tables')->whereNull('deleted_at')->get();
        $openTableIds = DB::table('table_sessions')->whereNull('closed_at')->distinct()->pluck('cafe_table_id')->all();
        $tableStats = [
            'total' => $tables->count(),
            'active' => $tables->where('active', true)->count(),
            'serving' => $tables->whereIn('id', $openTableIds)->count(),
        ];
        $products = DB::table('products')->select('id', 'available', 'is_demo')->get();
        $productStats = [
            'total' => $products->count(),
            'available' => $products->where('available', true)->count(),
            'soldOut' => $products->where('available', false)->count(),
        ];
        $users = DB::table('users')->select('role')->get();
        $userStats = [
            'total' => $users->count(),
            'cashier' => $users->where('role', 'cashier')->count(),
            'barista' => $users->where('role', 'barista')->count(),
        ];
        $lowStockIngredients = DB::table('ingredients')->whereRaw('stock_milli - reserved_milli <= low_stock_milli')->orderBy('name')->get();
        $servingTables = $tables->whereIn('id', $openTableIds)->sortBy('name')->values();

        $stats = DashboardStats::build();

        return view('admin.dashboard', compact('todayCash', 'todayTransfer', 'todayOrders', 'tableStats', 'productStats', 'userStats', 'lowStockIngredients', 'servingTables', 'stats'));
    }

    public function tablesPage(): View
    {
        $this->role(['owner']);
        $areas = DB::table('areas')->orderBy('sort_order')->orderBy('name')->get();
        $tables = DB::table('cafe_tables')->whereNull('deleted_at')->orderBy('name')->get();
        $openSessionIds = DB::table('table_sessions')->whereNull('closed_at')->pluck('id');
        $tableIdsWithOpenSession = DB::table('table_sessions')->whereIn('cafe_table_id', $tables->pluck('id'))->whereNull('closed_at')->distinct()->pluck('cafe_table_id')
            ->merge($tables->whereIn('joined_session_id', $openSessionIds)->pluck('id'))->unique()->values()->all();

        return view('admin.tables', compact('areas', 'tables', 'tableIdsWithOpenSession'));
    }

    public function productsPage(Request $request): View
    {
        $this->role(['owner']);
        $filters = $request->validate(['q' => 'nullable|string|max:120', 'category_id' => 'nullable|integer', 'status' => 'nullable|in:available,sold_out,deleted']);
        $showDeleted = ($filters['status'] ?? null) === 'deleted';
        $categories = DB::table('categories')->orderBy('sort_order')->orderBy('name')->get();
        $categoryCounts = DB::table('products')->selectRaw('category_id, count(*) as total')->groupBy('category_id')->pluck('total', 'category_id');
        $products = DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->when($showDeleted, fn ($query) => $query->whereNotNull('p.discontinued_at'), fn ($query) => $query->whereNull('p.discontinued_at'))
            ->when($filters['q'] ?? null, fn ($query, $search) => $query->where('p.name', 'like', '%'.$search.'%'))
            ->when($filters['category_id'] ?? null, fn ($query, $categoryId) => $query->where('p.category_id', $categoryId))
            ->when(($filters['status'] ?? null) === 'available', fn ($query) => $query->where('p.available', true))
            ->when(($filters['status'] ?? null) === 'sold_out', fn ($query) => $query->where('p.available', false))
            ->select('p.*', 'c.icon as category_icon')
            ->orderByRaw('c.sort_order is null')->orderBy('c.sort_order')->orderBy('p.sort_order')->orderBy('p.name')->get();
        $sizeCounts = DB::table('product_sizes')->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id');
        $toppingCounts = DB::table('product_toppings')->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id');
        $totalProducts = DB::table('products')->whereNull('discontinued_at')->count();
        $deletedCount = DB::table('products')->whereNotNull('discontinued_at')->count();

        return view('admin.products', compact('products', 'categories', 'categoryCounts', 'filters', 'sizeCounts', 'toppingCounts', 'totalProducts', 'deletedCount', 'showDeleted'));
    }

    public function productPage(int $id): View
    {
        $this->role(['owner']);
        $product = DB::table('products')->whereNull('discontinued_at')->find($id);
        abort_unless($product, 404);
        $sizes = DB::table('product_sizes')->where('product_id', $id)->orderBy('sort_order')->orderBy('price')->get();
        $toppings = DB::table('product_toppings')->where('product_id', $id)->orderBy('name')->get();
        $categories = DB::table('categories')->orderBy('sort_order')->orderBy('name')->get();
        $recipe = $this->recipeSheet($product, $sizes, $toppings);

        return view('admin.product', compact('product', 'sizes', 'toppings', 'categories', 'recipe'));
    }

    /**
     * Công thức của một món, sắp theo nguyên liệu: định lượng chung, định lượng riêng từng size, topping và giá vốn từng size.
     *
     * @return array{rows: Collection<int, object>, toppings: Collection<int, object>, costs: array<int, array{label: ?string, price: int, cost: int}>, ingredients: Collection<int, object>, canEdit: bool}
     */
    private function recipeSheet(object $product, Collection $sizes, Collection $toppings): array
    {
        $lines = DB::table('product_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->where('r.product_id', $product->id)
            ->get(['r.ingredient_id', 'r.product_size_id', 'r.quantity_milli', 'r.takeaway', 'i.name', 'i.unit', 'i.avg_cost']);
        $rows = $lines->groupBy('ingredient_id')->map(function ($group) use ($sizes): object {
            $first = $group->first();
            $base = $group->firstWhere('product_size_id', null);
            $perSize = [];
            foreach ($sizes as $size) {
                $override = $group->firstWhere('product_size_id', $size->id);
                $perSize[$size->id] = $override
                    ? ['milli' => (int) $override->quantity_milli, 'own' => true]
                    : ['milli' => $base ? (int) $base->quantity_milli : 0, 'own' => false];
            }

            return (object) [
                'ingredient_id' => (int) $first->ingredient_id, 'name' => $first->name, 'unit' => $first->unit,
                'base' => $base ? (int) $base->quantity_milli : null,
                'base_cost' => $base ? (int) round($base->quantity_milli / 1000 * (float) $first->avg_cost) : null,
                'sizes' => $perSize, 'takeaway' => (bool) $group->contains('takeaway', true),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $toppingLines = DB::table('topping_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->whereIn('r.product_topping_id', $toppings->pluck('id'))
            ->orderBy('i.name')->get(['r.product_topping_id', 'r.ingredient_id', 'r.quantity_milli', 'i.name', 'i.unit'])
            ->groupBy('product_topping_id');
        $toppingSheet = $toppings->map(fn ($topping) => (object) [
            'id' => $topping->id, 'name' => $topping->name, 'lines' => $toppingLines->get($topping->id, collect()),
        ]);

        $costs = $sizes->isEmpty()
            ? [['label' => null, 'price' => (int) $product->price, 'cost' => Stock::estimatedCost($product->id)]]
            : $sizes->map(fn ($size) => ['label' => $size->name, 'price' => (int) $size->price, 'cost' => Stock::estimatedCost($product->id, $size->id)])->values()->all();

        return [
            'rows' => $rows,
            'toppings' => $toppingSheet,
            'costs' => $costs,
            'ingredients' => DB::table('ingredients')->where(fn ($query) => $query->whereNull('active')->orWhere('active', true))->orderBy('name')->get(['id', 'name', 'unit']),
            'canEdit' => StaffRoles::allowed((string) auth()->user()?->role, 'inventory.manage'),
        ];
    }

    public function usersPage(): View
    {
        $this->role(['owner']);
        $users = DB::table('users')->whereNull('deleted_at')->select('id', 'name', 'email', 'email_verified_at', 'role', 'active', 'created_at')->orderBy('name')->get()
            ->sortBy(fn (object $user): int => (int) array_search($user->role, array_keys(StaffRoles::LABELS), true))->values();
        $extraRoles = DB::table('user_roles as r')->join('users as u', 'u.id', '=', 'r.user_id')->whereColumn('r.role_code', '!=', 'u.role')
            ->get(['r.user_id', 'r.role_code'])->groupBy('user_id')
            ->map(fn ($rows): string => $rows->map(fn (object $row): string => StaffRoles::label($row->role_code))->unique()->implode(', '));

        $deletedCount = DB::table('users')->whereNotNull('deleted_at')->count();
        $mailboxReady = ShopMailbox::configured();

        return view('admin.users', compact('users', 'extraRoles', 'deletedCount', 'mailboxReady'));
    }

    public function addTable(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:40|unique:cafe_tables,live_name', 'area_id' => 'nullable|integer|exists:areas,id', 'capacity' => 'nullable|integer|min:1|max:100']);
        $areaId = $data['area_id'] ?? null;
        $id = DB::table('cafe_tables')->insertGetId([
            'name' => $data['name'], 'live_name' => $data['name'], 'area_id' => $areaId, 'area' => $areaId ? DB::table('areas')->where('id', $areaId)->value('name') : null,
            'capacity' => $data['capacity'] ?? null, 'qr_token' => Str::random(40),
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
        $areaName = $table->area_id ? DB::table('areas')->where('id', $table->area_id)->value('name') : $table->area;
        $svg = TableQrCard::svg($table, $areaName);
        $fileName = 'qr-'.Str::slug($table->name).'.svg';

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Content-Disposition' => 'inline; filename="'.$fileName.'"', 'Cache-Control' => 'private, max-age=60']);
    }

    public function toggleTable(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            if ($table->active) {
                abort_if(DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->exists() || TableGroup::isJoined($id), 409, 'Bàn còn phiên đang mở.');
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
            abort_if(DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->exists() || TableGroup::isJoined($id), 409, 'Bàn đang có phiên phục vụ. Hãy kết thúc phiên trước khi xóa bàn.');
            DB::table('cafe_tables')->where('id', $id)->update(['active' => false, 'live_name' => null, 'deleted_at' => now(), 'updated_at' => now()]);
            $this->audit('table.deleted', 'cafe_table', $id, ['name' => $table->name]);
        });

        return redirect()->route('admin.tables')->with('success', 'Đã xóa bàn và vô hiệu mã QR của bàn.');
    }

    public function addProduct(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'category_id' => 'required|integer|exists:categories,id',
            'description' => 'nullable|string|max:1000', 'price' => 'required|integer|min:0|max:100000000', 'image' => ProductImage::rules(),
        ]);
        $id = DB::table('products')->insertGetId([
            'name' => $data['name'], 'category_id' => $data['category_id'], 'category' => DB::table('categories')->where('id', $data['category_id'])->value('name'),
            'description' => $data['description'] ?? null, 'price' => $data['price'],
            'image_path' => $request->hasFile('image') ? ProductImage::store($request->file('image')) : null,
            'sort_order' => (int) DB::table('products')->max('sort_order') + 1,
            'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('product.created', 'product', $id, ['name' => $data['name'], 'price' => $data['price']]);

        return redirect()->route('admin.products.edit', $id)->with('success', 'Đã thêm món. Bạn có thể thêm size và topping ngay bên dưới.');
    }

    public function updateProduct(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $validated = $request->validate([
            'name' => 'required|string|max:120', 'category_id' => 'required|integer|exists:categories,id',
            'description' => 'nullable|string|max:1000', 'price' => 'required|integer|min:0|max:100000000', 'available' => 'required|boolean',
            'image' => ProductImage::rules(), 'remove_image' => 'nullable|boolean',
            'ingredients' => 'nullable|string|max:500', 'allergens' => 'nullable|string|max:255',
            'is_featured' => 'nullable|boolean', 'new_until' => 'nullable|date',
        ]);
        $product = DB::table('products')->find($id);
        abort_unless($product, 404);
        abort_if($product->discontinued_at !== null, 409, 'Món này đã bị xóa khỏi thực đơn. Hãy khôi phục món trước khi sửa.');
        $data = collect($validated)->only(['name', 'category_id', 'description', 'price', 'available', 'ingredients', 'allergens', 'new_until'])->all();
        $data['is_featured'] = $request->boolean('is_featured') ? 1 : 0;
        $data['category'] = DB::table('categories')->where('id', $data['category_id'])->value('name');
        if ($request->hasFile('image')) {
            $data['image_path'] = ProductImage::store($request->file('image'));
        } elseif ($request->boolean('remove_image')) {
            $data['image_path'] = null;
        }
        if (array_key_exists('image_path', $data) && $data['image_path'] !== $product->image_path) {
            ProductImage::forget($product->image_path);
        }
        DB::table('products')->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->audit('product.updated', 'product', $id, ['name' => $product->name, 'changes' => $this->changes($product, $data)]);

        return back()->with('success', 'Đã cập nhật món.');
    }

    /**
     * Xóa món khỏi thực đơn: món chưa từng bán thì xóa hẳn, món đã có lịch sử thì chuyển sang "đã xóa" để giữ đơn cũ.
     */
    public function deleteProduct(int $id, ProductCatalogService $catalog): RedirectResponse
    {
        $this->role(['owner']);
        $product = DB::table('products')->whereNull('discontinued_at')->find($id);
        abort_unless($product, 404);

        $hasHistory = DB::table('order_items')->where('product_id', $id)->exists()
            || DB::table('combo_items')->where('product_id', $id)->exists()
            || DB::table('product_price_histories')->where('product_id', $id)->exists();

        if ($hasHistory) {
            $catalog->discontinueProduct($id, 'Đã xóa khỏi thực đơn', (int) auth()->id());

            return redirect()->route('admin.products')->with('success', 'Đã xóa "'.$product->name.'" khỏi thực đơn. Món đã có trong đơn cũ nên được giữ lại trong mục "Món đã xóa" để báo cáo không bị sai; bạn có thể khôi phục ở đó.');
        }

        $catalog->deleteProduct($id, (int) auth()->id());

        return redirect()->route('admin.products')->with('success', 'Đã xóa hẳn "'.$product->name.'" (món chưa từng được bán).');
    }

    /**
     * Khôi phục món đã xóa: món quay lại danh sách ở trạng thái Tạm hết để chủ quán kiểm tra rồi mở bán.
     */
    public function restoreProduct(int $id, ProductCatalogService $catalog): RedirectResponse
    {
        $this->role(['owner']);
        $product = DB::table('products')->whereNotNull('discontinued_at')->find($id);
        abort_unless($product, 404);
        $catalog->restoreProduct($id, (int) auth()->id());

        return redirect()->route('admin.products.edit', $id)->with('success', 'Đã khôi phục "'.$product->name.'". Món đang ở trạng thái Tạm hết: kiểm tra giá rồi chọn "Đang bán" để mở bán lại.');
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
        $this->audit('product_size.created', 'product_size', $id, ['product_id' => $productId, 'name' => $data['name'], 'price' => $data['price']]);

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
        $this->audit('product_size.updated', 'product_size', $id, ['product_id' => $size->product_id, 'name' => $size->name, 'changes' => $this->changes($size, $data)]);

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
        $this->audit('product_topping.created', 'product_topping', $id, ['product_id' => $productId, 'name' => $data['name'], 'price' => $data['price']]);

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
        $this->audit('product_topping.updated', 'product_topping', $id, ['product_id' => $topping->product_id, 'name' => $topping->name, 'changes' => $this->changes($topping, $data)]);

        return back()->with('success', 'Đã cập nhật topping.');
    }

    public function addUser(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|unique:users,email', 'password' => 'required|string|min:12', 'role' => ['required', Rule::in(array_keys(StaffRoles::assignable()))]]);
        $user = User::create($data);
        $user->role = $data['role'];
        $user->save();
        $this->audit('user.created', 'user', $user->id, ['role' => $data['role']]);
        $linkSent = StaffEmailVerification::send($user);

        return back()->with('success', 'Đã tạo tài khoản nhân viên.'.($linkSent ? ' Đã gửi link xác thực đến '.$user->email.'.' : ''));
    }

    public function toggleUserActive(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $staffMember = $this->manageableStaff($id);
        $active = ! $staffMember->active;
        DB::table('users')->where('id', $id)->update(['active' => $active, 'remember_token' => null, 'updated_at' => now()]);
        if (! $active) {
            $this->endSessionsOf($id);
        }
        $this->audit($active ? 'user.unlocked' : 'user.locked', 'user', $id);

        return back()->with('success', $active ? 'Đã mở khóa tài khoản '.$staffMember->name.'.' : 'Đã khóa tài khoản '.$staffMember->name.' và đăng xuất khỏi mọi thiết bị.');
    }

    public function changeUserRole(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $staffMember = $this->manageableStaff($id);
        $data = $request->validate(['role' => ['required', Rule::in(array_keys(StaffRoles::assignable()))]]);
        if ($data['role'] !== $staffMember->role) {
            DB::transaction(function () use ($id, $staffMember, $data): void {
                DB::table('users')->where('id', $id)->update(['role' => $data['role'], 'updated_at' => now()]);
                // The employee file keeps the main role in this table too: left there, the person would keep its permissions.
                DB::table('user_roles')->where('user_id', $id)->whereIn('role_code', [$staffMember->role, $data['role']])->delete();
                $this->audit('user.role_changed', 'user', $id, ['from' => $staffMember->role, 'to' => $data['role']]);
            });
        }

        return back()->with('success', 'Đã cập nhật vai trò của '.$staffMember->name.'.');
    }

    public function resetUserPassword(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $staffMember = $this->manageableStaff($id);
        $data = $request->validate(['password' => 'required|string|min:12|confirmed']);
        $user = User::findOrFail($id);
        $user->password = $data['password'];
        $user->remember_token = null;
        $user->failed_login_count = 0;
        $user->locked_until = null;
        $user->save();
        $this->endSessionsOf($id);
        $this->audit('user.password_reset', 'user', $id);

        return back()->with('success', 'Đã đặt lại mật khẩu cho '.$staffMember->name.'. Nhân viên cần đăng nhập lại bằng mật khẩu mới.');
    }

    /**
     * Find a cashier or barista account the owner may lock, re-role or reset.
     * Owner accounts are excluded so the owner can never lock themselves out.
     */
    private function manageableStaff(int $id): object
    {
        $staffMember = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($staffMember, 404);
        abort_if($staffMember->role === 'owner', 403);

        return $staffMember;
    }

    /**
     * Sign a user out of every device by removing their stored sessions.
     */
    private function endSessionsOf(int $userId): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->delete();
        }
    }

    /**
     * Return the open order of a table (or of the table it is joined to), opening a new session and order when the table is free.
     */
    private function openOrderForTable(int $tableId): int
    {
        $session = TableGroup::openSessionFor($tableId, true);
        if ($session) {
            return DB::table('orders')->where('table_session_id', $session->id)->value('id');
        }
        DB::table('cafe_tables')->where('id', $tableId)->whereNotNull('joined_session_id')->update(['joined_session_id' => null]);
        $sessionId = DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('orders')->insertGetId([
            'table_session_id' => $sessionId, 'channel' => 'dine_in',
            'is_demo' => (bool) DB::table('cafe_tables')->where('id', $tableId)->value('is_demo'),
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
