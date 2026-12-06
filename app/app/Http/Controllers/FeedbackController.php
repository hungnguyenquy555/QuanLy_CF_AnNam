<?php

namespace App\Http\Controllers;

use App\Support\Website;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Reviews, feedback, complaints and the contact form (SRS A09.05–A09.09, A05.14). Reviews only go public after
 * the owner approves them; contact details of senders are never shown on the website.
 */
class FeedbackController extends Controller
{
    /**
     * Kinds of contact messages and their labels.
     *
     * @var array<string, string>
     */
    public const MESSAGE_KINDS = [
        'contact' => 'Liên hệ',
        'feedback' => 'Góp ý',
        'complaint' => 'Khiếu nại',
    ];

    /**
     * Links a review or message may hold before it is treated as spam.
     */
    private const MAX_LINKS = 2;

    /**
     * The same content sent again within these minutes (a double click, a resent form) is not stored twice.
     */
    private const DUPLICATE_MINUTES = 10;

    public function reviews(Request $request): View
    {
        $reference = $this->cleanReference($request->query('ref'));
        $orderId = $this->orderFromReference($reference);
        $products = Website::menuProducts()->values();
        $productQuery = $request->query('mon');
        $selectedProduct = is_string($productQuery) && ctype_digit($productQuery) ? (int) $productQuery : 0;
        $approved = DB::table('reviews as r')->leftJoin('products as p', 'p.id', '=', 'r.product_id')
            ->where('r.status', 'approved')->orderByDesc('r.id')->select('r.*', 'p.name as product_name')->paginate(10);
        $stats = DB::table('reviews')->where('status', 'approved')->selectRaw('COUNT(*) as total, AVG(rating) as average')->first();

        return view('site.reviews', [
            'reviews' => $approved,
            'stats' => $stats,
            'products' => $products,
            'selectedProduct' => $products->contains('id', $selectedProduct) ? $selectedProduct : 0,
            'reference' => $reference,
            'referenceValid' => $orderId !== null,
            'orderedProductIds' => $orderId !== null ? $this->orderedProductIds($orderId) : [],
        ]);
    }

