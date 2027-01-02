<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared rules of the public website (SRS part A): opening hours, pickup times, the public menu,
 * best sellers, policies and lookup codes.
 */
class Website
{
    /**
     * Minutes between two pickup times offered to a guest.
     */
    public const PICKUP_STEP_MINUTES = 15;

    /**
     * Policy pages, their titles and the setting that holds the owner's text.
     *
     * @var array<string, array{title: string, setting: string}>
     */
    public const POLICIES = [
        'bao-mat' => ['title' => 'Chính sách bảo mật', 'setting' => 'policy_privacy'],
        'dieu-khoan' => ['title' => 'Điều khoản sử dụng', 'setting' => 'policy_terms'],
        'thanh-toan-hoan-tien' => ['title' => 'Thanh toán và hoàn tiền', 'setting' => 'policy_payment'],
    ];

    /**
     * Text used until the owner writes a policy. It only states what the website really does.
     *
     * @var array<string, string>
     */
    public const DEFAULT_POLICIES = [
        'policy_privacy' => "Quán chỉ thu những thông tin cần để phục vụ bạn: tên, số điện thoại, email (nếu bạn tạo tài khoản), món đã đặt và lịch đặt bàn.\n\nThông tin này chỉ dùng để xác nhận đơn, liên hệ khi cần và chăm sóc khách hàng. Quán không bán hay chia sẻ dữ liệu của bạn cho bên khác.\n\nBạn chỉ nhận tin khuyến mãi khi tự bật trong trang tài khoản, và có thể tắt bất cứ lúc nào. Bạn có thể yêu cầu xóa tài khoản; các chứng từ bán hàng bắt buộc lưu sẽ được giữ lại nhưng không còn gắn với tên của bạn.",
        'policy_terms' => "Đơn đặt trên website là yêu cầu gửi tới quán. Đơn chỉ được nhận khi quán xác nhận; giá cuối cùng là giá quán xác nhận.\n\nĐặt bàn là yêu cầu giữ chỗ, chưa phải cam kết cho tới khi quán xác nhận. Quán giữ bàn tối đa 15 phút sau giờ hẹn.\n\nĐánh giá và phản hồi được quán kiểm duyệt trước khi hiển thị. Vui lòng không gửi nội dung xúc phạm, quảng cáo hoặc thông tin cá nhân của người khác.",
        'policy_payment' => "Quán nhận tiền mặt và chuyển khoản tại quầy. Với đơn mang đi đặt trên website, bạn thanh toán khi nhận món.\n\nĐặt bàn không cần đặt cọc.\n\nBạn có thể hủy đơn mang đi khi quán chưa xác nhận. Sau khi quán đã nhận đơn, vui lòng liên hệ quán để được hỗ trợ. Nếu món có lỗi từ quán, quán sẽ làm lại hoặc hoàn tiền theo phương thức bạn đã trả.",
    ];

    /**
     * Owner text of a policy, or the built-in default.
     */
    public static function policyText(string $setting): string
    {
        $text = ShopSettings::get($setting);

        return $text !== '' ? $text : (self::DEFAULT_POLICIES[$setting] ?? '');
    }

    /**
     * Days the owner marked as closed (holidays), as Y-m-d strings (SRS A01.11).
     *
     * @return list<string>
     */
    public static function closedDates(): array
    {
        return array_values(array_filter(explode(',', ShopSettings::get('closed_dates')), fn (string $date): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1));
    }

    /**
     * Whether the owner marked this day as closed.
     */
    public static function isClosedOn(CarbonImmutable $day): bool
    {
        return in_array($day->toDateString(), self::closedDates(), true);
    }

    /**
     * Opening and closing time of a day in the shop time zone, or null when the shop is closed that day
     * (a holiday) or the hours are not set or invalid.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public static function hoursOn(CarbonImmutable $day): ?array
    {
        return self::isClosedOn($day) ? null : self::regularHours($day);
    }

    /**
     * Usual opening and closing time of a day, ignoring holidays; null when the hours are not set or invalid.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public static function regularHours(CarbonImmutable $day): ?array
    {
        $open = ShopSettings::get('open_time');
        $close = ShopSettings::get('close_time');
        if (! preg_match('/^\d{2}:\d{2}$/', $open) || ! preg_match('/^\d{2}:\d{2}$/', $close) || $close <= $open) {
            return null;
        }

        return [
            $day->setTimeFromTimeString($open),
            $day->setTimeFromTimeString($close),
        ];
    }

    public static function isOpen(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $hours = self::hoursOn($now->startOfDay());

        return $hours !== null && $now->betweenIncluded($hours[0], $hours[1]);
    }

    /**
     * Pickup times a guest may choose today: from now plus the lead time, every 15 minutes, until closing (SRS A06.04).
     *
     * @return list<CarbonImmutable>
     */
    public static function pickupSlots(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $hours = self::hoursOn($now->startOfDay());
        if ($hours === null || ShopSettings::get('online_order_enabled') !== '1') {
            return [];
        }
        [$open, $close] = $hours;
        $earliest = $now->addMinutes(max(0, ShopSettings::int('pickup_lead_minutes')));
        if ($earliest->lessThan($open)) {
            $earliest = $open;
        }
        $step = self::PICKUP_STEP_MINUTES;
        $minutes = (int) ceil(($earliest->hour * 60 + $earliest->minute + ($earliest->second > 0 ? 1 : 0)) / $step) * $step;
        $slot = $now->startOfDay()->addMinutes($minutes);
        $slots = [];
        while ($slot->lessThanOrEqualTo($close)) {
            $slots[] = $slot;
            $slot = $slot->addMinutes($step);
        }

        return $slots;
    }

