<?php

namespace App\Http\Controllers;

use App\Support\ShopSettings;
use App\Support\Website;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Owner screens for the public website: page content, opening hours, photos, posts, review moderation
 * and messages (the core of SRS E07 that part A depends on).
 */
class WebsiteAdminController extends Controller
{
    /**
     * Post types and their labels.
     *
     * @var array<string, string>
     */
    public const POST_TYPES = [
        'news' => 'Tin tức',
        'event' => 'Sự kiện',
        'promo' => 'Khuyến mãi',
        'faq' => 'Câu hỏi thường gặp',
    ];

    /**
     * Photo groups and their labels.
     *
     * @var array<string, string>
     */
    public const PHOTO_GROUPS = [
        'banner' => 'Banner trang chủ',
        'space' => 'Không gian quán',
        'gallery' => 'Thư viện ảnh',
        'about' => 'Ảnh đầu trang Giới thiệu',
    ];

    /**
     * Content settings edited on this screen, with their validation rules (closed_dates is checked in contentRules()).
     *
     * @var array<string, string>
     */
    private const CONTENT_RULES = [
        'site_tagline' => 'nullable|string|max:160',
        'banner_title' => 'nullable|string|max:120',
        'banner_text' => 'nullable|string|max:300',
        'about_history' => 'nullable|string|max:3000',
        'about_story' => 'nullable|string|max:3000',
        'about_style' => 'nullable|string|max:2000',
        'about_ingredients' => 'nullable|string|max:2000',
        'about_space' => 'nullable|string|max:2000',
        'about_team' => 'nullable|string|max:2000',
        'social_facebook' => 'nullable|url:https|max:200',
        'social_tiktok' => 'nullable|url:https|max:200',
        'social_instagram' => 'nullable|url:https|max:200',
        'social_zalo' => 'nullable|url:https|max:200',
        'map_url' => 'nullable|url:https|max:300',
        'open_time' => 'required|date_format:H:i',
        'close_time' => 'required|date_format:H:i|after:open_time',
        'closed_note' => 'nullable|string|max:200',
        'best_seller_days' => 'required|integer|min:1|max:365',
        'online_order_enabled' => 'required|in:0,1',
        'pickup_lead_minutes' => 'required|integer|min:0|max:240',
        'pickup_slot_capacity' => 'nullable|integer|min:0|max:200',
        'booking_enabled' => 'required|in:0,1',
        'booking_capacity' => 'required|integer|min:1|max:500',
        'booking_duration_minutes' => 'required|integer|min:15|max:480',
        'booking_days_ahead' => 'required|integer|min:0|max:90',
        'policy_privacy' => 'nullable|string|max:10000',
        'policy_terms' => 'nullable|string|max:10000',
        'policy_payment' => 'nullable|string|max:10000',
        'seo_title' => 'nullable|string|max:160',
        'seo_description' => 'nullable|string|max:300',
        'seo_keywords' => 'nullable|string|max:300',
        'seo_robots_index' => 'nullable|in:0,1',
        'seo_og_image' => 'nullable|url:https|max:300',
    ];

    /**
     * Uploaded photos: real JPG, PNG or WebP images (checked by content, not by file name), at most 4 MB.
     *
     * @var list<string>
     */
    private const IMAGE_RULES = ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'];

    /**
     * Most upcoming holiday dates kept at once, and the longest single range in days.
     */
    private const MAX_CLOSED_DATES = 120;

    private const MAX_CLOSED_RANGE_DAYS = 62;

