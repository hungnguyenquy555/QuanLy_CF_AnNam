<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D01_Category\CategoryService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Controller quản lý danh mục sản phẩm (D01.01..D01.10).
 */
class D01_CategoryController extends DomainController
{
    public function __construct(
        private readonly CategoryService $categories,
    ) {}

    /**
     * D01.09: Danh sách & tìm kiếm danh mục sản phẩm.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requirePermission('catalog.view');

        $data = $this->categories->list($request->only(['q', 'status', 'featured', 'channel', 'parent_id']));

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $data['categories']->values(),
                'stats' => $data['stats'],
                'channels' => CategoryService::AVAILABLE_CHANNELS,
            ]);
        }

        return view('admin.d01.index', [
            'categories' => $data['categories'],
            'allCategories' => $data['allCategories'],
            'stats' => $data['stats'],
            'filters' => $data['filters'],
            'availableChannels' => CategoryService::AVAILABLE_CHANNELS,
        ]);
    }

    /**
     * Form chỉnh sửa chi tiết danh mục (D01.02, D01.05, D01.06, D01.10).
     */
    public function edit(int $id): View
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $category = $this->categories->findOrFail($id);
        $eligibleParents = $this->categories->eligibleParents($id);

        return view('admin.d01.edit', [
            'category' => $category,
            'eligibleParents' => $eligibleParents,
            'availableChannels' => CategoryService::AVAILABLE_CHANNELS,
        ]);
    }

    /**
     * D01.01: Thêm danh mục sản phẩm mới.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $rawKey = $request->header('Idempotency-Key') ?: $request->input('request_key');
        $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;

        $isReplayCandidate = $idempotencyKey !== null && DB::table('idempotency_records')
            ->where('scope', 'd01.category.create')
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        $validated = $this->validateCategory($request, ignoreUnique: $isReplayCandidate);

        $category = $this->categories->create(
            data: $validated,
            image: $request->file('image'),
            idempotencyKey: $idempotencyKey,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã thêm danh mục '.$category->name.'.',
                'data' => $category,
            ], 201);
        }

        return redirect()->route('d01.index')->with('success', 'Đã thêm danh mục '.$category->name.'.');
    }

    /**
     * D01.02: Chỉnh sửa thông tin danh mục, giữ khóa liên kết món.
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $validated = $this->validateCategory($request, $id);
        $removeImage = $request->boolean('remove_image');

        $category = $this->categories->update(
            id: $id,
            data: $validated,
            image: $request->file('image'),
            removeImage: $removeImage,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật danh mục '.$category->name.'.',
                'data' => $category,
            ]);
        }

        return redirect()->route('d01.index')->with('success', 'Đã cập nhật danh mục '.$category->name.'.');
    }

    /**
     * D01.03: Xóa danh mục khi chưa phát sinh món hoặc danh mục con tham chiếu.
     */
    public function destroy(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $this->categories->delete($id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa danh mục thành công.']);
        }

        return redirect()->route('d01.index')->with('success', 'Đã xóa danh mục thành công.');
    }

    /**
     * D01.04: Ẩn hoặc hiện danh mục.
     */
    public function toggleActive(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $active = $request->has('active') ? $request->boolean('active') : null;
        $category = $this->categories->toggleActive($id, $active);
        $message = $category->active
            ? 'Đã hiển thị danh mục '.$category->name.'.'
            : 'Đã ẩn danh mục '.$category->name.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $category]);
        }

        return back()->with('success', $message);
    }

    /**
     * D01.08: Thiết lập danh mục nổi bật cho trang chủ.
     */
    public function toggleFeatured(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $featured = $request->has('is_featured') ? $request->boolean('is_featured') : null;
        $category = $this->categories->toggleFeatured($id, $featured);
        $message = $category->is_featured
            ? 'Đã đánh dấu nổi bật danh mục '.$category->name.'.'
            : 'Đã bỏ nổi bật danh mục '.$category->name.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $category]);
        }

        return back()->with('success', $message);
    }

    /**
     * D01.10: Thiết lập kênh bán hàng cho danh mục.
     */
    public function updateChannels(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = Validator::make($request->all(), [
            'channels' => ['nullable', 'array'],
            'channels.*' => ['string', Rule::in(array_keys(CategoryService::AVAILABLE_CHANNELS))],
        ], [
            'channels.array' => 'Danh sách kênh bán hàng không hợp lệ.',
            'channels.*.string' => 'Kênh bán hàng được chọn không hợp lệ.',
            'channels.*.in' => 'Kênh bán hàng được chọn không hợp lệ.',
        ])->validate();

        $category = $this->categories->updateChannels($id, $data['channels'] ?? []);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật kênh bán hàng cho danh mục '.$category->name.'.',
                'data' => $category,
            ]);
        }

        return back()->with('success', 'Đã cập nhật kênh bán hàng cho danh mục '.$category->name.'.');
    }

    /**
     * D01.05: Cập nhật danh mục cha, chặn vòng lặp.
     */
    public function updateParent(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = Validator::make($request->all(), [
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
        ], [
            'parent_id.integer' => 'Danh mục cha không hợp lệ.',
            'parent_id.exists' => 'Danh mục cha được chọn không tồn tại.',
        ])->validate();

        $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;
        $category = $this->categories->updateParent($id, $parentId);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật cấu trúc cha - con cho danh mục '.$category->name.'.',
                'data' => $category,
            ]);
        }

        return back()->with('success', 'Đã cập nhật cấu trúc cha - con cho danh mục '.$category->name.'.');
    }

    /**
     * D01.07: Sắp xếp thứ tự hiển thị không xung đột.
     */
    public function reorder(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        if ($request->has('ordered_ids')) {
            $data = Validator::make($request->all(), [
                'ordered_ids' => ['required', 'array', 'min:1'],
                'ordered_ids.*' => ['integer', 'exists:categories,id'],
            ], [
                'ordered_ids.required' => 'Vui lòng cung cấp danh sách thứ tự danh mục.',
                'ordered_ids.array' => 'Danh sách thứ tự danh mục không hợp lệ.',
                'ordered_ids.*.integer' => 'Mã danh mục trong danh sách thứ tự không hợp lệ.',
                'ordered_ids.*.exists' => 'Có danh mục không tồn tại trong danh sách.',
            ])->validate();

            $this->categories->reorder($data['ordered_ids'], asOrderedIds: true);
        } else {
            $data = Validator::make($request->all(), [
                'orders' => ['required', 'array', 'min:1'],
                'orders.*' => ['required', 'integer', 'min:0', 'max:100000'],
            ], [
                'orders.required' => 'Vui lòng nhập thứ tự hiển thị cần lưu.',
                'orders.*.integer' => 'Thứ tự hiển thị phải là số nguyên.',
                'orders.*.min' => 'Thứ tự hiển thị không được nhỏ hơn 0.',
                'orders.*.max' => 'Thứ tự hiển thị không được vượt quá 100000.',
                'orders.*.required' => 'Vui lòng nhập thứ tự hiển thị cho từng danh mục.',
                'orders.array' => 'Dữ liệu thứ tự hiển thị không hợp lệ.',
            ])->validate();

            $this->categories->reorder($data['orders'], asOrderedIds: false);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu thứ tự hiển thị danh mục không xung đột.']);
        }

        return back()->with('success', 'Đã lưu thứ tự hiển thị danh mục.');
    }

    /**
     * Chuẩn hóa và kiểm tra dữ liệu tạo/cập nhật danh mục.
     *
     * @return array<string, mixed>
     */
    private function validateCategory(Request $request, ?int $ignoreId = null, bool $ignoreUnique = false): array
    {
        $input = $request->all();
        if (isset($input['name'])) {
            $input['name'] = trim((string) $input['name']);
        }
        if (array_key_exists('code', $input)) {
            $trimmedCode = trim((string) $input['code']);
            $input['code'] = $trimmedCode !== '' ? mb_strtoupper($trimmedCode) : null;
        }
        if (array_key_exists('slug', $input)) {
            $trimmedSlug = trim((string) $input['slug']);
            $input['slug'] = $trimmedSlug !== '' ? Str::slug($trimmedSlug) : null;
        }
        if (array_key_exists('parent_id', $input) && $input['parent_id'] === '') {
            $input['parent_id'] = null;
        }

        if ($request->boolean('channels_present') && ! $request->has('channels')) {
            $input['channels'] = [];
        }

        $nameRules = ['required', 'string', 'max:80'];
        $codeRules = ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'];
        $slugRules = ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/'];

        if (! $ignoreUnique) {
            $nameRules[] = Rule::unique('categories', 'name')->ignore($ignoreId);
            $codeRules[] = Rule::unique('categories', 'code')->ignore($ignoreId);
            $slugRules[] = Rule::unique('categories', 'slug')->ignore($ignoreId);
        }

        $rules = [
            'name' => $nameRules,
            'code' => $codeRules,
            'slug' => $slugRules,
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'icon' => ['nullable', 'string', 'max:16'],
            'description' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'image_alt' => ['nullable', 'string', 'max:160'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'active' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['string', Rule::in(array_keys(CategoryService::AVAILABLE_CHANNELS))],
        ];

        $messages = [
            'name.required' => 'Vui lòng nhập tên danh mục.',
            'name.string' => 'Tên danh mục không hợp lệ.',
            'name.max' => 'Tên danh mục không được vượt quá 80 ký tự.',
            'name.unique' => 'Tên danh mục đã tồn tại.',
            'code.string' => 'Mã danh mục không hợp lệ.',
            'code.max' => 'Mã danh mục không được vượt quá 40 ký tự.',
            'code.unique' => 'Mã danh mục đã tồn tại.',
            'slug.string' => 'Slug danh mục không hợp lệ.',
            'slug.max' => 'Slug danh mục không được vượt quá 120 ký tự.',
            'parent_id.integer' => 'Danh mục cha không hợp lệ.',
            'icon.string' => 'Biểu tượng không hợp lệ.',
            'icon.max' => 'Biểu tượng không được vượt quá 16 ký tự.',
            'description.string' => 'Mô tả danh mục không hợp lệ.',
            'description.max' => 'Mô tả danh mục không được vượt quá 255 ký tự.',
            'image.uploaded' => 'Không tải được ảnh danh mục, vui lòng thử lại.',
            'image_alt.string' => 'Mô tả ảnh không hợp lệ.',
            'image_alt.max' => 'Mô tả ảnh (alt text) không được vượt quá 160 ký tự.',
            'sort_order.integer' => 'Thứ tự hiển thị phải là số nguyên.',
            'sort_order.min' => 'Thứ tự hiển thị không được nhỏ hơn 0.',
            'sort_order.max' => 'Thứ tự hiển thị không được vượt quá 100000.',
            'active.boolean' => 'Trạng thái hiển thị không hợp lệ.',
            'is_featured.boolean' => 'Trạng thái nổi bật không hợp lệ.',
            'channels.array' => 'Danh sách kênh bán hàng không hợp lệ.',
            'channels.*.string' => 'Kênh bán hàng không hợp lệ.',
            'code.regex' => 'Mã danh mục chỉ gồm chữ, số, dấu gạch ngang (-) hoặc gạch dưới (_).',
            'slug.unique' => 'Slug danh mục đã tồn tại.',
            'slug.regex' => 'Slug danh mục chỉ gồm chữ thường không dấu, số và dấu gạch ngang (-).',
            'parent_id.exists' => 'Danh mục cha không tồn tại.',
            'image.image' => 'Tệp tải lên phải là hình ảnh.',
            'image.mimes' => 'Ảnh danh mục chỉ hỗ trợ định dạng JPG, PNG hoặc WebP.',
            'image.max' => 'Ảnh danh mục không được vượt quá 4MB.',
            'channels.*.in' => 'Kênh bán hàng không hợp lệ.',
        ];

        $validated = Validator::make($input, $rules, $messages)->validate();

        // Giữ nguyên semantics Boolean từ checkbox HTML khi form sửa có gửi marker hoặc gọi API.
        if ($request->boolean('form_submitted')) {
            $validated['active'] = $request->boolean('active');
            $validated['is_featured'] = $request->boolean('is_featured');
        }

        return $validated;
    }
}