    public function storeReview(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:product,service',
            'product_id' => ['exclude_unless:kind,product', 'required', 'integer',
                Rule::exists('products', 'id')->where(fn ($query) => $query->where('is_demo', false))],
            'rating' => 'required|integer|min:1|max:5',
            'comment' => ['nullable', 'string', 'max:1000', $this->notLinkSpam()],
            'author_name' => 'required|string|max:80',
            'ref' => 'nullable|string|max:64',
            'website' => 'prohibited',
        ], [
            'kind' => 'Hãy chọn bạn muốn đánh giá dịch vụ của quán hay một món cụ thể.',
            'product_id.required' => 'Hãy chọn món bạn muốn đánh giá.',
            'product_id' => 'Món bạn chọn không có trong thực đơn của quán.',
            'rating' => 'Hãy chọn số sao, từ 1 đến 5.',
            'comment.string' => 'Cảm nhận chưa hợp lệ.',
            'comment.max' => 'Cảm nhận tối đa 1.000 ký tự.',
            'author_name.required' => 'Hãy nhập tên hiển thị.',
            'author_name' => 'Tên hiển thị tối đa 80 ký tự.',
            'ref' => 'Liên kết đánh giá từ đơn hàng không hợp lệ. Bạn hãy mở lại liên kết trên phiếu hoặc trang đơn.',
            'website' => 'Chưa gửi được. Bạn hãy tải lại trang rồi thử lại.',
        ], [
            'kind' => 'loại đánh giá', 'product_id' => 'món', 'rating' => 'số sao', 'comment' => 'cảm nhận',
            'author_name' => 'tên hiển thị', 'ref' => 'liên kết đơn hàng',
        ]);
        $orderId = $this->orderFromReference($data['ref'] ?? '');
        $productId = $data['kind'] === 'product' ? (int) $data['product_id'] : null;
        $review = [
            'kind' => $data['kind'], 'product_id' => $productId, 'rating' => (int) $data['rating'],
            'comment' => $data['comment'] ?? null, 'author_name' => $data['author_name'],
        ];
        // "Khách đã mua tại quán" only for a real order; a dish review also needs that dish in the order.
        $verified = $orderId !== null && ($productId === null || in_array($productId, $this->orderedProductIds($orderId), true));
        if (! $this->sentRecently('reviews', $review)->exists()) {
            DB::table('reviews')->insert($review + [
                'order_id' => $orderId, 'customer_id' => Auth::guard('customer')->id(), 'verified' => $verified,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return redirect()->route('site.reviews')->with('guest_notice', 'Cảm ơn bạn! Đánh giá sẽ hiển thị sau khi quán xem qua.');
    }

    public function contact(Request $request): View
    {
        $kind = $request->query('loai');
        $orderCode = $request->query('don');

        return view('site.contact', [
            'kind' => is_string($kind) && array_key_exists($kind, self::MESSAGE_KINDS) ? $kind : 'contact',
            'orderCode' => is_string($orderCode) ? mb_substr(trim($orderCode), 0, 40) : '',
        ]);
    }

    public function storeContact(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:'.implode(',', array_keys(self::MESSAGE_KINDS)),
            'name' => 'required|string|max:80',
            'email' => 'nullable|required_without:phone|string|email|max:160',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 .]{8,15}$/'],
            'order_code' => 'nullable|string|max:40',
            'message' => ['required', 'string', 'min:10', 'max:2000', $this->notLinkSpam()],
            'website' => 'prohibited',
        ], [
            'kind' => 'Hãy chọn bạn muốn gửi liên hệ, góp ý hay khiếu nại.',
            'name.required' => 'Hãy nhập họ tên của bạn.',
            'name' => 'Họ tên tối đa 80 ký tự.',
            'email.required_without' => 'Hãy để lại email hoặc số điện thoại để quán trả lời.',
            'email.string' => 'Email chưa đúng, ví dụ: ten@gmail.com.',
            'email.email' => 'Email chưa đúng, ví dụ: ten@gmail.com.',
            'email.max' => 'Email tối đa 160 ký tự.',
            'phone' => 'Số điện thoại chưa đúng: cần từ 8 đến 15 chữ số.',
            'order_code' => 'Mã đơn hoặc mã đặt bàn tối đa 40 ký tự.',
            'message.required' => 'Hãy nhập nội dung bạn muốn gửi.',
            'message.string' => 'Nội dung chưa hợp lệ.',
            'message.min' => 'Nội dung cần ít nhất 10 ký tự.',
            'message.max' => 'Nội dung tối đa 2.000 ký tự.',
            'website' => 'Chưa gửi được. Bạn hãy tải lại trang rồi thử lại.',
        ], [
            'kind' => 'loại nội dung', 'name' => 'họ tên', 'email' => 'email', 'phone' => 'số điện thoại',
            'order_code' => 'mã đơn', 'message' => 'nội dung',
        ]);
        $content = [
            'kind' => $data['kind'], 'name' => $data['name'], 'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null, 'order_code' => $data['order_code'] ?? null, 'message' => $data['message'],
        ];
        // A resent form gets the code of the message already stored.
        $code = $this->sentRecently('contact_messages', $content)->orderByDesc('id')->value('code');
        if ($code === null) {
            $code = Website::code('LH', 'contact_messages');
            DB::table('contact_messages')->insert($content + ['code' => $code, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        }

        return redirect()->route('site.contact')->with('guest_notice', $this->contactNotice($content, $code));
    }

    /**
     * What the sender sees after sending: the code and how the shop will answer.
     *
     * @param  array<string, string|null>  $content
     */
    private function contactNotice(array $content, string $code): string
    {
        $received = match ($content['kind']) {
            'complaint' => 'Quán đã nhận khiếu nại của bạn.',
            'feedback' => 'Cảm ơn bạn đã góp ý, quán đã nhận nội dung.',
            default => 'Quán đã nhận tin nhắn của bạn.',
        };
        $channel = match (true) {
            $content['email'] !== null && $content['phone'] !== null => 'email hoặc số điện thoại',
            $content['email'] !== null => 'email',
            default => 'số điện thoại',
        };

        return $received.' Mã tiếp nhận: '.$code.'. Quán sẽ xem và liên hệ lại qua '.$channel.' bạn để lại sớm nhất có thể. '
            .'Khi trao đổi với quán, bạn chỉ cần báo mã này.';
    }

    /**
     * A rule that rejects text with more links than a real review or message needs.
     */
    private function notLinkSpam(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match_all('~https?://|www\.~i', $value) > self::MAX_LINKS) {
                $fail('Nội dung có quá nhiều đường dẫn. Bạn hãy bỏ bớt rồi gửi lại.');
            }
        };
    }

    /**
     * Rows with exactly these values stored in the last minutes (a null value matches an empty column).
     *
     * @param  array<string, mixed>  $values
     */
    private function sentRecently(string $table, array $values): Builder
    {
        $query = DB::table($table)->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_MINUTES));
        foreach ($values as $column => $value) {
            if ($value === null) {
                $query->whereNull($column);
            } else {
                $query->where($column, $value);
            }
        }

        return $query;
    }

    /**
     * A review link token as the shop issues them (letters and digits), or an empty string.
     */
    private function cleanReference(mixed $reference): string
    {
        return is_string($reference) && preg_match('/^[A-Za-z0-9]{1,64}$/', $reference) === 1 ? $reference : '';
    }

    /**
     * The real order a review link points to: a completed online order's tracking token, or the receipt token of a
     * confirmed batch whose order was not cancelled. Demo orders never count.
     */
    private function orderFromReference(string $reference): ?int
    {
        if ($reference === '') {
            return null;
        }
        $orderId = DB::table('orders')->where('tracking_token', $reference)->where('status', 'completed')
            ->where('is_demo', false)->value('id')
            ?? DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                ->where('b.receipt_token', $reference)->where('b.status', 'confirmed')
                ->where('o.status', '!=', 'cancelled')->where('o.is_demo', false)->value('o.id');

        return $orderId !== null ? (int) $orderId : null;
    }

    /**
     * Dishes the guest really got in an order: lines of confirmed batches that were not cancelled.
     *
     * @return list<int>
     */
    private function orderedProductIds(int $orderId): array
    {
        return DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->distinct()->pluck('i.product_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