    /**
     * Vietnamese validation messages for the forms on these screens (the app locale is English).
     *
     * @var array<string, string|array<string, string>>
     */
    private const MESSAGES = [
        'required' => 'Vui lòng nhập :attribute.',
        'required_if' => 'Vui lòng nhập :attribute.',
        'string' => ':Attribute không hợp lệ.',
        'integer' => ':Attribute phải là số nguyên.',
        'boolean' => ':Attribute không hợp lệ.',
        'in' => ':Attribute không hợp lệ.',
        'date' => ':Attribute không phải ngày giờ hợp lệ.',
        'date_format' => ':Attribute phải có dạng giờ:phút, ví dụ 07:30.',
        'url' => ':Attribute phải là địa chỉ https:// đầy đủ.',
        'file' => ':Attribute phải là một tệp ảnh.',
        'uploaded' => 'Không tải được :attribute lên. Hãy chọn ảnh JPG, PNG hoặc WebP dưới 4 MB.',
        'image' => 'Chỉ nhận :attribute dạng JPG, PNG hoặc WebP.',
        'mimes' => 'Chỉ nhận :attribute dạng JPG, PNG hoặc WebP.',
        'min' => [
            'numeric' => ':Attribute phải từ :min trở lên.',
            'string' => ':Attribute cần ít nhất :min ký tự.',
            'file' => ':Attribute quá nhỏ.',
            'array' => ':Attribute cần ít nhất :min mục.',
        ],
        'max' => [
            'numeric' => ':Attribute tối đa là :max.',
            'string' => ':Attribute dài tối đa :max ký tự.',
            'file' => ':Attribute không được lớn hơn 4 MB.',
            'array' => ':Attribute có tối đa :max mục.',
        ],
        'close_time.after' => 'Giờ đóng cửa phải sau giờ mở cửa.',
        'group.required' => 'Vui lòng chọn nhóm ảnh.',
        'photo.required' => 'Vui lòng chọn ảnh để tải lên.',
        'type.required' => 'Vui lòng chọn loại bài.',
        'publish.required' => 'Vui lòng chọn đăng bài hay lưu bản nháp.',
        'event_starts_at.required_if' => 'Sự kiện cần có thời gian diễn ra.',
    ];

    /**
     * Field names as the owner reads them in validation messages.
     *
     * @var array<string, string>
     */
    private const ATTRIBUTES = [
        'site_tagline' => 'khẩu hiệu',
        'banner_title' => 'tiêu đề banner',
        'banner_text' => 'lời giới thiệu trên banner',
        'about_history' => 'lịch sử hình thành',
        'about_story' => 'câu chuyện gia đình và thương hiệu',
        'about_style' => 'phong cách của quán',
        'about_ingredients' => 'nguồn gốc nguyên liệu',
        'about_space' => 'không gian quán',
        'about_team' => 'đội ngũ',
        'social_facebook' => 'link Facebook',
        'social_tiktok' => 'link TikTok',
        'social_instagram' => 'link Instagram',
        'social_zalo' => 'link Zalo',
        'map_url' => 'link chỉ đường',
        'open_time' => 'giờ mở cửa',
        'close_time' => 'giờ đóng cửa',
        'closed_note' => 'thông báo ngày nghỉ',
        'closed_dates' => 'ngày nghỉ',
        'best_seller_days' => 'số ngày tính món bán chạy',
        'online_order_enabled' => 'trạng thái nhận đặt món',
        'pickup_lead_minutes' => 'thời gian chuẩn bị tối thiểu',
        'pickup_slot_capacity' => 'số đơn tối đa mỗi giờ lấy',
        'booking_enabled' => 'trạng thái nhận đặt bàn',
        'booking_capacity' => 'số khách tối đa',
        'booking_duration_minutes' => 'thời gian mỗi lượt ngồi',
        'booking_days_ahead' => 'số ngày được đặt trước',
        'policy_privacy' => 'chính sách bảo mật',
        'policy_terms' => 'điều khoản sử dụng',
        'policy_payment' => 'chính sách thanh toán và hoàn tiền',
        'group' => 'nhóm ảnh',
        'photo' => 'ảnh',
        'caption' => 'chú thích',
        'move' => 'vị trí ảnh',
        'type' => 'loại bài',
        'title' => 'tiêu đề',
        'category' => 'chuyên mục',
        'excerpt' => 'tóm tắt',
        'body' => 'nội dung',
        'author_name' => 'người viết',
        'event_starts_at' => 'thời gian diễn ra',
        'event_location' => 'địa điểm',
        'expires_on' => 'ngày hết hạn',
        'sort_order' => 'thứ tự',
        'publish' => 'trạng thái đăng',
        'image' => 'ảnh bìa',
        'remove_image' => 'lựa chọn xóa ảnh',
        'status' => 'trạng thái',
        'seo_title' => 'tiêu đề SEO',
        'seo_description' => 'mô tả SEO',
        'seo_keywords' => 'từ khóa SEO',
        'seo_robots_index' => 'chế độ robots',
        'seo_og_image' => 'ảnh chia sẻ mặc định',
    ];

