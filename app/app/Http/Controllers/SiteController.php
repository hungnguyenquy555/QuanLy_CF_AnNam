<?php

namespace App\Http\Controllers;

use App\Support\ComboLines;
use App\Support\OrderItems;
use App\Support\ProductImage;
use App\Support\ShopSettings;
use App\Support\Website;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Public website pages (SRS A01–A04, A09): home, about, menu, product, cart, posts, FAQ and policies.
 * Every page reads published data only; nothing here invents figures.
 */
class SiteController extends Controller
{
    /**
     * Price ranges of the menu filter (SRS A03.04), applied to the "from" price shown on each card.
     *
     * @var array<string, array{label: string, min: int, max: int|null}>
     */
    public const PRICE_RANGES = [
        'duoi-30k' => ['label' => 'Dưới 30.000 ₫', 'min' => 0, 'max' => 29999],
        '30k-50k' => ['label' => 'Từ 30.000 đến 50.000 ₫', 'min' => 30000, 'max' => 50000],
        'tren-50k' => ['label' => 'Trên 50.000 ₫', 'min' => 50001, 'max' => null],
    ];

    /**
     * The menu filter value that shows only combos; the other values are category names.
     */
    private const COMBO_CATEGORY = 'combo-uu-dai';

    /**
     * Menu sort orders (SRS A03.05). Popularity counts only finished real orders.
     *
     * @var array<string, string>
     */
    public const MENU_SORTS = [
        'thu-tu' => 'Theo thứ tự của quán',
        'gia-tang' => 'Giá tăng dần',
        'gia-giam' => 'Giá giảm dần',
        'pho-bien' => 'Phổ biến nhất',
    ];

    public function home(): View
    {
        $products = Website::menuProducts();
        // An event without a date stays listed; one whose day has passed leaves the home page.
        $comingEvents = Website::published('event')
            ->filter(fn ($event) => ! $event->event_starts_at || $event->event_starts_at >= now()->startOfDay()->toDateTimeString());

        return view('site.home', [
            'banners' => DB::table('site_photos')->where('group', 'banner')->orderBy('sort_order')->orderBy('id')->limit(6)->get(),
            'featured' => $products->where('is_featured', true)->where('orderable', true)->take(8)->values(),
            'newProducts' => $products->where('is_new', true)->where('orderable', true)->take(4)->values(),
            'news' => $comingEvents->merge(Website::published('news'))->sortByDesc('published_at')->take(3)->values(),
            'promos' => Website::published('promo', 3),
            'space' => DB::table('site_photos')->where('group', 'space')->orderBy('sort_order')->orderBy('id')->limit(6)->get(),
            'reviews' => DB::table('reviews')->where('status', 'approved')->orderByDesc('id')->limit(3)->get(),
            'isOpen' => Website::isOpen(),
            'firstPickup' => Website::pickupSlots()[0] ?? null,
        ]);
    }

    public function about(): View
    {
        $photos = collect(['about' => 1, 'space' => 24, 'gallery' => 48])->map(fn (int $limit, string $group) => DB::table('site_photos')
            ->where('group', $group)->orderBy('sort_order')->orderBy('id')->limit($limit)->get());

        return view('site.about', ['photos' => $photos]);
    }

