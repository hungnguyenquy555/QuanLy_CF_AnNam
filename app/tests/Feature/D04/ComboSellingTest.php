<?php

namespace Tests\Feature\D04;

use App\Models\User;
use App\Support\ComboLines;
use App\Support\OrderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Selling combos at the counter, on the table QR and on the website (SRS D04.06, D04.09, D04.10, D04.12, A03.19).
 */
class ComboSellingTest extends TestCase
{
    use RefreshDatabase;

    private int $milkCoffeeId;

    private int $mediumId;

    private int $peachTeaId;

    private int $beansId;

    private int $comboId;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->milkCoffeeId = $this->addProduct('Bạc xỉu', 25000);
        $this->mediumId = $this->addSize($this->milkCoffeeId, 'M', 25000, 1);
        $this->addSize($this->milkCoffeeId, 'L', 35000, 2);
        $this->peachTeaId = $this->addProduct('Trà đào', 40000);
        $this->beansId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt', 'unit' => 'g', 'stock_milli' => 1000000, 'reserved_milli' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $this->milkCoffeeId, 'product_size_id' => $this->mediumId, 'ingredient_id' => $this->beansId,
            'quantity_milli' => 20000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->comboId = $this->addCombo('Combo đôi', 60000, [$this->milkCoffeeId => 1, $this->peachTeaId => 1]);
        $this->cashier = $this->staff('cashier');
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    private function addProduct(string $name, int $price): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name, 'category' => 'Đồ uống', 'price' => $price, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function addSize(int $productId, string $name, int $price, int $order): int
    {
        return (int) DB::table('product_sizes')->insertGetId([
            'product_id' => $productId, 'name' => $name, 'price' => $price, 'available' => true, 'sort_order' => $order, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int>  $dishes  product id => quantity
     * @param  list<array<string, mixed>>  $groups
     * @param  list<string>|null  $channels
     */
    private function addCombo(string $name, int $price, array $dishes, array $groups = [], ?array $channels = null): int
    {
        return (int) $this->actingAs($this->staff('owner'))->postJson('/mgmt/d04', [
            'name' => $name, 'price' => $price, 'active' => true, 'choice_groups' => $groups,
            'items' => collect($dishes)->map(fn (int $quantity, int $id) => ['product_id' => $id, 'quantity' => $quantity])->values()->all(),
        ] + ($channels ? ['channels' => $channels] : []))->assertCreated()->json('data.id');
    }

    private function table(): object
    {
        $id = DB::table('cafe_tables')->insertGetId([
            'name' => 'Bàn 01', 'live_name' => 'Bàn 01', 'active' => true, 'qr_token' => Str::random(32), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('cafe_tables')->find($id);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function cart(array $values = []): array
    {
        return ['request_key' => (string) Str::uuid(), 'items' => [$values + ['combo_id' => $this->comboId, 'quantity' => 1]]];
    }

    /**
     * @return Collection<int, object>
     */
    private function lines(): Collection
    {
        return DB::table('order_items')->orderBy('id')->get();
    }

    private function reserved(): int
    {
        return (int) DB::table('ingredients')->where('id', $this->beansId)->value('reserved_milli');
    }

    public function test_the_counter_sells_a_combo_as_one_line_per_dish_that_adds_up_to_its_price(): void
    {
        $this->actingAs($this->cashier)->post('/staff/takeaway', $this->cart(['quantity' => 2, 'note' => 'ít đá']))->assertSessionHasNoErrors();

        [$coffee, $tea] = $this->lines()->all();
        $this->assertSame([$this->milkCoffeeId, $this->mediumId, 2, 23000, 46000], [$coffee->product_id, $coffee->product_size_id, $coffee->quantity, $coffee->unit_price, $coffee->line_total]);
        $this->assertSame([$this->peachTeaId, null, 2, 37000, 74000], [$tea->product_id, $tea->product_size_id, $tea->quantity, $tea->unit_price, $tea->line_total]);
        $this->assertSame(['ít đá', 'ít đá'], [$coffee->note, $tea->note]);
        $this->assertSame(ComboLines::of($coffee->options_snapshot), ComboLines::of($tea->options_snapshot));

        $order = DB::table('orders')->first();
        $this->assertSame(120000, OrderLedger::summary($order)['outstanding']);
        $this->assertSame(40000, $this->reserved(), 'The default size M is what the bar makes and what the stock holds back.');
        $this->get(route('staff.orders.show', $order->id))->assertOk()->assertSee('Combo đôi');
        $this->get(route('staff.print-ticket', DB::table('order_batches')->value('id')))->assertOk()->assertSee('Bạc xỉu')->assertSee('Combo đôi');

        // One dish can be cancelled on its own: the guest pays the share of the other dish only.
        $this->post(route('staff.items.cancel', $tea->id), ['reason' => 'Khách đổi ý'])->assertSessionHasNoErrors();
        $this->assertSame(46000, OrderLedger::summary($order)['outstanding']);
    }

    public function test_a_combo_price_is_split_to_the_last_dong_whatever_the_quantities(): void
    {
        $small = $this->addProduct('Bánh quy', 7000);
        foreach ([[99999, 1], [100001, 3], [50000, 2], [777, 1], [31000, 7]] as [$price, $quantity]) {
            foreach ([[$small => 3], [$small => 3, $this->peachTeaId => 2], [$this->milkCoffeeId => 1, $this->peachTeaId => 1, $small => 5]] as $dishes) {
                $rows = ComboLines::expand(['combo_id' => $this->addCombo('Combo '.Str::random(6), $price, $dishes), 'quantity' => $quantity], ComboLines::TABLE, false);
                $this->assertSame($price * $quantity, array_sum(array_column($rows, 'line_total')));
                foreach ($rows as $row) {
                    $this->assertSame($row['unit_price'] * $row['quantity'], $row['line_total']);
                }
                $this->assertSame(array_sum($dishes) * $quantity, array_sum(array_column($rows, 'quantity')));
            }
        }
    }

    public function test_a_guest_orders_a_combo_at_the_table_and_the_counter_confirms_it(): void
    {
        $table = $this->table();
        $url = '/qr/'.$table->qr_token.'/order';
        $cart = $this->cart(['quantity' => 2, 'note' => 'không đường']);
        $receipt = $this->post($url, $cart)->assertSessionHasNoErrors()->headers->get('Location');
        $this->get($receipt)->assertOk()->assertSee('Combo đôi');
        // Sent twice: same receipt. Another cart under the same key is refused.
        $this->post($url, $cart)->assertRedirect($receipt);
        $this->post($url, ['items' => [['quantity' => 3] + $cart['items'][0]]] + $cart)->assertSessionHasErrors('action');
        $this->assertCount(2, $this->lines());
        $this->assertSame(0, $this->reserved());

        $batchId = (int) DB::table('order_batches')->value('id');
        // The shop changed the combo before accepting the order: the guest has to choose again.
        DB::table('combo_deals')->where('id', $this->comboId)->update(['version' => 2]);
        $this->actingAs($this->cashier)->post("/staff/batches/{$batchId}/confirm")->assertSessionHasErrors('action');
        DB::table('combo_deals')->where('id', $this->comboId)->update(['version' => 1]);
        $this->post("/staff/batches/{$batchId}/confirm")->assertSessionHasNoErrors();
        $this->assertSame(40000, $this->reserved());
        $this->assertSame(120000, OrderLedger::summary(DB::table('orders')->first())['outstanding']);
    }

    public function test_a_guest_orders_a_combo_on_the_website(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00'));
        $check = $this->postJson(route('site.cart.check'), ['items' => [['combo_id' => $this->comboId, 'quantity' => 2]]])->assertOk();
        $this->assertSame([true, 60000, 120000, 120000], [$check->json('lines.0.ok'), $check->json('lines.0.unit_price'), $check->json('lines.0.line_total'), $check->json('total')]);

        $order = $this->cart(['quantity' => 2]) + [
            'name' => 'Khách thử', 'phone' => '0900000001', 'pickup_at' => '2026-12-29 11:00', 'pay_method' => 'cash', 'expected_total' => 120000,
        ];
        $page = $this->post('/dat-mon', $order)->assertSessionHasNoErrors()->headers->get('Location');
        $this->assertSame($page, $this->post('/dat-mon', $order)->headers->get('Location'));
        $this->assertSame(1, DB::table('orders')->count());
        $this->get($page)->assertOk()->assertSee('Combo đôi')->assertSee('120.000 ₫');

        // The guest hears that the combo has run out, without the shop's stock figures.
        DB::table('ingredients')->where('id', $this->beansId)->update(['stock_milli' => 1000]);
        $sold = $this->postJson(route('site.cart.check'), ['items' => [['combo_id' => $this->comboId, 'quantity' => 1]]])->assertOk();
        $this->assertFalse($sold->json('lines.0.ok'));
        $this->assertSame('Combo “Combo đôi” đang tạm hết nguyên liệu. Hãy chọn món khác nhé.', $sold->json('lines.0.error'));
    }

    public function test_a_combo_is_offered_and_sold_only_in_its_kinds_of_order(): void
    {
        $webOnly = $this->addCombo('Combo web', 50000, [$this->peachTeaId => 1], channels: ['web']);
        $tableOnly = $this->addCombo('Combo tại bàn', 50000, [$this->peachTeaId => 1], channels: ['dine_in']);
        $names = fn (string $place): array => ComboLines::catalog($place)->pluck('name')->all();

        $this->assertSame(['Combo web', 'Combo đôi'], $names(ComboLines::WEB));
        $this->assertSame(['Combo tại bàn', 'Combo đôi'], $names(ComboLines::QR));
        $this->assertSame(['Combo tại bàn', 'Combo đôi'], $names(ComboLines::TABLE));
        $this->assertSame(['Combo đôi'], $names(ComboLines::TAKEAWAY));

        $this->actingAs($this->cashier);
        $this->post('/staff/takeaway', $this->cart(['combo_id' => $webOnly]))->assertSessionHasErrors('action');
        $this->post('/staff/takeaway', $this->cart(['combo_id' => $tableOnly]))->assertSessionHasErrors('action');
        $this->post('/staff/tables/'.$this->table()->id.'/order', $this->cart(['combo_id' => $tableOnly]))->assertSessionHasNoErrors();
        $this->assertSame(50000, (int) DB::table('order_items')->value('line_total'));

        // Not enough coffee for the size the combo is made in: the combo is not offered at all.
        DB::table('ingredients')->where('id', $this->beansId)->update(['stock_milli' => 1000]);
        $this->assertSame([], $names(ComboLines::TAKEAWAY));
        $this->post('/staff/takeaway', $this->cart())->assertSessionHasErrors('action');
    }

    public function test_the_guest_picks_dishes_within_the_limits_of_each_group(): void
    {
        $plain = $this->addProduct('Bánh mì', 20000);
        $cake = $this->addProduct('Bánh kem', 30000);
        $combo = $this->addCombo('Combo sáng', 50000, [$this->peachTeaId => 1], [[
            'code' => 'BANH', 'name' => 'Bánh ăn kèm', 'min_select' => 1, 'max_select' => 2,
            'options' => [['product_id' => $plain], ['product_id' => $cake, 'extra_price' => 5000]],
        ]]);
        $offer = ComboLines::catalog(ComboLines::TAKEAWAY)->firstWhere('id', $combo);
        $this->assertSame([['code' => 'BANH', 'name' => 'Bánh ăn kèm', 'min' => 1, 'max' => 2, 'options' => [
            ['key' => "BANH|{$plain}|", 'name' => 'Bánh mì', 'extra' => 0], ['key' => "BANH|{$cake}|", 'name' => 'Bánh kem', 'extra' => 5000],
        ]]], $offer['groups']);

        $this->actingAs($this->cashier);
        $send = fn (array $choices) => $this->post('/staff/takeaway', $this->cart(['combo_id' => $combo, 'combo_choices' => $choices]));
        $send([])->assertSessionHasErrors('action');
        $send(["BANH|{$plain}|", "BANH|{$plain}|", "BANH|{$cake}|"])->assertSessionHasErrors('action');
        $send(["BANH|{$this->milkCoffeeId}|"])->assertSessionHasErrors('action');
        $send(['không đúng'])->assertSessionHasErrors('items.0.combo_choices.0');
        $this->assertCount(0, $this->lines());

        $send(["BANH|{$cake}|", "BANH|{$plain}|"])->assertSessionHasNoErrors();
        $this->assertSame(55000, (int) $this->lines()->sum('line_total'), 'The cake costs 5.000 more.');
        $this->assertEqualsCanonicalizing([$this->peachTeaId, $plain, $cake], $this->lines()->pluck('product_id')->all());
    }

    public function test_the_pos_screen_prices_keeps_and_sends_a_combo_as_one_line(): void
    {
        $this->actingAs($this->cashier)->get('/pos/b01')->assertOk()->assertSee('id="pos-combos"', false)->assertViewHas('combos', fn (array $combos) => array_column($combos, 'name') === ['Combo đôi']);
        $this->getJson('/pos/b01/products?channel=takeaway')->assertOk()->assertJsonPath('combos.0.name', 'Combo đôi');
        $lines = [['combo_id' => $this->comboId, 'quantity' => 1], ['product_id' => $this->peachTeaId, 'quantity' => 1], ['combo_id' => $this->comboId, 'quantity' => 1]];
        $priced = $this->postJson('/pos/b01/price', ['channel' => 'takeaway', 'lines' => $lines])->assertOk()->assertJsonPath('subtotal', 160000)->json('lines');
        $this->assertCount(2, $priced);
        $this->assertSame(['Combo đôi', 2, 60000, 120000], [$priced[0]['name'], $priced[0]['quantity'], $priced[0]['unit_price'], $priced[0]['line_total']]);
        $this->assertSame(['Bạc xỉu (M)', 'Trà đào'], array_column($priced[0]['options'], 'value'));

        $key = (string) Str::uuid();
        $this->postJson('/pos/b01/drafts', ['cart_key' => 'takeaway', 'request_key' => $key, 'lines' => array_column($priced, 'input')])->assertOk();
        $draft = $this->getJson('/pos/b01/drafts/takeaway')->assertOk()->json('draft.lines');
        $this->assertSame([[$this->comboId, 2], [$this->peachTeaId, 1]], [[$draft[0]['combo_id'], $draft[0]['quantity']], [$draft[1]['product_id'], $draft[1]['quantity']]]);
        // The full order screen keeps its draft in the same place.
        $this->postJson(route('staff.pos.draft'), ['cart_key' => 'takeaway', 'request_key' => $key, 'lines' => [
            ['comboId' => $this->comboId, 'choices' => [], 'quantity' => 2, 'toppingIds' => [], 'options' => []],
        ]])->assertOk();

        $send = ['request_key' => $key, 'channel' => 'takeaway', 'lines' => $draft];
        $sent = $this->postJson('/pos/b01/send', $send)->assertCreated()->assertJsonPath('subtotal', 160000);
        $this->postJson('/pos/b01/send', $send)->assertSuccessful()->assertJsonPath('order_id', $sent->json('order_id'));
        $this->assertCount(3, $this->lines());
        $this->assertSame(40000, $this->reserved());

        // A dish outside its sale hours takes the combo off the screen and is refused when sent.
        DB::table('products')->where('id', $this->peachTeaId)->update(['season_end' => now()->subDay()->toDateString()]);
        $this->getJson('/pos/b01/products?channel=takeaway')->assertOk()->assertJsonPath('combos', []);
        $this->postJson('/pos/b01/price', ['channel' => 'takeaway', 'lines' => [['combo_id' => $this->comboId, 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_every_ordering_screen_offers_the_combo(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00'));
        $table = $this->table();
        $this->get(route('qr.menu', $table->qr_token))->assertOk()->assertSee('data-combo-id="'.$this->comboId.'"', false)->assertSee('Bạc xỉu (M) + Trà đào');
        $this->get(route('qr.cart', $table->qr_token))->assertOk()->assertViewHas('combos', fn (Collection $combos) => $combos->pluck('name')->all() === ['Combo đôi']);
        $this->get(route('site.menu'))->assertOk()->assertSee('data-combo="'.$this->comboId.'"', false)->assertSee('Rẻ hơn 5.000 ₫');
        $this->get(route('site.menu', ['danh-muc' => 'combo-uu-dai']))->assertOk()->assertViewHas('selected', 'combo-uu-dai');
        $this->actingAs($this->cashier);
        foreach (['/staff/takeaway/new', '/staff/tables/'.$table->id.'/order'] as $page) {
            $this->get($page)->assertOk()->assertSee('data-add-combo="'.$this->comboId.'"', false)->assertSee('Combo đôi');
        }

        // Once the coffee runs out the combo leaves every screen.
        DB::table('ingredients')->where('id', $this->beansId)->update(['stock_milli' => 1000]);
        $this->get('/staff/takeaway/new')->assertOk()->assertDontSee('data-add-combo="', false);
        $this->get(route('qr.menu', $table->qr_token))->assertOk()->assertDontSee('data-combo-id="', false);
        $this->get(route('site.menu'))->assertOk()->assertDontSee('data-combo="', false);
    }

    public function test_a_cart_with_dishes_and_combos_keeps_the_order_it_was_made_in(): void
    {
        $lines = [
            ['comboId' => $this->comboId, 'choices' => [], 'quantity' => 1, 'toppingIds' => [], 'options' => []],
            ['productId' => $this->peachTeaId, 'sizeId' => null, 'quantity' => 1, 'toppingIds' => [], 'options' => []],
        ];
        $this->actingAs($this->cashier)->postJson(route('staff.pos.draft'), ['cart_key' => 'takeaway', 'request_key' => (string) Str::uuid(), 'lines' => $lines])->assertOk();
        $this->assertStringStartsWith('[{"', (string) DB::table('pos_drafts')->value('lines'));
        $this->assertSame($this->comboId, json_decode((string) DB::table('pos_drafts')->value('lines'), true)[0]['comboId']);

        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [
            ['combo_id' => $this->comboId, 'quantity' => 1], ['product_id' => $this->peachTeaId, 'quantity' => 1],
        ]])->assertSessionHasNoErrors();
        $this->assertSame([23000, 37000, 40000], $this->lines()->pluck('line_total')->map(fn ($total) => (int) $total)->all());
    }

    public function test_ordering_again_on_the_website_puts_the_combo_back(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00'));
        $page = $this->post('/dat-mon', $this->cart(['quantity' => 2]) + [
            'name' => 'Khách thử', 'phone' => '0900000001', 'pickup_at' => '2026-12-29 11:00', 'pay_method' => 'cash', 'expected_total' => 120000,
        ])->headers->get('Location');
        DB::table('order_batches')->update(['status' => 'confirmed']);
        DB::table('order_items')->update(['status' => 'served']);
        DB::table('orders')->update(['status' => 'completed']);
        $html = $this->get($page)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-reorder="([^"]*)"/', $html, $found));
        $again = json_decode(html_entity_decode($found[1]), true);
        $this->assertSame([[$this->comboId, [], 'Combo đôi', 2, 60000, ['Bạc xỉu (M)', 'Trà đào']]], array_map(
            fn (array $line) => [$line['combo_id'], $line['combo_choices'], $line['name'], $line['quantity'], $line['unit_price'], $line['option_names']], $again));
    }

    /**
     * A dish taken off the menu for good is refused even while its "còn bán" box is still ticked, as in catalog().
     */
    public function test_a_dish_taken_off_the_menu_no_longer_counts_as_on_sale(): void
    {
        $combo = ['combo_id' => $this->comboId, 'version' => (int) DB::table('combo_deals')->where('id', $this->comboId)->value('version')];
        $tea = (object) ['product_id' => $this->peachTeaId, 'product_size_id' => null];
        $coffee = (object) ['product_id' => $this->milkCoffeeId, 'product_size_id' => $this->mediumId];
        $this->assertTrue(ComboLines::stillOnSale($combo, $tea));
        $this->assertTrue(ComboLines::stillOnSale($combo, $coffee));

        DB::table('products')->where('id', $this->peachTeaId)->update(['discontinued_at' => now()]);

        $this->assertSame(1, (int) DB::table('products')->where('id', $this->peachTeaId)->value('available'));
        $this->assertFalse(ComboLines::stillOnSale($combo, $tea));
        $this->assertTrue(ComboLines::stillOnSale($combo, $coffee));
        $this->assertCount(0, ComboLines::catalog(ComboLines::TABLE));
    }

    public function test_sold_combos_are_counted_and_cannot_be_deleted(): void
    {
        $this->actingAs($this->cashier)->post('/staff/takeaway', $this->cart(['quantity' => 3]))->assertSessionHasNoErrors();
        $this->post('/staff/takeaway', $this->cart(['quantity' => 1]))->assertSessionHasNoErrors();

        $owner = $this->staff('owner');
        $stats = $this->actingAs($owner)->getJson('/mgmt/d04/stats')->assertOk()->json('data') ?? $this->getJson('/mgmt/d04/stats')->json();
        $this->assertSame([4, 2, 240000], [$stats['rows'][0]['packages_sold'], $stats['rows'][0]['orders_count'], $stats['rows'][0]['allocated_revenue']]);
        $this->deleteJson('/mgmt/d04/'.$this->comboId)->assertStatus(409);
        $this->assertTrue(DB::table('combo_deals')->where('id', $this->comboId)->exists());
    }
}