    public function index(): View
    {
        $this->role(['owner']);
        $settings = ShopSettings::all();

        return view('admin.website', [
            'settings' => $settings,
            'closedDatesText' => self::closedDatesText($settings['closed_dates'] ?? ''),
            'defaults' => Website::DEFAULT_POLICIES,
            'photos' => DB::table('site_photos')->orderBy('group')->orderBy('sort_order')->orderBy('id')->get()->groupBy('group'),
            'posts' => DB::table('site_posts')->orderByDesc('id')->get(),
            'reviews' => DB::table('reviews as r')->leftJoin('products as p', 'p.id', '=', 'r.product_id')
                ->orderByRaw("CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.id')->limit(50)
                ->select('r.*', 'p.name as product_name')->get(),
            'messages' => DB::table('contact_messages')->orderByRaw("CASE WHEN status = 'new' THEN 0 ELSE 1 END")->orderByDesc('id')->limit(50)->get(),
            'pendingReviewCount' => DB::table('reviews')->where('status', 'pending')->count(),
            'newMessageCount' => DB::table('contact_messages')->where('status', 'new')->count(),
            'postTypes' => self::POST_TYPES,
            'photoGroups' => self::PHOTO_GROUPS,
            'messageKinds' => FeedbackController::MESSAGE_KINDS,
            'canEditPhotos' => Route::has('admin.website.photos.update'),
        ]);
    }

    public function updateContent(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate($this->contentRules(), self::MESSAGES, self::ATTRIBUTES);
        $data = array_map(fn ($value) => (string) ($value ?? ''), $data);
        if (array_key_exists('closed_dates', $data)) {
            $data['closed_dates'] = implode(',', self::closedDates($data['closed_dates']));
        }
        $changes = ShopSettings::save($data);
        if (array_intersect_key($changes, array_flip(array_column(Website::POLICIES, 'setting'))) !== []) {
            ShopSettings::save(['policies_updated_on' => now()->toDateString()]);
        }
        if ($changes !== []) {
            $this->audit('website.content_updated', 'settings', 0, ['fields' => array_keys($changes)]);
        }

        return back()->with('website_tab', 'noi-dung')->with('success', $changes === []
            ? 'Nội dung website không có gì thay đổi.'
            : 'Đã lưu nội dung website ('.count($changes).' mục thay đổi).');
    }

    public function storePhoto(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'group' => 'required|in:'.implode(',', array_keys(self::PHOTO_GROUPS)),
            'photo' => array_merge(['required'], self::IMAGE_RULES),
            'caption' => 'nullable|string|max:160',
        ], self::MESSAGES, self::ATTRIBUTES);
        $path = self::storeImage($request->file('photo'));
        $id = DB::table('site_photos')->insertGetId([
            'group' => $data['group'], 'path' => $path, 'caption' => self::text($data['caption'] ?? null),
            'sort_order' => (int) DB::table('site_photos')->where('group', $data['group'])->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('website.photo_added', 'site_photo', $id, ['group' => $data['group']]);

        return back()->with('website_tab', 'anh')->with('success', 'Đã thêm ảnh vào nhóm "'.self::PHOTO_GROUPS[$data['group']].'".');
    }

    /**
     * Change a photo's caption, or move it within its group (the first banner photo is the home page background, SRS A01.02).
     */
    public function updatePhoto(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $photo = DB::table('site_photos')->find($id);
        abort_unless($photo, 404);
        $data = $request->validate([
            'move' => 'nullable|in:first,up,down',
            'caption' => 'nullable|string|max:160',
        ], self::MESSAGES, self::ATTRIBUTES);

        if (filled($data['move'] ?? null)) {
            DB::transaction(function () use ($photo, $data): void {
                $ids = DB::table('site_photos')->where('group', $photo->group)->orderBy('sort_order')->orderBy('id')
                    ->lockForUpdate()->pluck('id')->map(fn ($photoId) => (int) $photoId)->all();
                $from = array_search((int) $photo->id, $ids, true);
                if ($from === false) {
                    return;
                }
                $to = match ($data['move']) {
                    'first' => 0,
                    'up' => max(0, $from - 1),
                    default => min(count($ids) - 1, $from + 1),
                };
                array_splice($ids, $from, 1);
                array_splice($ids, $to, 0, [(int) $photo->id]);
                foreach ($ids as $position => $photoId) {
                    DB::table('site_photos')->where('id', $photoId)->update(['sort_order' => $position + 1, 'updated_at' => now()]);
                }
            });
            $this->audit('website.photo_moved', 'site_photo', $id, ['group' => $photo->group, 'move' => $data['move']]);

            return back()->with('website_tab', 'anh')->with('success', $data['move'] === 'first' && $photo->group === 'banner'
                ? 'Đã đặt ảnh này làm nền trang chủ.'
                : 'Đã đổi thứ tự ảnh.');
        }

        DB::table('site_photos')->where('id', $id)->update(['caption' => self::text($data['caption'] ?? null), 'updated_at' => now()]);
        $this->audit('website.photo_updated', 'site_photo', $id, ['group' => $photo->group]);

        return back()->with('website_tab', 'anh')->with('success', 'Đã lưu chú thích ảnh.');
    }

    public function destroyPhoto(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $photo = DB::table('site_photos')->find($id);
        abort_unless($photo, 404);
        DB::table('site_photos')->where('id', $id)->delete();
        self::forgetImage($photo->path);
        $this->audit('website.photo_removed', 'site_photo', $id, ['group' => $photo->group]);

        return back()->with('website_tab', 'anh')->with('success', 'Đã xóa ảnh khỏi website.');
    }

    public function editPost(?int $id = null): View
    {
        $this->role(['owner']);
        $post = $id ? DB::table('site_posts')->find($id) : null;
        abort_if($id && ! $post, 404);

        return view('admin.website-post', ['post' => $post, 'postTypes' => self::POST_TYPES]);
    }

    public function savePost(Request $request, ?int $id = null): RedirectResponse
    {
        $this->role(['owner']);
        $post = $id ? DB::table('site_posts')->find($id) : null;
        abort_if($id && ! $post, 404);
        $data = $request->validate([
            'type' => 'required|in:'.implode(',', array_keys(self::POST_TYPES)),
            'title' => 'required|string|max:160',
            'category' => 'nullable|string|max:80',
            'excerpt' => 'nullable|string|max:300',
            'body' => 'nullable|string|max:20000',
            'author_name' => 'nullable|string|max:80',
            'event_starts_at' => 'nullable|required_if:type,event|date',
            'event_location' => 'nullable|string|max:160',
            'expires_on' => 'nullable|date',
            'sort_order' => 'nullable|integer|min:0|max:9999',
            'publish' => 'required|boolean',
            'image' => array_merge(['nullable'], self::IMAGE_RULES),
            'remove_image' => 'nullable|boolean',
            'meta_title' => 'nullable|string|max:160',
            'meta_description' => 'nullable|string|max:300',
            'robots_index' => 'nullable|boolean',
        ], self::MESSAGES, self::ATTRIBUTES);

        // Only events keep a time and place, so changing the type leaves nothing stale behind.
        $isEvent = $data['type'] === 'event';
        $values = [
            'type' => $data['type'],
            'title' => trim($data['title']),
            'category' => self::text($data['category'] ?? null),
            'excerpt' => self::text($data['excerpt'] ?? null),
            'body' => self::text($data['body'] ?? null),
            'author_name' => self::text($data['author_name'] ?? null),
            'event_starts_at' => $isEvent && filled($data['event_starts_at'] ?? null) ? Carbon::parse($data['event_starts_at'])->format('Y-m-d H:i:s') : null,
            'event_location' => $isEvent ? self::text($data['event_location'] ?? null) : null,
            'expires_on' => filled($data['expires_on'] ?? null) ? Carbon::parse($data['expires_on'])->toDateString() : null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'published_at' => $data['publish'] ? ($post?->published_at ?? now()) : null,
            'meta_title' => self::text($data['meta_title'] ?? null),
            'meta_description' => self::text($data['meta_description'] ?? null),
            'robots_index' => (bool) ($data['robots_index'] ?? true),
        ];
        $oldImage = $post?->image_path;
        if ($request->hasFile('image')) {
            $values['image_path'] = self::storeImage($request->file('image'));
        } elseif ($request->boolean('remove_image')) {
            $values['image_path'] = null;
        }

        if ($post) {
            DB::table('site_posts')->where('id', $id)->update($values + ['updated_at' => now()]);
        } else {
            $slug = rtrim(Str::limit(Str::slug($values['title']), 170, ''), '-') ?: 'bai-viet';
            $base = $slug;
            $suffix = 2;
            while (DB::table('site_posts')->where('slug', $slug)->exists()) {
                $slug = $base.'-'.$suffix++;
            }
            $id = DB::table('site_posts')->insertGetId($values + ['slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
        }
        // The old cover is deleted only once the post no longer points at it.
        if (array_key_exists('image_path', $values) && $oldImage !== $values['image_path']) {
            self::forgetImage($oldImage);
        }
        $this->audit($post ? 'website.post_updated' : 'website.post_created', 'site_post', $id, ['title' => $values['title'], 'published' => (bool) $data['publish']]);

        return redirect()->route('admin.website')->with('website_tab', 'bai-viet')->with('success', match (true) {
            ! $data['publish'] => 'Đã lưu bản nháp "'.$values['title'].'". Khách chưa thấy bài này.',
            $data['type'] === 'faq' => 'Đã đăng câu hỏi "'.$values['title'].'" lên trang Hỏi đáp.',
            default => 'Đã lưu và đăng bài "'.$values['title'].'".',
        });
    }

    public function destroyPost(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $post = DB::table('site_posts')->find($id);
        abort_unless($post, 404);
        DB::table('site_posts')->where('id', $id)->delete();
        self::forgetImage($post->image_path);
        $this->audit('website.post_deleted', 'site_post', $id, ['title' => $post->title]);

        return back()->with('website_tab', 'bai-viet')->with('success', 'Đã xóa bài "'.$post->title.'".');
    }

    public function moderateReview(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['status' => 'required|in:approved,hidden'], self::MESSAGES, self::ATTRIBUTES);
        abort_unless(DB::table('reviews')->where('id', $id)->exists(), 404);
        DB::table('reviews')->where('id', $id)->update(['status' => $data['status'], 'moderated_by' => Auth::id(), 'updated_at' => now()]);
        $this->audit('review.'.$data['status'], 'review', $id);

        return back()->with('website_tab', 'danh-gia')->with('success', $data['status'] === 'approved'
            ? 'Đã duyệt đánh giá. Đánh giá đã hiện trên website.'
            : 'Đã ẩn đánh giá khỏi website.');
    }

    public function handleMessage(int $id): RedirectResponse
    {
        $this->role(['owner']);
        abort_unless(DB::table('contact_messages')->where('id', $id)->exists(), 404);
        DB::table('contact_messages')->where('id', $id)->update(['status' => 'handled', 'handled_by' => Auth::id(), 'handled_at' => now(), 'updated_at' => now()]);
        $this->audit('contact.handled', 'contact_message', $id);

        return back()->with('website_tab', 'lien-he')->with('success', 'Đã đánh dấu tin nhắn là đã xử lý.');
    }

    /**
     * Rules of the content form, with the holiday list checked by closedDates().
     *
     * @return array<string, mixed>
     */
    private function contentRules(): array
    {
        return self::CONTENT_RULES + [
            'closed_dates' => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail): void {
                self::closedDates((string) $value, $error);
                if ($error !== null) {
                    $fail($error);
                }
            }],
        ];
    }

