<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shop-wide settings the owner edits on the settings page, stored as key/value rows.
 */
class ShopSettings
{
    private const CACHE_KEY = 'shop_settings';

    /**
     * Default values used until the owner saves the settings page.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'shop_name' => 'Quán của tôi',
        // The shop's own look (App\Support\Brand). Empty keeps the bundled logo and the colours of the stylesheets.
        'brand_short_name' => '',
        'brand_logo' => '',
        'brand_logo_light' => '',
        'brand_favicon' => '',
        'brand_color' => '',
        'brand_accent' => '',
        'shop_address' => '',
        'shop_phone' => '',
        'opening_hours' => '',
        'receipt_footer' => 'Cảm ơn bạn đã ghé quán!',
        'bank_bin' => '',
        'bank_name' => '',
        'bank_account_number' => '',
        'bank_account_name' => '',
        'cashier_discount_limit' => '10',
        // Thẻ thành viên trả phí (E02): giá thẻ, số ngày hiệu lực, số tiền giảm một lần mỗi ngày.
        'member_card_price' => '150000',
        'member_card_days' => '365',
        'member_card_daily_discount' => '10000',
        // Chấm công QR (D06): số giây mã đổi một lần; danh sách IP mạng quán (cách nhau dấu phẩy, để trống = không kiểm tra).
        'attendance_qr_seconds' => '60',
        'attendance_allowed_ips' => '',
        // 1 = thu ngân và pha chế phải xác thực email trước khi đăng nhập (chỉ áp dụng khi đã có hộp thư gửi mã).
        'require_staff_email_verification' => '0',
        'kds_warn_minutes' => '10',
        // Thông báo (F03): vai trò nhận từng loại (JSON, trống = mặc định); số ngày báo trước nợ đến hạn (D10) và bảo trì (D11).
        'notification_roles' => '',
        'debt_due_warning_days' => '3',
        'asset_maintenance_warning_days' => '7',
        // Máy in hóa đơn trong mạng quán (B05): bật/tắt, địa chỉ, cổng, khổ giấy, tự in khi thu đủ tiền, mở két khi thu tiền mặt.
        'printer_enabled' => '0',
        'printer_host' => '',
        'printer_port' => '9100',
        'printer_paper_mm' => '80',
        'printer_auto_receipt' => '1',
        'printer_auto_ticket' => '1',
        'printer_open_drawer' => '1',
        'qr_base_mode' => 'auto',
        'qr_base_url' => '',
        // Public website content (SRS A01, A02, A09, E07). Empty text hides its section.
        'site_tagline' => '',
        'banner_title' => '',
        'banner_text' => '',
        'about_history' => '',
        'about_story' => '',
        'about_style' => '',
        'about_ingredients' => '',
        'about_space' => '',
        'about_team' => '',
        'social_facebook' => '',
        'social_tiktok' => '',
        'social_instagram' => '',
        'social_zalo' => '',
        'map_url' => '',
        'open_time' => '07:00',
        'close_time' => '22:00',
        'closed_note' => '',
        // Upcoming holidays as comma-separated Y-m-d dates: no pickup orders or bookings on these days (SRS A01.11).
        'closed_dates' => '',
        'best_seller_days' => '30',
        // Online pickup orders (SRS A06) and table bookings (SRS A07).
        'online_order_enabled' => '1',
        'pickup_lead_minutes' => '15',
        // Most online orders accepted for one pickup time (SRS A06.04); 0 means no limit.
        'pickup_slot_capacity' => '0',
        'booking_enabled' => '1',
        'booking_capacity' => '20',
        'booking_duration_minutes' => '90',
        'booking_days_ahead' => '14',
        // Policies shown on the website (SRS A09.11–A09.13). Empty uses the built-in default text.
        'policy_privacy' => '',
        'policy_terms' => '',
        'policy_payment' => '',
        'policies_updated_on' => '',
        // SEO cơ bản (E08): thẻ mô tả, từ khóa, robots và ảnh chia sẻ mặc định.
        'seo_title' => '',
        'seo_description' => '',
        'seo_keywords' => '',
        'seo_robots_index' => '1',
        'seo_og_image' => '',
    ];

    /**
     * All settings merged over their defaults.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        // Every rendered view asks for the settings (see AppServiceProvider), so a web request keeps one copy
        // instead of reading the cache store again for each partial. Console runs (tests, queue workers) skip it.
        $request = app()->runningInConsole() ? null : request();
        $memo = $request?->attributes->get(self::CACHE_KEY);
        if (is_array($memo)) {
            return $memo;
        }
        $stored = Cache::rememberForever(self::CACHE_KEY, function (): array {
            if (! Schema::hasTable('settings')) {
                return [];
            }

            return DB::table('settings')->pluck('value', 'key')->map(fn ($value) => (string) $value)->all();
        });
        $settings = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        $request?->attributes->set(self::CACHE_KEY, $settings);

        return $settings;
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? '';
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    /**
     * Save the given settings and return the keys whose value changed.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, array{from: string, to: string}>
     */
    public static function save(array $values): array
    {
        $current = self::all();
        $changes = [];
        try {
            foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
                $value = trim((string) $value);
                if ($value === $current[$key]) {
                    continue;
                }
                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
                $changes[$key] = ['from' => $current[$key], 'to' => $value];
            }
        } finally {
            // Forget the cached copy even when a write fails half way, so no page keeps showing old values.
            self::forget();
        }

        return $changes;
    }

    /**
     * Drop the cached settings so the next read comes from the database.
     */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        if (! app()->runningInConsole()) {
            request()->attributes->remove(self::CACHE_KEY);
        }
    }
}