    /**
     * The whole public menu (SRS A03.01–A03.05). Search, category, price range and sort also work from the address
     * (no JavaScript needed); cards that do not match stay in the page, hidden, so the live filter can show them again.
     */
    public function menu(Request $request): View
    {
        $search = mb_substr($this->text($request, 'q'), 0, 100);
        $price = array_key_exists($this->text($request, 'gia'), self::PRICE_RANGES) ? $this->text($request, 'gia') : '';
        $sort = array_key_exists($this->text($request, 'sap-xep'), self::MENU_SORTS) ? $this->text($request, 'sap-xep') : 'thu-tu';
        $range = self::PRICE_RANGES[$price] ?? null;
        $needle = Website::plain($search);

        $matches = fn (string $text, int $amount): bool => ($needle === '' || str_contains(Website::plain($text), $needle))
            && ($range === null || ($amount >= $range['min'] && ($range['max'] === null || $amount <= $range['max'])));

        $products = Website::menuProducts();
        $sold = $products->isNotEmpty() ? Website::soldCounts() : collect();
        foreach ($products->values() as $position => $product) {
            $product->position = $position;
            $product->popularity = $sold[$product->id] ?? 0;
            $product->matches = $matches($product->name.' '.$product->description, (int) $product->from_price);
        }
        $categories = $products->groupBy(fn ($product) => $product->category ?: 'Món khác')
            ->map(fn (Collection $items) => $this->sortMenu($items, $sort));
        $combos = ComboLines::catalog(ComboLines::WEB)
            ->map(fn (array $combo): array => $combo + ['matches' => $matches($combo['name'].' '.$combo['summary'].' '.$combo['description'], $combo['price'])]);
        $selected = $this->text($request, 'danh-muc');
        if (! $categories->has($selected) && ! ($selected === self::COMBO_CATEGORY && $combos->isNotEmpty())) {
            $selected = '';
        }

        return view('site.menu', [
            'products' => $products,
            'categories' => $categories,
            'bestSellers' => Website::bestSellers(4, $products),
            'combos' => $combos,
            'comboCategory' => self::COMBO_CATEGORY,
            'selected' => $selected,
            'search' => $search,
            'price' => $price,
            'sort' => $sort,
            'priceRanges' => self::PRICE_RANGES,
            'sorts' => self::MENU_SORTS,
            'photoCredits' => ProductImage::credits($products->pluck('image_path')),
        ]);
    }

    public function product(int $id): View
    {
        $menu = Website::menuProducts();
        $product = $menu->firstWhere('id', $id);
        abort_unless($product, 404);
        $sizes = DB::table('product_sizes')->where('product_id', $id)->orderBy('sort_order')->orderBy('price')->get();
        $toppings = DB::table('product_toppings')->where('product_id', $id)->where('available', true)->orderBy('price')->orderBy('name')->get();
        $options = OrderItems::optionGroups([$id])->get($id, collect());
        $related = $menu->where('category_ref', $product->category_ref)->where('id', '!=', $id)->where('orderable', true)->take(4)->values();
        $reviews = DB::table('reviews')->where('status', 'approved')->where('product_id', $id)->orderByDesc('id')->limit(5)->get();
        $customer = Auth::guard('customer')->user();
        $isFavorite = $customer && DB::table('customer_favorites')->where('customer_id', $customer->id)->where('product_id', $id)->exists();

        return view('site.product', compact('product', 'sizes', 'toppings', 'options', 'related', 'reviews', 'isFavorite'));
    }

    public function cart(): View
    {
        return view('site.cart', [
            'slots' => Website::pickupSlots(),
            'customer' => Auth::guard('customer')->user(),
        ]);
    }