    /**
     * Holiday dates typed by the owner as "dd/mm/yyyy", separated by commas or new lines, with ranges written
     * "dd/mm/yyyy - dd/mm/yyyy" (SRS A01.11). Returns the dates from today on as sorted Y-m-d strings;
     * $error explains the first part that could not be read.
     *
     * @return list<string>
     */
    private static function closedDates(string $text, ?string &$error = null): array
    {
        $error = null;
        $today = now()->toDateString();
        $dates = [];
        foreach (preg_split('/[,;\r\n]+/', $text) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $bounds = preg_split('/\s*(?:-|–|—|đến)\s*/u', $part) ?: [];
            $from = self::day($bounds[0] ?? '');
            $to = match (count($bounds)) {
                1 => $from,
                2 => self::day($bounds[1]),
                default => null,
            };
            if ($from === null || $to === null) {
                $error = 'Không đọc được ngày nghỉ "'.Str::limit($part, 40).'". Ghi theo dạng ngày/tháng/năm, ví dụ 01/01/2027 hoặc 28/01/2027 - 02/02/2027.';

                return [];
            }
            if ($to->lessThan($from) || $from->diffInDays($to) > self::MAX_CLOSED_RANGE_DAYS) {
                $error = 'Khoảng ngày nghỉ "'.Str::limit($part, 40).'" cần ngày bắt đầu trước ngày kết thúc và dài tối đa '.self::MAX_CLOSED_RANGE_DAYS.' ngày.';

                return [];
            }
            for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                if ($day->toDateString() >= $today) {
                    $dates[$day->toDateString()] = true;
                }
            }
        }
        if (count($dates) > self::MAX_CLOSED_DATES) {
            $error = 'Chỉ ghi được tối đa '.self::MAX_CLOSED_DATES.' ngày nghỉ sắp tới.';

            return [];
        }
        $dates = array_keys($dates);
        sort($dates);