    /**
     * Real menu for the website, sold-out dishes included so the guest sees them as such (SRS A03.17).
     *
     * @return Collection<int, object>
     */
    public static function menuProducts(): Collection
    {
        $products = DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.is_demo', false)->whereNull('p.discontinued_at')
            ->orderByRaw('c.sort_order is null')->orderBy('c.sort_order')->orderBy('p.sort_order')->orderBy('p.name')
            ->select('p.*', 'c.icon as category_icon', 'c.id as category_ref')->get();
        $sizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->orderBy('price')->get()->groupBy('product_id');
        foreach ($products as $product) {
            $productSizes = $sizes[$product->id] ?? collect();
            $onSale = $productSizes->where('available', true);
            $product->orderable = (bool) $product->available && ($productSizes->isEmpty() || $onSale->isNotEmpty());
            $product->from_price = (int) ($onSale->min('price') ?? $productSizes->min('price') ?? $product->price);
            $product->size_count = ($onSale->isNotEmpty() ? $onSale : $productSizes)->count();
            $product->image = ProductImage::url($product->image_path);
            $product->is_new = $product->new_until !== null && $product->new_until >= now()->toDateString();
        }

        return $products;
    }

    /**
     * Quantity sold per product in finished real orders over the configured days, without cancelled lines,
     * most sold first. Never estimated: a product nobody bought is simply missing.
     *
     * @return Collection<int, int> product id => quantity sold
     */
    public static function soldCounts(?int $limit = null): Collection
    {
        $days = max(1, ShopSettings::int('best_seller_days'));

        return DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('o.status', 'completed')->where('o.is_demo', false)->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')->where('o.completed_at', '>=', now()->subDays($days))
            ->whereNotNull('i.product_id')
            ->groupBy('i.product_id')->selectRaw('i.product_id, SUM(i.quantity) as sold')
            ->orderByDesc('sold')->orderBy('i.product_id')->when($limit, fn ($query) => $query->limit($limit))
            ->pluck('sold', 'product_id')->map(fn ($sold) => (int) $sold);
    }

    /**
     * Products sold the most in finished real orders over the last days, without cancelled lines (SRS A01.06).
     * Pass the menu when the caller already loaded it; its product objects are left untouched.
     *
     * @param  Collection<int, object>|null  $menu
     * @return Collection<int, object>
     */
    public static function bestSellers(int $limit = 4, ?Collection $menu = null): Collection
    {
        $ranked = self::soldCounts($limit * 3);
        if ($ranked->isEmpty()) {
            return collect();
        }
        $products = ($menu ?? self::menuProducts())->whereIn('id', $ranked->keys())->where('orderable', true)->keyBy('id');

        return $ranked->keys()->filter(fn ($id) => isset($products[$id]))->take($limit)
            ->map(fn ($id) => tap(clone $products[$id], fn ($product) => $product->sold = $ranked[$id]))->values();
    }

    /**
     * Lowercase text without Vietnamese accents, so "bac xiu" finds "Bạc xỉu" (SRS A03.03).
     */
    public static function plain(?string $text): string
    {
        return Str::lower(Str::ascii((string) $text, 'vi'));
    }

    /**
     * Published posts of one type, newest first, hiding expired promotions.
     *
     * @return Collection<int, object>
     */
    public static function published(string $type, int $limit = 0): Collection
    {
        $query = DB::table('site_posts')->where('type', $type)->whereNotNull('published_at')->where('published_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString()))
            ->orderByDesc('published_at')->orderByDesc('id');
        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * A short code that is hard to guess, for bookings and contact messages (e.g. "DB-7KQ4M2").
     */
    public static function code(string $prefix, string $table): string
    {
        do {
            $code = $prefix.'-'.strtr(Str::upper(Str::random(6)), ['0' => 'X', 'O' => 'Y', 'I' => 'Z', 'L' => 'W', '1' => '7']);
        } while (DB::table($table)->where('code', $code)->exists());

        return $code;
    }

    /**
     * @return list<string> the text's paragraphs, which the owner separates with an empty line
     */
    public static function paragraphs(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R[ \t]*\R/u', (string) $text) ?: [])));
    }

    /**
     * The first few words the shop put in “…”, for a large quote beside its story.
     */
    public static function quoted(?string $text): ?string
    {
        return preg_match('/“([^”]{2,24})”/u', (string) $text, $found) === 1 ? $found[1] : null;
    }

    /**
     * A title in two lines: after its first comma, or else after half of its words; short titles keep one line.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function twoLines(string $title): array
    {
        if (str_contains($title, ', ')) {
            [$start, $end] = explode(', ', $title, 2);

            return [$start.',', $end];
        }
        $words = preg_split('/\s+/u', trim($title)) ?: [];
        $half = intdiv(count($words) + 1, 2);

        return count($words) < 4 ? [trim($title), null] : [implode(' ', array_slice($words, 0, $half)), implode(' ', array_slice($words, $half))];
    }

    /**
     * Whether a URL the owner typed is safe to link to.
     */
    public static function safeUrl(string $url): bool
    {
        return $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1;
    }

    /**
     * Phone number as a tel: link target.
     */
    public static function telHref(string $phone): string
    {
        return 'tel:'.preg_replace('/[^0-9+]/', '', $phone);
    }
}