    /**
     * Re-price the guest's cart on the server before ordering (SRS A04.09, A04.11). Each line gets its current
     * price, or the reason it can no longer be ordered.
     */
    public function cartCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => 'present|array|max:30',
            'items.*.product_id' => 'required_without:items.*.combo_id|nullable|integer',
            'items.*.combo_id' => 'nullable|integer',
            'items.*.combo_choices' => 'nullable|array|max:20',
            'items.*.combo_choices.*' => 'string|max:120',
            'items.*.size_id' => 'nullable|integer',
            'items.*.topping_ids' => 'nullable|array|max:5',
            'items.*.topping_ids.*' => 'integer',
            'items.*.option_value_ids' => 'nullable|array|max:10',
            'items.*.option_value_ids.*' => 'integer',
            'items.*.quantity' => 'required|integer|min:1|max:20',
        ]);
        $lines = [];
        $total = 0;
        foreach ($data['items'] as $index => $line) {
            try {
                $lineTotal = (int) array_sum(array_column(OrderItems::price([$line], false, ComboLines::WEB), 'line_total'));
                $lines[] = ['index' => $index, 'ok' => true, 'unit_price' => intdiv($lineTotal, (int) $line['quantity']), 'line_total' => $lineTotal];
                $total += $lineTotal;
            } catch (HttpExceptionInterface $exception) {
                $lines[] = ['index' => $index, 'ok' => false, 'error' => $exception->getMessage() ?: 'Món này hiện không đặt được.'];
            }
        }

        return response()->json([
            'lines' => $lines,
            'subtotal' => $total,
            'fees' => [],
            'total' => $total,
            'can_order' => Website::pickupSlots() !== [],
        ]);
    }

    public function posts(Request $request): View
    {
        $query = mb_substr($this->text($request, 'q'), 0, 100);
        $type = in_array($request->query('loai'), ['news', 'event', 'promo'], true) ? $request->query('loai') : null;
        $posts = DB::table('site_posts')->whereIn('type', $type ? [$type] : ['news', 'event', 'promo'])
            ->whereNotNull('published_at')->where('published_at', '<=', now())
            ->when($query !== '', fn ($builder) => $builder->where(fn ($inner) => $inner->where('title', 'like', '%'.$query.'%')
                ->orWhere('excerpt', 'like', '%'.$query.'%')->orWhere('body', 'like', '%'.$query.'%')))
            ->orderByDesc('published_at')->orderByDesc('id')->paginate(9)->withQueryString();

        return view('site.posts', compact('posts', 'query', 'type'));
    }

    public function post(string $slug): View
    {
        $post = DB::table('site_posts')->where('slug', $slug)->whereIn('type', ['news', 'event', 'promo'])
            ->whereNotNull('published_at')->where('published_at', '<=', now())->first();
        abort_unless($post, 404);

        return view('site.post', compact('post'));
    }

    public function faq(): View
    {
        $faqs = DB::table('site_posts')->where('type', 'faq')->whereNotNull('published_at')->where('published_at', '<=', now())
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy(fn ($faq) => $faq->category ?: 'Câu hỏi chung');

        return view('site.faq', compact('faqs'));
    }

    public function policy(string $page): View
    {
        $policy = Website::POLICIES[$page] ?? null;
        abort_unless($policy, 404);

        return view('site.policy', [
            'page' => $page,
            'title' => $policy['title'],
            'text' => Website::policyText($policy['setting']),
        ]);
    }

    public function sitemap(): Response
    {
        $urls = collect([
            route('site.home'),
            route('site.about'),
            route('site.menu'),
            route('site.posts'),
            route('site.faq'),
            route('site.reviews'),
            route('site.contact'),
        ]);
        foreach (Website::menuProducts() as $product) {
            $urls->push(route('site.product', $product->id));
        }
        foreach (DB::table('site_posts')->whereIn('type', ['news', 'event', 'promo'])
            ->whereNotNull('published_at')->where('published_at', '<=', now())->get(['slug']) as $post) {
            $urls->push(route('site.post', $post->slug));
        }
        foreach (array_keys(Website::POLICIES) as $page) {
            $urls->push(route('site.policy', $page));
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls->unique() as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>'."\n";
        }
        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function robots(): Response
    {
        $disallow = ShopSettings::get('seo_robots_index') === '1'
            ? ''
            : "Disallow: /\n";
        $content = "User-agent: *\n".$disallow.'Sitemap: '.route('site.sitemap')."\n";

        return response($content, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * One text value from the address bar, trimmed. Anything else (such as "?q[]=x") counts as empty.
     */
    private function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Dishes of one menu category in the chosen order; ties keep the shop's own order.
     *
     * @param  Collection<int, object>  $items
     * @return Collection<int, object>
     */
    private function sortMenu(Collection $items, string $sort): Collection
    {
        $sorted = match ($sort) {
            'gia-tang' => $items->sortBy([['from_price', 'asc'], ['position', 'asc']]),
            'gia-giam' => $items->sortBy([['from_price', 'desc'], ['position', 'asc']]),
            'pho-bien' => $items->sortBy([['popularity', 'desc'], ['position', 'asc']]),
            default => $items,
        };

        return $sorted->values();
    }
}