        return $dates;
    }

    /**
     * A date typed as d/m/yyyy, or null when it is not a real date.
     */
    private static function day(string $text): ?CarbonImmutable
    {
        if (! preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim($text), $match) || ! checkdate((int) $match[2], (int) $match[1], (int) $match[3])) {
            return null;
        }

        return CarbonImmutable::create((int) $match[3], (int) $match[2], (int) $match[1])->startOfDay();
    }

    /**
     * Upcoming holiday dates written back for the form: "dd/mm/yyyy", consecutive days joined into ranges.
     */
    private static function closedDatesText(string $stored): string
    {
        $today = now()->toDateString();
        $days = collect(explode(',', $stored))->map(fn ($date) => trim($date))
            ->filter(fn ($date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date >= $today)
            ->unique()->sort()->values()
            ->map(fn ($date) => CarbonImmutable::parse($date));
        $ranges = [];
        foreach ($days as $day) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1]->addDay()->isSameDay($day)) {
                $ranges[$last][1] = $day;
            } else {
                $ranges[] = [$day, $day];
            }
        }

        return collect($ranges)->map(fn ($range) => $range[0]->isSameDay($range[1])
            ? $range[0]->format('d/m/Y')
            : $range[0]->format('d/m/Y').' - '.$range[1]->format('d/m/Y'))->implode(', ');
    }

    /**
     * Trimmed text, or null when empty.
     */
    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Store an uploaded website photo on the public disk and return the path saved in the database.
     */
    private static function storeImage(UploadedFile $file): string
    {
        $stored = Storage::disk('public')->putFile('site', $file);
        abort_unless(is_string($stored) && $stored !== '', 422, 'Không lưu được ảnh lên máy chủ. Vui lòng thử lại.');

        return 'storage/'.$stored;
    }

    /**
     * Delete a photo uploaded from this screen. Anything outside storage/site (bundled or shared images) is left alone.
     */
    private static function forgetImage(?string $path): void
    {
        if ($path && str_starts_with($path, 'storage/site/') && ! str_contains($path, '..')) {
            Storage::disk('public')->delete(substr($path, strlen('storage/')));
        }
    }
}
