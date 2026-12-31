<?php

namespace App\Support;

use App\Models\Customer;
use App\Domains\Operations\Services\C06_Purchase\SupplierDebtPaymentService;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Fills the demo shop: a general menu, six staff, forty guests and weeks of trade, all made up.
 *
 * Orders, payments, stock, cash and working hours go through the same requests the web pages send, with the clock set to
 * that moment, so the figures agree with each other on every page. One request that fails stops the whole build.
 */
class CleanDemoShop
{
    /**
     * Sign-in name => name, role, position, usual shift, pay per hour.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string|null, 4: int}>
     */
    private const STAFF = [
        'chuquan' => ['Chủ quán (mẫu)', 'owner', 'Chủ quán', null, 0],
        'thungan' => ['Lan (thu ngân)', 'cashier', 'Thu ngân', 'SANG', 27000],
        'phache' => ['Minh (pha chế)', 'barista', 'Pha chế', 'SANG', 26000],
        'quanly' => ['Hương (quản lý)', 'manager', 'Quản lý', 'CHIEU', 35000],
        'thukho' => ['Dũng (thủ kho)', 'warehouse', 'Thủ kho', 'SANG', 26000],
        'phucvu' => ['Mai (phục vụ)', 'waiter', 'Phục vụ', 'TOI', 24000],
    ];

    /**
     * Dish of the sample menu => name and price in the demo. Only dishes with a freely licensed photo are kept.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    private const MENU = [
        'Cà phê phin nóng/đá' => ['Cà phê phin', 25000],
        'Cà phê nâu/đen xay' => ['Cà phê sữa đá', 28000],
        'Americano' => ['Americano', 32000],
        'Capuchino/latte' => ['Latte', 38000],
        'Frappe coffee (Cà phê Hy Lạp)' => ['Cà phê đá xay', 42000],
        'Cà phê cốt dừa' => ['Cà phê dừa', 42000],
        'Matcha latte yến mạch' => ['Matcha yến mạch', 45000],
        'Matcha latte xoài/sữa dừa/đậu đỏ' => ['Matcha xoài', 48000],
        'Matcha latte Machiato' => ['Matcha macchiato', 45000],
        'Matcha coconut' => ['Matcha dừa', 45000],
        'Chocolate' => ['Cacao sữa', 35000],
        'Bano Chocolate' => ['Cacao đá xay', 45000],
        'Trà gừng mật ong táo đỏ' => ['Trà gừng mật ong', 35000],
        'Trà chanh' => ['Trà chanh', 25000],
        'Trà đào/vải hạt chia' => ['Trà đào hạt chia', 40000],
        'Trà đào cam sả/cam quế' => ['Trà đào cam sả', 42000],
        'Trà nhài kem cheese hạt dẻ cười' => ['Trà nhài kem phô mai', 45000],
        'Đậu xanh cốt dừa' => ['Đậu xanh cốt dừa', 42000],
        'Sinh tố xoài' => ['Sinh tố xoài', 40000],
        'Kem ly' => ['Kem vani', 35000],
        'Sữa chua việt quất/dâu tằm/mận' => ['Sữa chua việt quất', 42000],
        'Sữa chua đánh đá' => ['Sữa chua đá', 32000],
        'Sữa nóng (đá)' => ['Sữa tươi', 28000],
        'Nước ép cam (mix cà rốt)' => ['Nước ép cam', 40000],
        'Nước dừa (hạt chia)' => ['Nước dừa', 40000],
        'Nước ép ổi' => ['Nước ép ổi', 38000],
        'Nước ép táo (mix cần tây)' => ['Nước ép táo', 45000],
        'Nước ép dứa (mix cà rốt)' => ['Nước ép dứa', 38000],
    ];

    private const BEST_SELLERS = ['Cà phê sữa đá', 'Cà phê sữa đá', 'Cà phê sữa đá', 'Cà phê phin', 'Cà phê phin', 'Trà đào cam sả', 'Trà đào cam sả', 'Latte', 'Trà chanh', 'Cà phê dừa', 'Matcha macchiato'];

    /**
     * Hours guests come in; an hour listed more often is a busier one.
     */
    private const BUSY_HOURS = [7, 7, 8, 8, 8, 9, 9, 10, 11, 13, 14, 14, 15, 16, 17, 19, 19, 20, 20, 20];

