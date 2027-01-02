<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Notifications\CustomerResetPassword;
use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Customer website (SRS part A): public pages, cart, online pickup orders, bookings, customer accounts,
 * reviews, contact messages and the owner's website screens.
 */
class WebsiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_contact_shows_configured_social_links_and_rejects_unsafe_urls(): void
    {
        ShopSettings::save([
            'shop_phone' => '0901234567',
            'social_facebook' => 'https://www.facebook.com/example',
            'social_zalo' => 'https://zalo.me/0901234567',
        ]);
        $this->get('/')->assertOk()->assertSee('s-quick-btn facebook', false)
            ->assertSee('s-quick-btn zalo', false)->assertSee('Gọi quán')
            ->assertSee('Tin Nhắn SMS')->assertSee('sms:0901234567', false)->assertSee('Liên hệ Zalo')
            ->assertSee('https://www.facebook.com/example', false)
            ->assertSee('https://zalo.me/0901234567', false);
        ShopSettings::save(['social_facebook' => 'javascript:alert(1)', 'social_zalo' => '']);
        $this->get('/')->assertOk()->assertDontSee('s-quick-btn facebook', false)
            ->assertDontSee('s-quick-btn zalo', false);
    }

    /**
     * A real menu: a featured plain drink, a drink with sizes and a topping, a sold-out drink and a sample drink.
     *
     * @return array{plain: int, sized: int, small: int, large: int, topping: int, soldOut: int, demo: int}
     */
    private function menu(): array
    {
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Cà phê', 'icon' => '☕', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $product = fn (array $values): int => DB::table('products')->insertGetId($values + [
            'category' => 'Cà phê', 'category_id' => $categoryId, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $plain = $product(['name' => 'Cà phê đen', 'price' => 25000, 'is_featured' => true, 'description' => 'Pha phin truyền thống']);
        $sized = $product(['name' => 'Bạc xỉu', 'price' => 30000, 'ingredients' => 'Cà phê, sữa đặc, sữa tươi', 'allergens' => 'Sữa bò']);
        $soldOut = $product(['name' => 'Cà phê muối', 'price' => 35000, 'available' => false]);
        $demo = $product(['name' => 'Món mẫu thử', 'price' => 10000, 'is_demo' => true]);
        $size = fn (string $name, int $price, int $order): int => DB::table('product_sizes')->insertGetId([
            'product_id' => $sized, 'name' => $name, 'price' => $price, 'available' => true, 'sort_order' => $order, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $small = $size('Nhỏ', 30000, 1);
        $large = $size('Lớn', 39000, 2);
        $topping = DB::table('product_toppings')->insertGetId(['product_id' => $sized, 'name' => 'Trân châu', 'price' => 5000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);

        return compact('plain', 'sized', 'small', 'large', 'topping', 'soldOut', 'demo');
    }

    /**
     * Online pickup order form data, picked up at 10:30 on 5 Dec 2026.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderPayload(array $items, int $expectedTotal, array $overrides = []): array
    {
        return $overrides + [
            'request_key' => (string) Str::uuid(), 'items' => $items, 'name' => 'Lan', 'phone' => '0901 234 567',
            'pickup_at' => '2026-12-05 10:30', 'pay_method' => 'cash', 'expected_total' => $expectedTotal, 'website' => '',
        ];
    }

    /**
     * Required fields of the owner's website content form.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function contentPayload(array $overrides = []): array
    {
        return $overrides + [
            'open_time' => '07:00', 'close_time' => '22:00', 'best_seller_days' => '30', 'online_order_enabled' => '1',
            'pickup_lead_minutes' => '15', 'booking_enabled' => '1', 'booking_capacity' => '20', 'booking_duration_minutes' => '90',
            'booking_days_ahead' => '14',
        ];
    }

    public function test_home_page_shows_published_content_and_only_the_real_menu(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        ShopSettings::save(['banner_title' => 'Cà phê phin giữa lòng phố', 'about_story' => 'Quán nhỏ của gia đình từ năm 1998.']);
        $post = fn (string $type, string $title, ?CarbonImmutable $publishedAt, ?string $expiresOn = null) => DB::table('site_posts')->insert([
            'type' => $type, 'title' => $title, 'slug' => Str::slug($title), 'published_at' => $publishedAt, 'expires_on' => $expiresOn,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $post('promo', 'Giảm 10% buổi sáng', CarbonImmutable::now()->subDay());
        $post('news', 'Bản nháp chưa đăng', null);
        $post('promo', 'Ưu đãi đã hết hạn', CarbonImmutable::now()->subDays(10), '2026-12-01');

        $this->get('/')->assertOk()
            ->assertSee('Cà phê phin giữa lòng phố')
            ->assertSee('Quán nhỏ của gia đình từ năm 1998.')
            ->assertSee('Cà phê đen')
            ->assertSee('Giảm 10% buổi sáng')
            ->assertSee('Đang mở cửa')
            ->assertDontSee('Bản nháp chưa đăng')
            ->assertDontSee('Ưu đãi đã hết hạn')
            ->assertDontSee('Món mẫu thử')
            ->assertDontSee('Bán chạy');
        $this->get('/menu')->assertOk()->assertDontSee('Bán chạy');

        // Best sellers come only from finished real orders, never from made-up figures.
        $orderId = DB::table('orders')->insertGetId([
            'channel' => 'takeaway', 'pickup_date' => '2026-12-05', 'pickup_number' => 1, 'status' => 'completed',
            'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(48), 'status' => 'confirmed',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId, 'product_id' => $menu['sized'], 'name_snapshot' => 'Bạc xỉu', 'unit_price' => 30000,
            'quantity' => 3, 'line_total' => 90000, 'status' => 'served', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/menu')->assertOk()->assertSee('Bán chạy')->assertSee('Đã bán 3');
        $this->get('/menu?q=bac+xiu')->assertOk()->assertDontSee('Bán chạy');
        $this->get('/')->assertOk()->assertDontSee('Bán chạy');

        $this->travelTo(CarbonImmutable::parse('2026-12-05 23:00'));
        $this->get('/')->assertOk()->assertSee('Đang đóng cửa');
    }

    public function test_about_menu_and_product_pages_show_details_sizes_and_sold_out_dishes(): void
    {
        $menu = $this->menu();
        $this->get('/gioi-thieu')->assertOk()->assertSee('Quán đang cập nhật phần giới thiệu.');
        ShopSettings::save(['about_history' => 'Mở cửa từ năm 1998 trong một con hẻm nhỏ.', 'shop_address' => '12 Lý Thường Kiệt']);
        $this->get('/gioi-thieu')->assertOk()->assertSee('Mở cửa từ năm 1998 trong một con hẻm nhỏ.')->assertSee('12 Lý Thường Kiệt');

        $this->get('/menu')->assertOk()
            ->assertSee('Cà phê đen')->assertSee('Bạc xỉu')->assertSee('Cà phê muối')->assertSee('Tạm hết')
            ->assertDontSee('Món mẫu thử');
        $this->get('/menu/'.$menu['sized'])->assertOk()
            ->assertSee('Cà phê, sữa đặc, sữa tươi')->assertSee('Sữa bò')
            ->assertSee('Nhỏ')->assertSee('39.000 ₫')->assertSee('Trân châu')
            ->assertSee('Thêm vào giỏ');
        $this->get('/menu/'.$menu['soldOut'])->assertOk()->assertSee('Món này đang tạm hết')->assertDontSee('Thêm vào giỏ');
        $this->get('/menu/'.$menu['demo'])->assertNotFound();
        $this->get('/menu/999')->assertNotFound();
    }

    public function test_cart_check_prices_each_line_on_the_server_and_flags_lines_that_cannot_be_ordered(): void
    {
        $menu = $this->menu();
        $this->get('/gio-hang')->assertOk();
        $this->postJson('/gio-hang/kiem-tra', ['items' => [
            ['product_id' => $menu['sized'], 'size_id' => $menu['large'], 'topping_ids' => [$menu['topping']], 'quantity' => 2],
            ['product_id' => $menu['soldOut'], 'quantity' => 1],
            ['product_id' => $menu['sized'], 'quantity' => 1],
        ]])->assertOk()
            ->assertJsonPath('lines.0.ok', true)
            ->assertJsonPath('lines.0.unit_price', 44000)
            ->assertJsonPath('lines.0.line_total', 88000)
            ->assertJsonPath('lines.1.ok', false)
            ->assertJsonPath('lines.1.error', 'Món vừa chọn hiện không còn bán.')
            ->assertJsonPath('lines.2.ok', false)
            ->assertJsonPath('lines.2.error', 'Vui lòng chọn size.')
            ->assertJsonPath('subtotal', 88000)
            ->assertJsonPath('total', 88000);
        $this->postJson('/gio-hang/kiem-tra', ['items' => [['product_id' => $menu['plain'], 'quantity' => 50]]])->assertUnprocessable();
    }

    public function test_online_pickup_order_waits_for_the_counter_and_the_guest_can_track_and_cancel_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $payload = $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 2, 'note' => 'Ít đường']], 50000);
        $response = $this->post('/dat-mon', $payload);
        $order = DB::table('orders')->where('source', 'web')->first();
        $response->assertRedirect(route('site.order', $order->tracking_token));
        $this->assertSame('open', $order->status);
        $this->assertSame('takeaway', $order->channel);
        $this->assertSame(1, (int) $order->pickup_number);
        $this->assertSame('Lan', $order->contact_name);
        $this->assertSame('2026-12-05 10:30', CarbonImmutable::parse($order->pickup_at)->format('Y-m-d H:i'));
        $this->assertDatabaseHas('order_batches', ['order_id' => $order->id, 'status' => 'pending']);
        $this->assertDatabaseHas('order_items', ['product_id' => $menu['plain'], 'quantity' => 2, 'line_total' => 50000, 'note' => 'Ít đường']);

        // The same request sent twice (double tap, retry) gives back the same order.
        $this->post('/dat-mon', $payload)->assertRedirect(route('site.order', $order->tracking_token));
        $this->assertDatabaseCount('orders', 1);

        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Chờ quán xác nhận')->assertSee('Ít đường');
        $this->get('/don/khong-ton-tai')->assertNotFound();

        $this->post('/don/'.$order->tracking_token.'/huy')->assertRedirect(route('site.order', $order->tracking_token));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('order_batches', ['order_id' => $order->id, 'status' => 'rejected']);
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Đã hủy');
        $this->post('/don/'.$order->tracking_token.'/huy')->assertSessionHasErrors('action');
    }

    public function test_counter_accepts_an_online_order_and_it_completes_once_handed_over_and_paid(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['sized'], 'size_id' => $menu['small'], 'quantity' => 1]], 30000, ['pay_method' => 'transfer']))->assertRedirect();
        $order = DB::table('orders')->where('source', 'web')->first();
        $batch = DB::table('order_batches')->where('order_id', $order->id)->first();

        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('Đơn online chờ nhận')->assertSee('Lan')->assertSee('Chuyển khoản khi lấy');
        $this->actingAs($cashier)->post('/staff/batches/'.$batch->id.'/confirm')->assertRedirect();
        $this->assertDatabaseHas('order_batches', ['id' => $batch->id, 'status' => 'confirmed']);
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Quán đã nhận đơn');

        $item = DB::table('order_items')->where('order_batch_id', $batch->id)->first();
        foreach (['preparing', 'ready'] as $status) {
            $this->actingAs($cashier)->post('/staff/items/'.$item->id.'/status', ['status' => $status])->assertRedirect();
        }
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Món đã sẵn sàng, mời bạn đến lấy');

        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 0])->assertRedirect('/staff/shift');
        $this->actingAs($cashier)->post('/staff/items/'.$item->id.'/status', ['status' => 'served'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/orders/'.$order->id.'/pay', [
            'method' => 'transfer', 'amount' => 30000, 'reference' => 'FT123', 'request_key' => (string) Str::uuid(), 'transfer_verified' => '1',
        ])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'completed']);
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Đã nhận món');
    }

    public function test_counter_can_refuse_an_online_order_and_the_guest_sees_why(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000))->assertRedirect();
        $order = DB::table('orders')->where('source', 'web')->first();
        $batch = DB::table('order_batches')->where('order_id', $order->id)->first();

        $this->actingAs($cashier)->post('/staff/batches/'.$batch->id.'/reject', ['reason' => 'Hết sữa tươi'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Quán không nhận đơn')->assertSee('Hết sữa tươi');
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertDontSee('Đơn online chờ nhận');
        $this->actingAs($cashier)->post('/staff/batches/'.$batch->id.'/confirm')->assertSessionHasErrors('action');
    }

    public function test_online_order_is_refused_after_a_price_change_outside_opening_hours_or_for_a_time_not_offered(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $items = [['product_id' => $menu['plain'], 'quantity' => 2]];

        // The owner changed the price while the guest's cart was open: the server asks the guest to check again.
        DB::table('products')->where('id', $menu['plain'])->update(['price' => 27000]);
        $this->post('/dat-mon', $this->orderPayload($items, 50000))->assertSessionHasErrors('action');
        $this->post('/dat-mon', $this->orderPayload($items, 54000, ['pickup_at' => '2026-12-05 10:07']))->assertSessionHasErrors('action');
        $this->post('/dat-mon', $this->orderPayload($items, 54000, ['pickup_at' => '2026-12-05 09:45']))->assertSessionHasErrors('action');
        $this->assertDatabaseCount('orders', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-05 22:30'));
        $this->post('/dat-mon', $this->orderPayload($items, 54000, ['pickup_at' => '2026-12-05 22:45']))->assertSessionHasErrors('action');

        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        ShopSettings::save(['online_order_enabled' => '0']);
        $this->post('/dat-mon', $this->orderPayload($items, 54000))->assertSessionHasErrors('action');
        $this->assertDatabaseCount('orders', 0);

        ShopSettings::save(['online_order_enabled' => '1']);
        $this->post('/dat-mon', $this->orderPayload($items, 54000))->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_guest_books_a_table_looks_it_up_changes_and_cancels_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00'));
        ShopSettings::save(['booking_capacity' => '10', 'booking_duration_minutes' => '90']);
        $areaId = DB::table('areas')->insertGetId(['name' => 'Sân vườn', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $booking = ['name' => 'Minh', 'phone' => '0912345678', 'date' => '2026-12-06', 'time' => '19:00', 'guests' => 6, 'area_id' => $areaId, 'note' => 'Sinh nhật bạn', 'website' => ''];

        $this->get('/dat-ban')->assertOk()->assertSee('Sân vườn');
        $response = $this->post('/dat-ban', $booking);
        $reservation = DB::table('reservations')->first();
        $response->assertRedirect(route('site.booking.show', $reservation->code));
        $this->assertSame('pending', $reservation->status);
        $this->assertStringStartsWith('DB-', $reservation->code);
        $this->get('/dat-ban/'.$reservation->code)->assertOk()->assertSee($reservation->code)->assertSee('Chờ quán xác nhận')->assertSee('Sinh nhật bạn');

        // Only 4 seats are left around 19:00, so a second party of 6 is refused; so are closed hours and dates too far ahead.
        $this->post('/dat-ban', ['name' => 'Hoa', 'phone' => '0987654321'] + $booking)->assertSessionHasErrors('action');
        $this->post('/dat-ban', ['time' => '21:45'] + $booking)->assertSessionHasErrors('action');
        $this->post('/dat-ban', ['date' => '2026-12-30'] + $booking)->assertSessionHasErrors('action');
        $this->assertDatabaseCount('reservations', 1);

        $this->post('/dat-ban/'.$reservation->code, ['time' => '20:00', 'guests' => 4] + $booking)->assertRedirect(route('site.booking.show', $reservation->code));
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'guests' => 4, 'status' => 'pending']);
        $this->assertSame('2026-12-06 20:00', CarbonImmutable::parse(DB::table('reservations')->value('reserved_at'))->format('Y-m-d H:i'));

        $this->post('/dat-ban/'.$reservation->code.'/huy')->assertRedirect(route('site.booking.show', $reservation->code));
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'cancelled']);
        $this->get('/dat-ban/'.$reservation->code)->assertOk()->assertSee('Đã hủy');
        $this->post('/dat-ban/'.$reservation->code.'/huy')->assertSessionHasErrors('action');
        $this->get('/dat-ban/DB-KHONGCO')->assertNotFound();
    }

    public function test_counter_confirms_only_the_bookings_that_fit_and_baristas_cannot_manage_them(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00'));
        ShopSettings::save(['booking_capacity' => '10']);
        $make = fn (string $code, int $guests): int => DB::table('reservations')->insertGetId([
            'code' => $code, 'name' => 'Khách '.$code, 'phone' => '0900000000', 'reserved_at' => '2026-12-05 19:00:00',
            'guests' => $guests, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $make('DB-AAAAAA', 6);
        $second = $make('DB-BBBBBB', 6);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);

        $this->actingAs($cashier)->get('/staff/reservations?ngay=2026-12-05')->assertOk()->assertSee('DB-AAAAAA')->assertSee('DB-BBBBBB');
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('2 yêu cầu đặt bàn đang chờ xác nhận');
        $this->actingAs($cashier)->post('/staff/reservations/'.$first, ['status' => 'confirmed'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/reservations/'.$second, ['status' => 'confirmed'])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('reservations', ['id' => $second, 'status' => 'pending']);
        $this->actingAs($cashier)->post('/staff/reservations/'.$second, ['status' => 'rejected'])->assertSessionHasErrors('staff_note');
        $this->actingAs($cashier)->post('/staff/reservations/'.$second, ['status' => 'rejected', 'staff_note' => 'Hết chỗ giờ này'])->assertRedirect();
        $this->assertDatabaseHas('reservations', ['id' => $first, 'status' => 'confirmed', 'handled_by' => $cashier->id]);
        $this->get('/dat-ban/DB-BBBBBB')->assertOk()->assertSee('Quán không nhận')->assertSee('Hết chỗ giờ này');
        $this->actingAs($cashier)->get('/staff/reservations?ngay=khong-phai-ngay')->assertSessionHasErrors('ngay');

        $this->actingAs($barista)->get('/staff/reservations')->assertForbidden();
        $this->actingAs($barista)->post('/staff/reservations/'.$first, ['status' => 'arrived'])->assertForbidden();
    }

    public function test_customer_signs_up_orders_and_only_sees_their_own_orders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $this->get('/tai-khoan')->assertRedirect('/tai-khoan/dang-nhap');
        $this->get('/tai-khoan/dang-ky')->assertOk();
        $signUp = ['name' => 'Lan', 'email' => 'Lan@Example.com', 'phone' => '0901234567', 'password' => 'mat-khau-123', 'password_confirmation' => 'mat-khau-123', 'website' => ''];
        $this->post('/tai-khoan/dang-ky', $signUp)->assertSessionHasErrors('terms');
        $this->post('/tai-khoan/dang-ky', $signUp + ['terms' => '1'])->assertRedirect('/tai-khoan');
        $lan = Customer::query()->where('email', 'lan@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($lan, 'customer');
        $this->assertGuest('web');
        $this->assertNotNull($lan->terms_accepted_at);
        $this->assertFalse($lan->marketing_email);

        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000))->assertRedirect();
        $order = DB::table('orders')->where('source', 'web')->first();
        $this->assertSame($lan->id, (int) $order->customer_id);
        $this->get('/tai-khoan')->assertOk()->assertSee('Lan')->assertSee(route('site.order', $order->tracking_token));

        $this->post('/tai-khoan/dang-xuat')->assertRedirect('/');
        $this->assertGuest('customer');
        $this->post('/tai-khoan/dang-ky', ['name' => 'Hoa', 'email' => 'hoa@example.com', 'password' => 'mat-khau-456', 'password_confirmation' => 'mat-khau-456', 'terms' => '1', 'website' => ''])->assertRedirect('/tai-khoan');
        $this->get('/tai-khoan')->assertOk()->assertSee('Hoa')->assertDontSee(route('site.order', $order->tracking_token));

        // Staff accounts cannot sign in as customers, and a customer gets no staff screens.
        $this->post('/tai-khoan/dang-xuat');
        User::factory()->create(['role' => 'owner', 'email' => 'chu@example.com', 'password' => 'staff-pass-123']);
        $this->post('/tai-khoan/dang-nhap', ['email' => 'chu@example.com', 'password' => 'staff-pass-123'])->assertSessionHasErrors('email');
        $this->assertGuest('customer');
        $this->post('/tai-khoan/dang-nhap', ['email' => 'lan@example.com', 'password' => 'mat-khau-123'])->assertRedirect('/tai-khoan');
        $this->assertAuthenticatedAs($lan, 'customer');
        // A real new request starts on the staff guard; in a test the customer pages above leave "customer" as default.
        $this->app['auth']->shouldUse('web');
        $this->get('/staff')->assertRedirect('/login');
    }

    public function test_customer_resets_the_password_manages_consent_and_favorites_and_deletes_the_account(): void
    {
        Notification::fake();
        $menu = $this->menu();
        $lan = Customer::query()->create(['name' => 'Lan', 'email' => 'lan@example.com', 'password' => 'mat-khau-cu-1', 'terms_accepted_at' => now()]);

        // The same answer whether or not the email has an account.
        $this->post('/tai-khoan/quen-mat-khau', ['email' => 'nobody@example.com'])->assertSessionHas('guest_notice');
        $this->post('/tai-khoan/quen-mat-khau', ['email' => 'lan@example.com'])->assertSessionHas('guest_notice');
        $token = null;
        Notification::assertSentTo($lan, CustomerResetPassword::class, function (CustomerResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        Notification::assertSentTimes(CustomerResetPassword::class, 1);

        $this->get('/tai-khoan/dat-lai-mat-khau/'.$token.'?email=lan@example.com')->assertOk();
        $reset = ['email' => 'lan@example.com', 'password' => 'mat-khau-moi-2', 'password_confirmation' => 'mat-khau-moi-2'];
        $this->post('/tai-khoan/dat-lai-mat-khau', ['token' => 'sai-ma'] + $reset)->assertSessionHasErrors('email');
        $this->post('/tai-khoan/dat-lai-mat-khau', ['token' => $token] + $reset)->assertRedirect('/tai-khoan/dang-nhap');
        $this->post('/tai-khoan/dat-lai-mat-khau', ['token' => $token] + $reset)->assertSessionHasErrors('email');
        $this->post('/tai-khoan/dang-nhap', ['email' => 'lan@example.com', 'password' => 'mat-khau-moi-2'])->assertRedirect('/tai-khoan');
        $this->assertAuthenticatedAs($lan, 'customer');

        $this->post('/tai-khoan/nhan-tin', ['marketing_email' => '1'])->assertRedirect();
        $lan->refresh();
        $this->assertTrue($lan->marketing_email);
        $this->assertFalse($lan->marketing_sms);
        $this->assertNotNull($lan->marketing_consent_at);
        $this->post('/tai-khoan/nhan-tin', [])->assertRedirect();
        $lan->refresh();
        $this->assertFalse($lan->marketing_email);
        $this->assertNull($lan->marketing_consent_at);

        $this->post('/tai-khoan/yeu-thich/'.$menu['plain'])->assertRedirect();
        $this->assertDatabaseHas('customer_favorites', ['customer_id' => $lan->id, 'product_id' => $menu['plain']]);
        $this->get('/tai-khoan')->assertOk()->assertSee('Cà phê đen');
        $this->post('/tai-khoan/yeu-thich/'.$menu['plain'])->assertRedirect();
        $this->assertDatabaseMissing('customer_favorites', ['customer_id' => $lan->id]);
        $this->post('/tai-khoan/yeu-thich/'.$menu['demo'])->assertNotFound();

        $orderId = DB::table('orders')->insertGetId([
            'channel' => 'takeaway', 'source' => 'web', 'customer_id' => $lan->id, 'contact_name' => 'Lan', 'contact_phone' => '0901234567',
            'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post('/tai-khoan/xoa', ['password' => 'sai-mat-khau'])->assertSessionHasErrors('password');
        $this->post('/tai-khoan/xoa', ['password' => 'mat-khau-moi-2'])->assertRedirect('/');
        $this->assertDatabaseMissing('customers', ['id' => $lan->id]);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'customer_id' => null, 'contact_phone' => null, 'contact_name' => 'Khách đã xóa tài khoản']);
        $this->assertGuest('customer');
    }

    public function test_reviews_show_only_after_approval_and_contact_messages_get_a_tracking_code(): void
    {
        $menu = $this->menu();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->post('/danh-gia', ['kind' => 'service', 'rating' => 5, 'comment' => 'Nhân viên rất dễ thương', 'author_name' => 'Tú', 'website' => ''])->assertRedirect('/danh-gia');
        $this->post('/danh-gia', ['kind' => 'product', 'rating' => 4, 'comment' => 'Quên chọn món', 'author_name' => 'Tú', 'website' => ''])->assertSessionHasErrors('product_id');
        $this->post('/danh-gia', ['kind' => 'service', 'rating' => 1, 'comment' => 'Quảng cáo', 'author_name' => 'Bot', 'website' => 'http://spam.example'])->assertSessionHasErrors('website');
        $this->assertDatabaseCount('reviews', 1);
        $review = DB::table('reviews')->first();
        $this->assertSame('pending', $review->status);
        $this->get('/danh-gia')->assertOk()->assertDontSee('Nhân viên rất dễ thương');

        $this->actingAs($owner)->post('/admin/website/reviews/'.$review->id, ['status' => 'approved'])->assertRedirect();
        $this->get('/danh-gia')->assertOk()->assertSee('Nhân viên rất dễ thương');
        $this->get('/')->assertOk()->assertSee('Nhân viên rất dễ thương');
        $this->actingAs($owner)->post('/admin/website/reviews/'.$review->id, ['status' => 'hidden'])->assertRedirect();
        $this->get('/danh-gia')->assertOk()->assertDontSee('Nhân viên rất dễ thương');

        $this->post('/danh-gia', ['kind' => 'product', 'product_id' => $menu['sized'], 'rating' => 4, 'comment' => 'Bạc xỉu vừa ngọt', 'author_name' => 'Tú', 'website' => ''])->assertRedirect('/danh-gia');
        DB::table('reviews')->where('product_id', $menu['sized'])->update(['status' => 'approved']);
        $this->get('/menu/'.$menu['sized'])->assertOk()->assertSee('Bạc xỉu vừa ngọt');

        $this->post('/lien-he', ['kind' => 'complaint', 'name' => 'Tú', 'message' => 'Không để lại cách liên hệ nào', 'website' => ''])->assertSessionHasErrors('email');
        $sent = $this->post('/lien-he', ['kind' => 'complaint', 'name' => 'Tú', 'phone' => '0911222333', 'order_code' => 'Mang đi #3', 'message' => 'Món giao thiếu topping trân châu.', 'website' => '']);
        $sent->assertRedirect('/lien-he');
        $message = DB::table('contact_messages')->first();
        $this->assertStringStartsWith('LH-', $message->code);
        $this->assertSame('new', $message->status);
        $sent->assertSessionHas('guest_notice', fn (string $notice): bool => str_contains($notice, $message->code));
        $this->get('/lien-he')->assertOk()->assertDontSee('0911222333')->assertDontSee('Món giao thiếu topping trân châu.');

        $this->actingAs($owner)->get('/admin/website')->assertOk()->assertSee($message->code)->assertSee('Món giao thiếu topping trân châu.');
        $this->actingAs($owner)->post('/admin/website/messages/'.$message->id.'/handled')->assertRedirect();
        $this->assertDatabaseHas('contact_messages', ['id' => $message->id, 'status' => 'handled', 'handled_by' => $owner->id]);
    }

    public function test_home_page_lists_news_coming_events_and_offers_but_not_past_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $post = fn (string $type, string $title, array $more = []) => DB::table('site_posts')->insert($more + [
            'type' => $type, 'title' => $title, 'slug' => Str::slug($title), 'published_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/')->assertOk()->assertDontSee('Tin tức &amp; Sự kiện</h2>', false)->assertDontSee('Khuyến mãi &amp; Ưu đãi</h2>', false);

        $post('news', 'Cà phê rạp phim');
        $post('event', 'Đêm nhạc tối nay', ['event_starts_at' => '2026-12-05 19:30:00', 'event_location' => 'Sân vườn']);
        $post('event', 'Buổi cupping tuần trước', ['event_starts_at' => '2026-11-28 09:00:00']);
        $post('promo', 'Giờ vàng buổi sáng', ['expires_on' => '2026-12-31']);
        $this->get('/')->assertOk()
            ->assertSee('Tin tức &amp; Sự kiện</h2>', false)->assertSee('Cà phê rạp phim')
            ->assertSee('Đêm nhạc tối nay')->assertSee('19:30 05/12/2026')->assertSee('Sân vườn')
            ->assertDontSee('Buổi cupping tuần trước')
            ->assertSee('Khuyến mãi &amp; Ưu đãi</h2>', false)->assertSee('Giờ vàng buổi sáng')->assertSee('Áp dụng đến 31/12/2026');
    }

    public function test_home_page_cover_is_the_shops_banner_photo_or_the_bundled_drawing(): void
    {
        $this->get('/')->assertOk()->assertSee('site-cover.jpg');
        $this->assertFileExists(public_path('site-cover.jpg'));

        DB::table('site_photos')->insert(['group' => 'banner', 'path' => 'storage/site/anh-quan.jpg', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/')->assertOk()->assertSee('storage/site/anh-quan.jpg')->assertDontSee('site-cover.jpg');
    }

    public function test_home_page_highlights_the_words_the_shop_put_in_quotation_marks(): void
    {
        ShopSettings::save(['shop_name' => 'Quán Mẫu', 'about_story' => "Quán nhỏ trong ngõ.\n\nCái tên gửi gắm hai chữ “Bình Yên” cho người ghé qua."]);
        $this->get('/')->assertOk()->assertSee('<strong>“Bình Yên”</strong>', false)->assertSee('Điều Quán Mẫu gửi gắm cho bất kỳ ai ghé qua.');

        ShopSettings::save(['about_story' => 'Quán nhỏ trong ngõ.']);
        $this->get('/')->assertOk()->assertDontSee('gửi gắm cho bất kỳ ai ghé qua.');
    }

    public function test_story_page_sets_the_shop_texts_beside_its_photo_and_ends_with_an_invitation(): void
    {
        ShopSettings::save([
            'shop_name' => 'Quán Mẫu Café', 'shop_address' => '12 Lý Thường Kiệt, Phường Mẫu, Tỉnh Mẫu', 'site_tagline' => 'Góc nhỏ bình yên trong phố',
            'about_story' => "Quán mở từ một căn bếp nhỏ.\n\nCái tên gửi gắm hai chữ “Bình Yên” cho người ghé qua.",
            'about_style' => "Mong là “góc quen”\n\nQuán không cầu kỳ.\n\nHẹn gặp bạn một chiều gần đây.",
        ]);
        foreach (['space' => 'Tầng hai', 'about' => 'Ảnh minh họa'] as $group => $caption) {
            DB::table('site_photos')->insert(['group' => $group, 'path' => "storage/site/{$group}.webp", 'caption' => $caption, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        $page = $this->get('/gioi-thieu')->assertOk()->assertSeeInOrder([
            'Câu chuyện Quán Mẫu</p>', 'Góc nhỏ bình <em>yên trong phố</em>', 'Quán mở từ một căn bếp nhỏ.', 'storage/site/about.webp', 'Phường Mẫu · Tỉnh Mẫu', 'Ảnh minh họa',
            '“Bình Yên”</p>', 'Cái tên gửi gắm', 'Không gian quán', 'storage/site/space.webp', 'Hẹn gặp bạn ở Quán Mẫu</p>', '<h2>Mong là “góc quen”</h2>',
            'Quán không cầu kỳ.', '12 Lý Thường Kiệt', 'Hẹn gặp bạn một chiều gần đây.', 'Ghé Quán Mẫu',
        ], false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'storage/site/about.webp'));
        // That photo belongs to this page only; the home page keeps showing real photos of the shop.
        $this->get('/')->assertOk()->assertDontSee('storage/site/about.webp')->assertSee('storage/site/space.webp');

        // Without a photo of its own the page borrows the first one of the shop, and a plain text gets a plain heading.
        DB::table('site_photos')->where('group', 'about')->delete();
        ShopSettings::save(['about_style' => 'Quán không cầu kỳ.', 'site_tagline' => 'Ghé chơi, rồi hãy về']);
        $page = $this->get('/gioi-thieu')->assertOk()->assertSee('Ghé chơi, <em>rồi hãy về</em>', false)->assertSee('<h2>Phong cách của quán</h2>', false)->assertDontSee('<h2>Không gian quán</h2>', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'storage/site/space.webp'));
    }

    public function test_owner_publishes_posts_faq_and_policies_while_drafts_stay_hidden(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->get('/admin/website')->assertForbidden();
        $this->actingAs($cashier)->post('/admin/website/posts', ['type' => 'news', 'title' => 'X', 'publish' => '1'])->assertForbidden();
        $this->actingAs($owner)->get('/admin/website')->assertOk();
        $this->actingAs($owner)->get('/admin/website/posts/new')->assertOk();

        $this->actingAs($owner)->post('/admin/website/posts', ['type' => 'news', 'title' => 'Khai trương chi nhánh mới', 'excerpt' => 'Mời bạn ghé chơi', 'body' => 'Nội dung chi tiết buổi khai trương.', 'publish' => '1'])->assertRedirect('/admin/website');
        $this->actingAs($owner)->post('/admin/website/posts', ['type' => 'news', 'title' => 'Bài đang viết dở', 'publish' => '0'])->assertRedirect('/admin/website');
        $this->actingAs($owner)->post('/admin/website/posts', ['type' => 'event', 'title' => 'Đêm nhạc acoustic', 'publish' => '1'])->assertSessionHasErrors('event_starts_at');
        $this->actingAs($owner)->post('/admin/website/posts', ['type' => 'faq', 'title' => 'Quán có chỗ để xe máy không?', 'body' => 'Có, ngay trước cửa quán.', 'category' => 'Tiện ích', 'publish' => '1'])->assertRedirect('/admin/website');
        $published = DB::table('site_posts')->where('title', 'Khai trương chi nhánh mới')->first();
        $draft = DB::table('site_posts')->where('title', 'Bài đang viết dở')->first();
        $this->assertSame('khai-truong-chi-nhanh-moi', $published->slug);
        $this->actingAs($owner)->get('/admin/website/posts/'.$published->id)->assertOk()->assertSee('Khai trương chi nhánh mới');

        $this->get('/tin-tuc')->assertOk()->assertSee('Khai trương chi nhánh mới')->assertDontSee('Bài đang viết dở')->assertDontSee('Quán có chỗ để xe máy không?');
        $this->get('/tin-tuc?q=khai')->assertOk()->assertSee('Khai trương chi nhánh mới');
        $this->get('/tin-tuc?q=acoustic')->assertOk()->assertDontSee('Khai trương chi nhánh mới');
        $this->get('/tin-tuc/'.$published->slug)->assertOk()->assertSee('Nội dung chi tiết buổi khai trương.');
        $this->get('/tin-tuc/'.$draft->slug)->assertNotFound();
        $this->get('/hoi-dap')->assertOk()->assertSee('Quán có chỗ để xe máy không?')->assertSee('Có, ngay trước cửa quán.');

        $this->get('/chinh-sach/bao-mat')->assertOk()->assertSee('Quán chỉ thu những thông tin cần để phục vụ bạn');
        $this->get('/chinh-sach/dieu-khoan')->assertOk();
        $this->get('/chinh-sach/thanh-toan-hoan-tien')->assertOk();
        $this->get('/chinh-sach/khong-co')->assertNotFound();
        $this->actingAs($owner)->post('/admin/website/content', $this->contentPayload(['policy_privacy' => 'Chính sách riêng của quán An Nam.', 'banner_title' => 'Chào buổi sáng']))->assertRedirect();
        $this->get('/chinh-sach/bao-mat')->assertOk()->assertSee('Chính sách riêng của quán An Nam.')->assertDontSee('Quán chỉ thu những thông tin cần để phục vụ bạn');
        $this->assertSame(now()->toDateString(), ShopSettings::get('policies_updated_on'));
        $this->get('/')->assertOk()->assertSee('Chào buổi sáng');
        $this->actingAs($owner)->post('/admin/website/content', $this->contentPayload(['open_time' => '22:00', 'close_time' => '07:00']))->assertSessionHasErrors('close_time');
        $this->actingAs($owner)->post('/admin/website/content', $this->contentPayload(['social_facebook' => 'javascript:alert(1)']))->assertSessionHasErrors('social_facebook');
    }

    public function test_owner_marks_dishes_featured_new_and_lists_ingredients_for_the_website(): void
    {
        $menu = $this->menu();
        $owner = User::factory()->create(['role' => 'owner']);
        $categoryId = DB::table('categories')->value('id');
        $this->actingAs($owner)->post('/admin/products/'.$menu['sized'].'/update', [
            'name' => 'Bạc xỉu', 'category_id' => $categoryId, 'price' => 30000, 'available' => '1',
            'ingredients' => 'Cà phê Robusta, sữa đặc', 'allergens' => 'Sữa', 'is_featured' => '1', 'new_until' => now()->addWeek()->toDateString(),
        ])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $menu['sized'], 'is_featured' => 1, 'ingredients' => 'Cà phê Robusta, sữa đặc', 'allergens' => 'Sữa']);
        $this->get('/')->assertOk()->assertSee('Bạc xỉu')->assertSee('Mới');
        $this->get('/menu/'.$menu['sized'])->assertOk()->assertSee('Cà phê Robusta, sữa đặc');
        $this->actingAs($owner)->get('/admin/products/'.$menu['sized'])->assertOk()->assertSee('Cà phê Robusta, sữa đặc');
    }

    public function test_table_guest_sees_the_running_bill_and_can_leave_a_verified_review(): void
    {
        $menu = $this->menu();
        DB::table('cafe_tables')->insert(['name' => 'Bàn 05', 'live_name' => 'Bàn 05', 'qr_token' => 'ban-05-token', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $response = $this->post('/qr/ban-05-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $menu['plain'], 'quantity' => 2]]]);
        $receiptUrl = $response->headers->get('Location');
        $this->get($receiptUrl)->assertOk()->assertDontSee('Hóa đơn tạm tính của bàn');

        $batch = DB::table('order_batches')->first();
        $this->actingAs($cashier)->post('/staff/batches/'.$batch->id.'/confirm')->assertRedirect();
        $this->get($receiptUrl)->assertOk()->assertSee('Hóa đơn tạm tính của bàn')->assertSee('Còn phải trả')->assertSee('50.000 ₫')
            ->assertSee(route('site.reviews', ['ref' => $batch->receipt_token]), false);

        $this->post('/danh-gia', ['kind' => 'service', 'rating' => 5, 'author_name' => 'Khách bàn 5', 'ref' => $batch->receipt_token, 'website' => ''])->assertRedirect('/danh-gia');
        $this->assertDatabaseHas('reviews', ['author_name' => 'Khách bàn 5', 'verified' => 1, 'status' => 'pending']);
    }

    public function test_spam_traps_dishes_off_sale_and_the_wrong_accounts_are_turned_away(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();

        // A filled hidden "website" field means a bot: nothing is stored.
        $trap = ['website' => 'http://spam.example'];
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000, $trap))->assertSessionHasErrors('website');
        $this->post('/dat-ban', $trap + ['name' => 'Bot', 'phone' => '0912345678', 'date' => '2026-12-06', 'time' => '19:00', 'guests' => 2])->assertSessionHasErrors('website');
        $this->post('/lien-he', $trap + ['kind' => 'contact', 'name' => 'Bot', 'phone' => '0912345678', 'message' => 'Nhận quảng cáo giá rẻ mỗi ngày'])->assertSessionHasErrors('website');
        $this->post('/tai-khoan/dang-ky', $trap + ['name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'mat-khau-123', 'password_confirmation' => 'mat-khau-123', 'terms' => '1'])->assertSessionHasErrors('website');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertGuest('customer');

        // Sold-out and sample dishes cannot be ordered, even when their ids are sent directly.
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['soldOut'], 'quantity' => 1]], 35000))->assertSessionHasErrors();
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['demo'], 'quantity' => 1]], 10000))->assertSessionHasErrors();
        $this->assertDatabaseCount('orders', 0);
        $this->postJson('/gio-hang/kiem-tra', ['items' => [['product_id' => $menu['demo'], 'quantity' => 1]]])->assertOk()
            ->assertJsonPath('lines.0.ok', false)->assertJsonPath('total', 0);

        // A signed-in customer skips the sign-in pages but gets no staff screens.
        Customer::query()->create(['name' => 'Lan', 'email' => 'lan@example.com', 'password' => 'mat-khau-123', 'terms_accepted_at' => now()]);
        $this->post('/tai-khoan/dang-nhap', ['email' => 'lan@example.com', 'password' => 'mat-khau-123'])->assertRedirect('/tai-khoan');
        $this->get('/tai-khoan/dang-nhap')->assertRedirect('/tai-khoan');
        $this->get('/tai-khoan/dang-ky')->assertRedirect('/tai-khoan');
        $this->get('/admin/website')->assertRedirect('/login');

        // Customer pages need a customer sign-in.
        $this->post('/tai-khoan/dang-xuat')->assertRedirect('/');
        $this->post('/tai-khoan/yeu-thich/'.$menu['plain'])->assertRedirect('/tai-khoan/dang-nhap');
        $this->assertDatabaseCount('customer_favorites', 0);

        // Only the owner edits the website.
        $barista = User::factory()->create(['role' => 'barista']);
        $capacity = ShopSettings::get('booking_capacity');
        // Name the staff guard: the customer pages above left "customer" as this test's default guard.
        $this->actingAs($barista, 'web')->get('/admin/website')->assertForbidden();
        $this->actingAs($barista, 'web')->get('/admin/website/posts/new')->assertForbidden();
        $this->actingAs($barista, 'web')->post('/admin/website/content', $this->contentPayload(['booking_capacity' => '99']))->assertForbidden();
        $this->assertSame($capacity, ShopSettings::get('booking_capacity'));
    }

    public function test_an_email_already_signed_up_in_another_letter_case_gets_a_clear_message(): void
    {
        $signUp = ['name' => 'Lan', 'password' => 'mat-khau-123', 'password_confirmation' => 'mat-khau-123', 'terms' => '1', 'website' => ''];
        $this->post('/tai-khoan/dang-ky', $signUp + ['email' => 'lan@example.com'])->assertRedirect('/tai-khoan');
        $this->post('/tai-khoan/dang-xuat')->assertRedirect('/');

        $this->post('/tai-khoan/dang-ky', $signUp + ['email' => 'LAN@Example.com'])->assertSessionHasErrors('email');
        $this->assertDatabaseCount('customers', 1);
        $this->assertGuest('customer');
    }

    public function test_holidays_stop_pickup_orders_and_bookings_on_those_days_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        ShopSettings::save(['closed_dates' => '2026-12-05,2026-12-07']);

        $this->get('/')->assertOk()->assertSee('Hôm nay quán nghỉ');
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000))->assertSessionHasErrors('action');
        $this->assertDatabaseCount('orders', 0);

        $this->get('/dat-ban')->assertOk()->assertSee('Quán nghỉ ngày 05/12, 07/12')->assertSee('value="2026-12-06"', false);
        $booking = ['name' => 'Minh', 'phone' => '0912345678', 'date' => '2026-12-07', 'time' => '19:00', 'guests' => 2, 'website' => ''];
        $this->post('/dat-ban', $booking)->assertSessionHasErrors(['action' => 'Quán nghỉ ngày 07/12/2026. Vui lòng chọn ngày khác.']);
        $this->assertDatabaseCount('reservations', 0);
        $this->post('/dat-ban', ['date' => '2026-12-06'] + $booking)->assertRedirect();
        $this->assertDatabaseCount('reservations', 1);

        // The next day the shop is open again and takes pickup orders.
        $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00'));
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000, ['pickup_at' => '2026-12-06 10:30']))->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_an_accepted_online_order_whose_dishes_are_all_cancelled_is_closed_and_the_guest_sees_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
        $menu = $this->menu();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->post('/dat-mon', $this->orderPayload([['product_id' => $menu['plain'], 'quantity' => 1]], 25000))->assertRedirect();
        $order = DB::table('orders')->where('source', 'web')->first();
        $batch = DB::table('order_batches')->where('order_id', $order->id)->first();
        $this->actingAs($cashier, 'web')->post('/staff/batches/'.$batch->id.'/confirm')->assertRedirect();
        $item = DB::table('order_items')->where('order_batch_id', $batch->id)->first();

        $this->actingAs($cashier, 'web')->post('/staff/items/'.$item->id.'/cancel', ['reason' => 'Hết cà phê'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->get('/don/'.$order->tracking_token)->assertOk()->assertSee('Quán đã hủy đơn');
        $this->assertDatabaseHas('audit_logs', ['action' => 'item.cancelled', 'user_id' => $cashier->id]);
    }
}