    private const PETTY_CASH = [['Mua đá viên', 60000], ['Mua chanh, gừng tươi', 85000], ['Gửi xe giao hàng', 30000], ['Mua khăn giấy', 75000]];

    private const FAMILY_NAMES = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Vũ', 'Đặng', 'Bùi', 'Ngô'];

    private const GIVEN_NAMES = ['Thu An', 'Quốc Bảo', 'Minh Châu', 'Tiến Dũng', 'Hương Giang', 'Gia Hân', 'Khánh Huyền', 'Đăng Khoa'];

    private const GUESTS = 40;

    private readonly Randomizer $dice;

    private readonly Kernel $http;

    private Session $session;

    /** @var Collection<int, object> */
    private Collection $dishes;

    /** @var Collection<int|string, Collection<int, object>> */
    private Collection $sizes;

    public function __construct(private readonly Application $app, private readonly int $days, int $seed, private readonly Carbon $until)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
        $this->http = $app->make(Kernel::class);
    }

    /**
     * @param  callable(int, int): void  $progress
     */
    public function build(callable $progress): void
    {
        $this->app->instance('middleware.disable', true);
        $this->session = $this->app['session']->driver();
        $this->session->start();
        DB::statement('PRAGMA synchronous = OFF');

        $first = $this->until->copy()->startOfDay()->subDays($this->days - 1);
        $this->at($first->copy()->setTime(5, 0));
        $this->openShop($first);
        for ($number = 1; $number <= $this->days; $number++) {
            $this->tradeOneDay($first->copy()->addDays($number - 1), $number);
            $progress($number, $this->days);
        }
        $this->workingHours($first);
        $this->whatIsGoingOnNow();
        Carbon::setTestNow();
        DB::table('sessions')->delete();
        DB::table('settings')->updateOrInsert(['key' => CleanDemo::MARK], ['value' => $this->until->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function openShop(Carbon $first): void
    {
        foreach (self::STAFF as $account => [$name, $role, $position, , $hourly]) {
            // Nobody knows these passwords: the demo is entered with the quick sign-in buttons.
            $user = User::query()->forceCreate(['name' => $name, 'email' => self::address($account), 'password' => Hash::make(Str::random(48)), 'role' => $role, 'active' => true, 'email_verified_at' => now()]);
            DB::table('employees')->insert(['code' => sprintf('NV-%04d', $user->id), 'user_id' => $user->id, 'branch_id' => DB::table('branches')->value('id'), 'full_name' => $name, 'email' => $user->email,
                'hire_date' => $first->copy()->subDays(30)->toDateString(), 'position' => $position, 'department' => $role === 'owner' ? 'management' : $role, 'employment_type' => $role === 'owner' ? 'full_time' : 'part_time',
                'hourly_rate' => $hourly, 'shift_rate' => 0, 'monthly_salary' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        ShopSettings::save([
            'shop_name' => CleanDemo::SHOP_NAME, 'shop_address' => '1 Phố Mẫu', 'shop_phone' => '0900 000 000', 'site_tagline' => 'Quán mẫu để xem thử phần mềm',
            // Open around the clock, so the demo takes orders whenever it is shown.
            'opening_hours' => 'Mở cả ngày (quán mẫu)', 'open_time' => '00:00', 'close_time' => '23:59',
            'bank_bin' => '970422', 'bank_name' => VietQr::BANKS['970422'], 'bank_account_number' => '00000000', 'bank_account_name' => 'QUAN MAU',
        ]);
        DB::table('branches')->update(['address' => '1 Phố Mẫu', 'phone' => '0900 000 000']);
        $this->seed('DemoCafeSeeder', 'SampleShopSeeder');
        $this->useGeneralMenu();
        $this->seed('SampleBusinessSeeder');
        DB::table('employees')->whereNull('user_id')->delete();
        $this->dishes = DB::table('products')->where('available', true)->whereNull('discontinued_at')->orderBy('id')->get()->values();
        $this->sizes = DB::table('product_sizes')->orderBy('sort_order')->get()->groupBy('product_id');
    }

    /**
     * Turns the sample dishes into the general menu and removes the rest, before anything was sold.
     */
    private function useGeneralMenu(): void
    {
        $others = DB::table('products')->whereNotIn('name', array_keys(self::MENU))->pluck('id');
        DB::table('topping_recipes')->whereIn('product_topping_id', DB::table('product_toppings')->whereIn('product_id', $others)->pluck('id'))->delete();
        foreach (['product_toppings', 'product_recipes', 'product_sizes', 'product_option_groups'] as $table) {
            DB::table($table)->whereIn('product_id', $others)->delete();
        }
        DB::table('products')->whereIn('id', $others)->delete();
        foreach (self::MENU as $dish => [$name, $price]) {
            $id = DB::table('products')->where('name', $dish)->value('id') ?? throw new RuntimeException('Thực đơn gốc không còn món '.$dish.'.');
            DB::table('products')->where('id', $id)->update(['name' => $name, 'price' => $price]);
            DB::table('product_sizes')->where('product_id', $id)->where('name', 'M')->update(['price' => $price]);
            DB::table('product_sizes')->where('product_id', $id)->where('name', 'L')->update(['price' => $price + 10000]);
        }
        DB::table('categories')->whereNotIn('id', DB::table('products')->whereNotNull('category_id')->pluck('category_id'))->delete();
    }

    private function tradeOneDay(Carbon $day, int $number): void
    {
        $isLast = $day->isSameDay($this->until);
        $end = $isLast ? $this->until->copy()->subMinutes(75)->min($day->copy()->setTime(21, 0)) : $day->copy()->setTime(21, 0);
        if ($isLast && $this->until->hour < 8) {
            return;
        }
        $this->restock($day, in_array($day->dayOfWeek, [Carbon::MONDAY, Carbon::FRIDAY], true));
        $this->at($day->copy()->setTime(6, 45));
        $this->send($this->staff('thungan'), '/pos/b06/open', ['opening_cash' => 500000, 'confirm_count' => '1']);
        $this->welcomeNewGuests($day, $number);

        $moments = [];
        for ($left = (int) round($this->dice->getInt(11, 15) * ($day->isWeekend() ? 1.35 : 1)); $left > 0; $left--) {
            $moment = $day->copy()->setTime($this->pick(self::BUSY_HOURS), $this->dice->getInt(0, 59));
            if ($moment->lte($end)) {
                $moments[] = $moment;
            }
        }
        sort($moments);
        $tables = $this->freeTables();
        foreach ($moments as $index => $moment) {
            if ($index % 7 === 3) {
                $this->websiteOrder($moment);

                continue;
            }
            $table = $this->chance(78) && $tables !== [] ? array_splice($tables, $this->dice->getInt(0, count($tables) - 1), 1)[0] : null;
            $this->counterOrder($moment, $table, 4);
        }

        if ($day->isThursday() && $day->copy()->setTime(15, 0)->lte($this->until)) {
            $this->paySuppliers($day->copy()->setTime(15, 0));
        }
        $errand = $day->copy()->setTime(21, 10);
        if ($day->day % 2 === 0 && ($errand->lte($this->until))) {
            [$reason, $amount] = self::PETTY_CASH[intdiv($day->day, 2) % count(self::PETTY_CASH)];
            $this->at($errand);
            $this->send($this->staff('thungan'), '/pos/b06/'.$this->openShift()->id.'/movement', ['kind' => 'expense', 'amount' => $amount, 'reason' => $reason, 'category' => 'Chi lặt vặt']);
        }
        if ($day->copy()->setTime(22, 5)->lte($this->until)) {
            $this->closeShift($day->copy()->setTime(22, 5), $day->isTuesday() ? -10000 : 0);
        }
    }

    /**
     * Forty guests in all: eight come with the sample data, the others sign up over the weeks.
     */
    private function welcomeNewGuests(Carbon $day, int $number): void
    {
        $extra = self::GUESTS - 8;
        for ($guest = intdiv(($number - 1) * $extra, $this->days); $guest < intdiv($number * $extra, $this->days); $guest++) {
            $this->at($day->copy()->setTime(7, 0)->addMinutes($guest));
            $code = 209 + $guest;
            $this->send($this->staff('chuquan'), '/crm/e01/customers', ['name' => self::FAMILY_NAMES[$guest % 8].' '.self::GIVEN_NAMES[($guest * 3 + intdiv($guest, 8)) % 8],
                'phone' => '0900 000 '.$code, 'email' => 'khach'.$code.'@quanmau.test']);
        }
    }

    private function restock(Carbon $day, bool $weekly): void
    {
        $lines = [];
        foreach (DB::table('ingredients')->orderBy('id')->get() as $ingredient) {
            $alert = (int) $ingredient->low_stock_milli / 1000;
            $free = ((int) $ingredient->stock_milli - (int) $ingredient->reserved_milli) / 1000;
            if ($free < $alert * ($weekly ? 7 : 1.5)) {
                $pack = max(1, (int) $ingredient->purchase_factor);
                $quantity = (int) ceil(($alert * 7 - $free) / $pack) * $pack;
                $lines[] = ['ingredient_id' => $ingredient->id, 'quantity' => $quantity, 'total_cost' => (int) round($quantity * (float) $ingredient->avg_cost)];
            }
        }
        $suppliers = DB::table('suppliers')->orderBy('id')->pluck('id')->all();
        $milk = DB::table('ingredients')->where('name', 'like', 'Sữa tươi%')->pluck('id')->all();
        // The latest milk is about to expire, so the warning for it can be shown; everything else keeps for months.
        $expiry = fn (int $ingredient): Carbon => in_array($ingredient, $milk, true) && $day->diffInDays($this->until) < 4 ? $this->until->copy()->addDays(3) : $day->copy()->addMonths(6);
        $owner = $this->staff('chuquan');
        foreach (array_chunk($lines, 12) as $index => $part) {
            $this->at($day->copy()->setTime(6, 5 + $index));
            $this->send($owner, '/ops/c06/orders', ['supplier_id' => $suppliers[$index % count($suppliers)], 'due_on' => $day->copy()->addDays(14)->toDateString(), 'expected_on' => $day->toDateString(), 'note' => 'Nhập hàng tuần', 'lines' => $part]);
            $order = (int) DB::table('purchase_orders')->max('id');
            $this->send($owner, "/ops/c06/orders/$order/approve");
            $this->at($day->copy()->setTime(6, 25 + $index));
            $this->send($owner, "/ops/c06/orders/$order/receipts", ['warehouse_id' => DB::table('warehouses')->value('id'), 'post_now' => '1',
                'lines' => DB::table('purchase_order_lines')->where('purchase_order_id', $order)->get()->map(fn (object $line): array => ['purchase_order_line_id' => $line->id, 'accepted_quantity' => $line->quantity_milli / 1000,
                    'lot_code' => 'LO-'.$day->format('dm').'-'.$line->ingredient_id, 'expires_on' => $expiry((int) $line->ingredient_id)->toDateString()])->all()]);
        }
    }

    private function paySuppliers(Carbon $moment): void
    {
        $this->at($moment);
        foreach (DB::table('suppliers')->orderBy('id')->pluck('id') as $supplier) {
            $owed = SupplierDebtPaymentService::balance((int) $supplier);
            if ($owed > 0) {
                $this->send($this->staff('chuquan'), "/mgmt/d10/suppliers/$supplier/payments", ['amount' => $owed, 'method' => 'transfer', 'reference' => 'CK-'.$moment->format('dm').'-'.$supplier]);
            }
        }
    }

    /**
     * One order taken by staff, brought as far as asked: 0 waiting, 1 being made, 2 ready, 3 served, 4 paid.
     */
    private function counterOrder(Carbon $moment, ?int $table, int $until): int
    {
        $this->at($moment);
        $this->send($this->staff('thungan'), $table ? "/staff/tables/$table/order" : '/staff/takeaway', ['items' => $this->someDishes()]);
        $order = (int) DB::table('order_batches')->orderByDesc('id')->value('order_id');
        $this->bring($order, $moment, $until);
        if ($until >= 4) {
            $this->pay($order, $moment->copy()->addMinutes($table ? $this->dice->getInt(25, 70) : 12));
        }

        return $order;
    }

    /**
     * A signed-in guest orders on the website and picks it up: these orders earn points and count as visits.
     */
    private function websiteOrder(Carbon $moment): void
    {
        $this->at($moment);
        $guest = Customer::query()->orderBy('id')->get()->values()->pipe(fn (Collection $all): Customer => $all[$this->dice->getInt(0, $all->count() - 1)]);
        $dish = $this->oneDish();
        $size = $this->sizes->get($dish->id)?->first();
        $quantity = $this->dice->getInt(1, 3);
        $this->send(null, '/dat-mon', ['items' => [['product_id' => $dish->id, 'quantity' => $quantity] + ($size ? ['size_id' => $size->id] : [])], 'name' => $guest->name, 'phone' => $guest->phone,
            'pickup_at' => (Website::pickupSlots(CarbonImmutable::now())[1] ?? null)?->format('Y-m-d H:i'), 'pay_method' => 'cash', 'expected_total' => $quantity * (int) ($size->price ?? $dish->price)], $guest);
        $order = (int) DB::table('orders')->where('source', 'web')->max('id');
        $this->bring($order, $moment, 3);
        $this->pay($order, $moment->copy()->addMinutes(25));
    }

    private function bring(int $order, Carbon $moment, int $until): void
    {
        [$cashier, $barista] = [$this->staff('thungan'), $this->staff('phache')];
        foreach (DB::table('order_batches')->where('order_id', $order)->orderBy('id')->get() as $batch) {
            if ($batch->status === 'pending') {
                $this->send($cashier, "/staff/batches/$batch->id/confirm");
            }
            foreach ([1 => ['preparing', $this->dice->getInt(1, 3)], 2 => ['ready', $this->dice->getInt(5, 9)]] as $step => [$status, $minutes]) {
                if ($until >= $step) {
                    $this->at($moment->copy()->addMinutes($minutes));
                    $this->send($barista, "/staff/batches/$batch->id/advance", ['status' => $status]);
                }
            }
            if ($until >= 3) {
                $this->at($moment->copy()->addMinutes(10));
                foreach (DB::table('order_items')->where('order_batch_id', $batch->id)->where('status', 'ready')->pluck('id') as $item) {
                    $this->send($cashier, "/staff/items/$item/status", ['status' => 'served']);
                }
            }
        }
    }

    private function pay(int $order, Carbon $moment): void
    {
        $this->at($moment);
        $cashier = $this->staff('thungan');
        if ($this->chance(7)) {
            $this->send($cashier, "/staff/orders/$order/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Khách quen']);
        }
        $due = (int) OrderLedger::summary(DB::table('orders')->find($order))['outstanding'];
        if ($due > 0) {
            $this->send($cashier, "/staff/orders/$order/pay", ['method' => $this->chance(45) ? 'cash' : 'transfer', 'amount' => $due, 'transfer_verified' => '1']);
        }
    }

    private function openShift(): object
    {
        return DB::table('cash_shifts')->whereNull('closed_at')->orderByDesc('id')->first() ?? throw new RuntimeException('Không có ca két đang mở.');
    }

    private function closeShift(Carbon $moment, int $difference): void
    {
        $shift = $this->openShift();
        $sum = fn (string $table, array $where): int => (int) DB::table($table)->where(['cash_shift_id' => $shift->id] + $where)->sum('amount');
        $expected = (int) $shift->opening_cash + $sum('payments', ['method' => 'cash', 'status' => 'succeeded']) - $sum('refunds', ['method' => 'cash']) + $sum('cash_movements', ['type' => 'in']) - $sum('cash_movements', ['type' => 'out']);
        $this->at($moment);
        $this->send($this->staff('thungan'), "/pos/b06/$shift->id/close", ['counted_cash' => $expected + $difference, 'close_note' => $difference === 0 ? 'Đủ tiền' : 'Trả nhầm tiền lẻ cho khách']);
        $this->send($this->staff('chuquan'), "/pos/b06/$shift->id/review", ['decision' => 'approve', 'note' => $difference === 0 ? 'Đã kiểm tra' : 'Đã nhắc nhở']);
    }

    /**
     * Rosters, check-ins and check-outs of the five staff, then this month's payroll as a draft for the owner to look at.
     */
    private function workingHours(Carbon $first): void
    {
        $owner = $this->staff('chuquan');
        $shifts = DB::table('work_shifts')->get()->keyBy('code');
        $number = 0;
        foreach (self::STAFF as $account => [, , , $code, $hourly]) {
            if ($code === null) {
                continue;
            }
            $number++;
            $person = $this->staff($account);
            $shift = $shifts[$code];
            for ($day = $first->copy(); $day->lte($this->until); $day->addDay()) {
                if (($day->dayOfYear + $number) % 7 === 0) {
                    continue;
                }
                if (! DB::table('work_schedules')->where('user_id', $person->id)->where('work_date', $day->toDateString())->exists()) {
                    $this->at($day->copy()->subDay()->setTime(18, 0));
                    $this->send($owner, '/mgmt/d06/schedules', ['user_id' => $person->id, 'work_shift_id' => $shift->id, 'work_date' => $day->toDateString(), 'status' => 'scheduled']);
                }
                $planned = $shifts->firstWhere('id', DB::table('work_schedules')->where('user_id', $person->id)->where('work_date', $day->toDateString())->value('work_shift_id'));
                $in = $day->copy()->setTimeFromTimeString($planned->start_time)->addMinutes($this->chance(8) ? $this->dice->getInt(12, 19) : $this->dice->getInt(-9, 3));
                $out = $day->copy()->setTimeFromTimeString($planned->end_time)->addMinutes($this->dice->getInt(1, 9));
                if ($in->lte($this->until)) {
                    $this->at($in);
                    $this->send($person, '/mgmt/d06/attendance/check-in');
                }
                if ($out->lte($this->until)) {
                    $this->at($out);
                    $this->send($person, '/mgmt/d06/attendance/check-out');
                }
            }
            $this->at($this->until->copy());
            $this->send($owner, '/mgmt/d07/rules/rates', ['user_id' => $person->id, 'pay_basis' => 'hourly', 'hourly_rate' => $hourly, 'effective_date' => $first->copy()->startOfMonth()->toDateString()]);
        }
        $this->send($owner, '/mgmt/d07/runs', ['period' => $this->until->format('Y-m'), 'note' => 'Bảng lương mẫu']);
    }

    /**
     * What a visitor sees at once: orders on the go during opening hours, and offers, bookings and posts dated around today.
     */
    private function whatIsGoingOnNow(): void
    {
        if ($this->until->hour >= 8 && $this->until->hour < 21) {
            foreach ([[35, 3], [14, 0], [9, 1], [6, 2]] as [$minutes, $step]) {
                $this->counterOrder($this->until->copy()->subMinutes($minutes), $this->pick($this->freeTables()), $step);
            }
        }
        $this->at($this->until->copy());
        DB::table('purchase_order_lines')->whereIn('purchase_order_id', DB::table('purchase_orders')->where('code', 'like', 'PO-MAU-%')->pluck('id'))->delete();
        DB::table('combo_items')->whereIn('combo_id', DB::table('combo_deals')->where('code', 'like', 'CB-MAU-%')->pluck('id'))->delete();
        foreach (['purchase_orders' => 'PO-MAU-%', 'combo_deals' => 'CB-MAU-%', 'reservations' => 'DB-MAU%', 'promotions' => 'KM-%'] as $table => $codes) {
            DB::table($table)->where('code', 'like', $codes)->delete();
        }
        DB::table('marketing_vouchers')->whereIn('code', ['CHAOBAN10', 'SINHNHAT20K', 'CUOITUAN15'])->delete();
        DB::table('business_debts')->where('document_ref', 'like', 'CN-MAU-%')->delete();
        DB::table('reviews')->where('author_name', 'like', '% (mẫu)')->delete();
        DB::table('site_posts')->delete();
        $this->seed('SampleBusinessSeeder');
        DB::table('employees')->whereNull('user_id')->delete();
        foreach ([['feedback', 'Chị Hà', '0900000207', 'Quán pha cà phê dừa rất ngon, mong quán mở thêm chỗ ngồi ngoài trời.'], ['contact', 'Anh Phúc', '0900000208', 'Mình muốn đặt nước cho buổi họp 20 người sáng thứ Hai, quán báo giá giúp nhé.']] as [$kind, $name, $phone, $message]) {
            $this->send(null, '/lien-he', ['kind' => $kind, 'name' => $name, 'phone' => $phone, 'message' => $message]);
        }
    }

    /**
     * Sends what a page would send and stops the build when the shop refuses it.
     *
     * @param  array<string, mixed>  $data
     */
    private function send(?User $who, string $path, array $data = [], ?Customer $guest = null): void
    {
        $this->session->forget('errors');
        $request = Request::create($path, 'POST', $data + ['idempotency_key' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()]);
        $request->setLaravelSession($this->session);
        $this->app['auth']->forgetGuards();
        if ($who !== null) {
            Auth::guard('web')->setUser($who);
            Auth::shouldUse('web');
        } elseif ($guest !== null) {
            Auth::guard('customer')->setUser($guest);
        }
        $response = $this->http->handle($request);
        $errors = $this->session->get('errors');
        if ($response->getStatusCode() >= 400 || $errors) {
            throw new RuntimeException(now()->format('d/m H:i').' '.$path.' -> '.$response->getStatusCode().' '
                .($errors ? json_encode($errors->all(), JSON_UNESCAPED_UNICODE) : ($response->exception?->getMessage() ?? '')));
        }
    }

    private function at(Carbon $moment): void
    {
        Carbon::setTestNow($moment);
    }

    private function staff(string $account): User
    {
        return User::query()->where('email', self::address($account))->sole();
    }

    private static function address(string $account): string
    {
        return $account.'@'.CleanDemo::EMAIL_DOMAINS[0];
    }

    private function seed(string ...$seeders): void
    {
        foreach ($seeders as $seeder) {
            if (Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]) !== 0) {
                throw new RuntimeException('Không gieo được '.$seeder.'.');
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function freeTables(): array
    {
        return DB::table('cafe_tables as t')->whereNull('t.deleted_at')->where('t.active', true)
            ->whereNotExists(fn ($query) => $query->from('table_sessions as s')->whereColumn('s.cafe_table_id', 't.id')->whereNull('s.closed_at'))
            ->orderBy('t.id')->pluck('t.id')->all();
    }

    private function oneDish(): object
    {
        return ($this->chance(65) ? $this->dishes->firstWhere('name', $this->pick(self::BEST_SELLERS)) : null) ?? $this->dishes[$this->dice->getInt(0, $this->dishes->count() - 1)];
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function someDishes(): array
    {
        $lines = [];
        for ($left = $this->dice->getInt(1, 3); $left > 0; $left--) {
            $dish = $this->oneDish();
            $sizes = $this->sizes->get($dish->id);
            $lines[$dish->id] ??= ['product_id' => $dish->id, 'quantity' => $this->chance(72) ? 1 : 2] + ($sizes ? ['size_id' => $sizes[$this->dice->getInt(0, $sizes->count() - 1)]->id] : []);
        }

        return array_values($lines);
    }

    private function chance(int $percent): bool
    {
        return $this->dice->getInt(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param  array<int, T>  $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->dice->getInt(0, count($values) - 1)];
    }
}
