<?php

namespace App\Domains\Management\Services\D01_Category;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Nghiệp vụ quản lý danh mục sản phẩm (D01.01..D01.10).
 */
final class CategoryService
{
    /**
     * Danh sách kênh bán hàng chuẩn áp dụng cho danh mục (D01.10).
     *
     * @var array<string, string>
     */
    public const AVAILABLE_CHANNELS = [
        'pos' => 'Tại quầy (POS)',
        'dine_in' => 'Tại bàn / QR',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng',
        'web' => 'Website',
    ];

    /**
     * Lấy danh sách danh mục kèm bộ lọc tìm kiếm (D01.09) và thống kê tham chiếu.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     categories: Collection<int, object>,
     *     allCategories: Collection<int, object>,
     *     stats: array{total: int, active: int, hidden: int, featured: int},
     *     filters: array<string, string>
     * }
     */
    public function list(array $filters = []): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $status = (string) ($filters['status'] ?? '');
        $featured = (string) ($filters['featured'] ?? '');
        $channel = trim((string) ($filters['channel'] ?? ''));
        $parentFilter = trim((string) ($filters['parent_id'] ?? ''));

        $productCounts = DB::table('products')
            ->whereNotNull('category_id')
            ->selectRaw('category_id, COUNT(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        $childCounts = DB::table('categories')
            ->whereNotNull('parent_id')
            ->selectRaw('parent_id, COUNT(*) as total')
            ->groupBy('parent_id')
            ->pluck('total', 'parent_id');

        $rawAll = DB::table('categories')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $byId = $rawAll->keyBy('id');

        $allCategories = $rawAll->map(function (object $row) use ($byId, $productCounts, $childCounts): object {
            return $this->hydrateRow($row, $byId, $productCounts, $childCounts);
        });

        $stats = [
            'total' => $allCategories->count(),
            'active' => $allCategories->where('active', true)->count(),
            'hidden' => $allCategories->where('active', false)->count(),
            'featured' => $allCategories->where('is_featured', true)->count(),
        ];

        $filtered = $allCategories->filter(function (object $cat) use ($q, $status, $featured, $channel, $parentFilter): bool {
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $haystack = mb_strtolower($cat->name.' '.($cat->code ?? '').' '.($cat->slug ?? ''));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            if ($status === 'active' && ! $cat->active) {
                return false;
            }
            if ($status === 'inactive' && $cat->active) {
                return false;
            }

            if ($featured === '1' && ! $cat->is_featured) {
                return false;
            }
            if ($featured === '0' && $cat->is_featured) {
                return false;
            }

            if ($channel !== '') {
                if ($channel === 'none') {
                    if ($cat->channels_list !== []) {
                        return false;
                    }
                } elseif (! in_array($channel, $cat->channels_list, true)) {
                    return false;
                }
            }

            if ($parentFilter === 'root' && $cat->parent_id !== null) {
                return false;
            }
            if ($parentFilter !== '' && $parentFilter !== 'root' && (string) $cat->parent_id !== $parentFilter) {
                return false;
            }

            return true;
        })->values();

        return [
            'categories' => $filtered,
            'allCategories' => $allCategories,
            'stats' => $stats,
            'filters' => [
                'q' => $q,
                'status' => $status,
                'featured' => $featured,
                'channel' => $channel,
                'parent_id' => $parentFilter,
            ],
        ];
    }

    public function findOrFail(int $id): object
    {
        $row = DB::table('categories')->find($id);
        abort_unless($row !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $rawAll = DB::table('categories')->get()->keyBy('id');
        $productCounts = DB::table('products')
            ->where('category_id', $id)
            ->selectRaw('category_id, COUNT(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');
        $childCounts = DB::table('categories')
            ->where('parent_id', $id)
            ->selectRaw('parent_id, COUNT(*) as total')
            ->groupBy('parent_id')
            ->pluck('total', 'parent_id');

        return $this->hydrateRow($row, $rawAll, $productCounts, $childCounts);
    }

    /**
     * Lấy danh sách danh mục có thể chọn làm cha cho $categoryId (loại trừ chính nó và con cháu để tránh vòng lặp).
     *
     * @return Collection<int, object>
     */
    public function eligibleParents(?int $categoryId = null): Collection
    {
        $all = DB::table('categories')->orderBy('sort_order')->orderBy('id')->get();
        if ($categoryId === null) {
            return $all;
        }

        $excluded = [$categoryId => true];
        $childrenByParent = $all->groupBy('parent_id');
        $queue = [$categoryId];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($childrenByParent->get($current, collect()) as $child) {
                if (! isset($excluded[$child->id])) {
                    $excluded[$child->id] = true;
                    $queue[] = (int) $child->id;
                }
            }
        }

        return $all->reject(fn (object $row): bool => isset($excluded[$row->id]))->values();
    }

    /**
     * D01.01: Thêm danh mục mới.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?UploadedFile $image = null, ?string $idempotencyKey = null): object
    {
        $name = trim((string) $data['name']);
        $parentId = isset($data['parent_id']) && $data['parent_id'] !== '' ? (int) $data['parent_id'] : null;
        $this->assertValidParent(null, $parentId);

        $rawCode = isset($data['code']) ? trim((string) $data['code']) : '';
        $rawSlug = isset($data['slug']) ? trim((string) $data['slug']) : '';

        $payload = [
            'name' => $name,
            'code' => $rawCode !== '' ? mb_strtoupper($rawCode) : null,
            'slug' => $rawSlug !== '' ? Str::slug($rawSlug) : null,
            'parent_id' => $parentId,
            'icon' => isset($data['icon']) && trim((string) $data['icon']) !== '' ? trim((string) $data['icon']) : null,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'image_alt' => isset($data['image_alt']) && trim((string) $data['image_alt']) !== '' ? trim((string) $data['image_alt']) : null,
            'sort_order' => isset($data['sort_order']) && $data['sort_order'] !== '' ? (int) $data['sort_order'] : null,
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
            'is_featured' => array_key_exists('is_featured', $data) ? (bool) $data['is_featured'] : false,
            'channels' => $this->normalizeChannels($data['channels'] ?? null, defaultAll: ! array_key_exists('channels', $data)),
        ];

        $execute = function () use ($payload, $image): array {
            $slug = $payload['slug'] ?: $this->generateUniqueSlug($payload['name']);
            $code = $payload['code'] ?: $this->generateUniqueCode($payload['name']);
            $sortOrder = $payload['sort_order'] ?? ((int) DB::table('categories')->max('sort_order') + 1);
            $imagePath = $image ? $this->storeImage($image) : null;

            try {
                $id = DB::transaction(function () use ($payload, $slug, $code, $sortOrder, $imagePath): int {
                    $shifted = $this->makeRoomForSortOrder($sortOrder);

                    return $this->insertCategory($payload, $slug, $code, $sortOrder, $imagePath, $shifted);
                });
            } catch (\Throwable $exception) {
                $this->forgetImage($imagePath);

                throw $exception;
            }

            return [
                'resource_type' => 'category',
                'resource_id' => $id,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                scope: 'd01.category.create',
                key: $idempotencyKey,
                payload: $payload,
                callback: $execute,
            );

            return $this->findOrFail((int) $result['resource_id']);
        }

        $result = $execute();

        return $this->findOrFail((int) $result['resource_id']);
    }

    /**
     * Ghi bản ghi danh mục mới và audit (gọi bên trong DB::transaction()).
     *
     * @param  array<string, mixed>  $payload
     */
    private function insertCategory(array $payload, string $slug, string $code, int $sortOrder, ?string $imagePath, int $shifted): int
    {
        $id = (int) DB::table('categories')->insertGetId([
            'code' => $code,
            'slug' => $slug,
            'parent_id' => $payload['parent_id'],
            'name' => $payload['name'],
            'icon' => $payload['icon'],
            'description' => $payload['description'],
            'image_path' => $imagePath,
            'image_alt' => $payload['image_alt'],
            'sort_order' => $sortOrder,
            'active' => $payload['active'],
            'is_featured' => $payload['is_featured'],
            'channels' => json_encode($payload['channels'], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditService::record(
            action: 'category.created',
            subjectType: 'category',
            subjectId: $id,
            details: [
                'name' => $payload['name'],
                'code' => $code,
                'slug' => $slug,
                'channels' => $payload['channels'],
                'sort_order_shifted' => $shifted,
            ],
            after: [
                'id' => $id,
                'name' => $payload['name'],
                'code' => $code,
                'slug' => $slug,
                'parent_id' => $payload['parent_id'],
                'sort_order' => $sortOrder,
                'active' => $payload['active'],
                'is_featured' => $payload['is_featured'],
            ],
            branchId: RbacService::defaultBranchId(),
        );

        return $id;
    }

    /**
     * D01.07: Giữ thứ tự hiển thị không xung đột khi gán một vị trí cụ thể.
     * Nếu vị trí đã có danh mục khác, dời các danh mục từ vị trí đó trở xuống thêm 1 (giữ thứ tự tương đối).
     * Phải gọi bên trong DB::transaction(). Trả về số danh mục bị dời.
     */
    private function makeRoomForSortOrder(int $position, ?int $exceptId = null): int
    {
        $collides = DB::table('categories')
            ->where('sort_order', $position)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();

        if (! $collides) {
            return 0;
        }

        return DB::table('categories')
            ->where('sort_order', '>=', $position)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->update([
                'sort_order' => DB::raw('sort_order + 1'),
                'updated_at' => now(),
            ]);
    }

    /**
     * D01.02: Chỉnh sửa danh mục và đồng bộ tên hiển thị sang bảng products (giữ khóa category_id).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, ?UploadedFile $image = null, bool $removeImage = false): object
    {
        $existing = DB::table('categories')->find($id);
        abort_unless($existing !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $name = trim((string) $data['name']);
        $parentId = array_key_exists('parent_id', $data)
            ? ($data['parent_id'] !== null && $data['parent_id'] !== '' ? (int) $data['parent_id'] : null)
            : ($existing->parent_id !== null ? (int) $existing->parent_id : null);

        $this->assertValidParent($id, $parentId);

        $rawCode = array_key_exists('code', $data) ? trim((string) $data['code']) : (string) ($existing->code ?? '');
        $code = $rawCode !== '' ? mb_strtoupper($rawCode) : $this->generateUniqueCode($name, $id);

        $rawSlug = array_key_exists('slug', $data) ? trim((string) $data['slug']) : (string) ($existing->slug ?? '');
        $slug = $rawSlug !== '' ? Str::slug($rawSlug) : $this->generateUniqueSlug($name, $id);
        if ($slug === '') {
            $slug = $this->generateUniqueSlug($name, $id);
        }

        $sortOrder = array_key_exists('sort_order', $data) && $data['sort_order'] !== '' && $data['sort_order'] !== null
            ? (int) $data['sort_order']
            : (int) $existing->sort_order;

        $icon = array_key_exists('icon', $data)
            ? (trim((string) $data['icon']) !== '' ? trim((string) $data['icon']) : null)
            : $existing->icon;

        $description = array_key_exists('description', $data)
            ? (trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null)
            : $existing->description;

        $imageAlt = array_key_exists('image_alt', $data)
            ? (trim((string) $data['image_alt']) !== '' ? trim((string) $data['image_alt']) : null)
            : $existing->image_alt;

        $active = array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $existing->active;
        $isFeatured = array_key_exists('is_featured', $data) ? (bool) $data['is_featured'] : (bool) $existing->is_featured;
        $channels = array_key_exists('channels', $data)
            ? $this->normalizeChannels($data['channels'], defaultAll: false)
            : $this->decodeChannels($existing->channels);

        $oldImage = $existing->image_path;
        $newImage = $oldImage;
        if ($image !== null) {
            $newImage = $this->storeImage($image);
        } elseif ($removeImage) {
            $newImage = null;
        }

        $updatePayload = [
            'code' => $code,
            'slug' => $slug,
            'parent_id' => $parentId,
            'name' => $name,
            'icon' => $icon,
            'description' => $description,
            'image_path' => $newImage,
            'image_alt' => $imageAlt,
            'sort_order' => $sortOrder,
            'active' => $active,
            'is_featured' => $isFeatured,
            'channels' => json_encode($channels, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ];

        try {
            DB::transaction(function () use ($id, $existing, $updatePayload, $name, $sortOrder): void {
                $shifted = $sortOrder !== (int) $existing->sort_order
                    ? $this->makeRoomForSortOrder($sortOrder, $id)
                    : 0;

                DB::table('categories')->where('id', $id)->update($updatePayload);

                // Giữ khóa category_id trên products, chỉ đồng bộ nhãn cache category.
                if ($existing->name !== $name) {
                    DB::table('products')
                        ->where('category_id', $id)
                        ->update(['category' => $name, 'updated_at' => now()]);
                }

                $diff = AuditService::diff($existing, $updatePayload);
                AuditService::record(
                    action: 'category.updated',
                    subjectType: 'category',
                    subjectId: $id,
                    details: [
                        'changes' => $diff,
                        'sort_order_shifted' => $shifted,
                    ],
                    before: (array) $existing,
                    after: ['id' => $id] + $updatePayload,
                    branchId: RbacService::defaultBranchId(),
                );
            });
        } catch (\Throwable $exception) {
            if ($image !== null) {
                $this->forgetImage($newImage);
            }

            throw $exception;
        }

        if ($oldImage !== $newImage) {
            $this->forgetImage($oldImage);
        }

        return $this->findOrFail($id);
    }

    /**
     * D01.03: Xóa danh mục chưa phát sinh nghiệp vụ (không có sản phẩm hoặc danh mục con tham chiếu).
     */
    public function delete(int $id): void
    {
        $category = DB::table('categories')->find($id);
        abort_unless($category !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $productCount = DB::table('products')
            ->where(fn ($q) => $q->where('category_id', $id)->orWhere('category', $category->name))
            ->count();
        abort_if(
            $productCount > 0,
            409,
            "Danh mục đang có {$productCount} sản phẩm tham chiếu. Hãy chuyển món sang danh mục khác hoặc ẩn danh mục thay vì xóa."
        );

        $childCount = DB::table('categories')->where('parent_id', $id)->count();
        abort_if(
            $childCount > 0,
            409,
            "Danh mục đang có {$childCount} danh mục con. Hãy gỡ liên kết danh mục con trước khi xóa."
        );

        DB::transaction(function () use ($id, $category): void {
            DB::table('categories')->where('id', $id)->delete();

            AuditService::record(
                action: 'category.deleted',
                subjectType: 'category',
                subjectId: $id,
                details: ['name' => $category->name, 'code' => $category->code],
                before: (array) $category,
                branchId: RbacService::defaultBranchId(),
            );
        });

        $this->forgetImage($category->image_path);
    }

    /**
     * D01.04: Ẩn hoặc hiện danh mục (giữ nguyên lịch sử và sản phẩm).
     */
    public function toggleActive(int $id, ?bool $active = null): object
    {
        $existing = DB::table('categories')->find($id);
        abort_unless($existing !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $nextActive = $active ?? ! (bool) $existing->active;

        DB::transaction(function () use ($id, $existing, $nextActive): void {
            DB::table('categories')->where('id', $id)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'category.visibility_changed',
                subjectType: 'category',
                subjectId: $id,
                details: ['from' => (bool) $existing->active, 'to' => $nextActive],
                branchId: RbacService::defaultBranchId(),
            );
        });

        return $this->findOrFail($id);
    }

    /**
     * D01.08: Thiết lập danh mục nổi bật cho trang chủ.
     */
    public function toggleFeatured(int $id, ?bool $featured = null): object
    {
        $existing = DB::table('categories')->find($id);
        abort_unless($existing !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $nextFeatured = $featured ?? ! (bool) $existing->is_featured;

        DB::transaction(function () use ($id, $existing, $nextFeatured): void {
            DB::table('categories')->where('id', $id)->update([
                'is_featured' => $nextFeatured,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'category.featured_changed',
                subjectType: 'category',
                subjectId: $id,
                details: ['from' => (bool) $existing->is_featured, 'to' => $nextFeatured],
                branchId: RbacService::defaultBranchId(),
            );
        });

        return $this->findOrFail($id);
    }

    /**
     * D01.10: Thiết lập kênh bán hàng công khai cho danh mục.
     *
     * @param  array<int, string>  $channels
     */
    public function updateChannels(int $id, array $channels): object
    {
        $existing = DB::table('categories')->find($id);
        abort_unless($existing !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $normalized = $this->normalizeChannels($channels, defaultAll: false);

        DB::transaction(function () use ($id, $existing, $normalized): void {
            DB::table('categories')->where('id', $id)->update([
                'channels' => json_encode($normalized, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'category.channels_updated',
                subjectType: 'category',
                subjectId: $id,
                details: [
                    'from' => $this->decodeChannels($existing->channels),
                    'to' => $normalized,
                ],
                branchId: RbacService::defaultBranchId(),
            );
        });

        return $this->findOrFail($id);
    }

    /**
     * D01.05: Cập nhật danh mục cha với kiểm tra chống vòng lặp.
     */
    public function updateParent(int $id, ?int $parentId): object
    {
        $existing = DB::table('categories')->find($id);
        abort_unless($existing !== null, 404, 'Không tìm thấy danh mục sản phẩm.');

        $this->assertValidParent($id, $parentId);

        DB::transaction(function () use ($id, $existing, $parentId): void {
            DB::table('categories')->where('id', $id)->update([
                'parent_id' => $parentId,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'category.parent_updated',
                subjectType: 'category',
                subjectId: $id,
                details: ['from' => $existing->parent_id, 'to' => $parentId],
                branchId: RbacService::defaultBranchId(),
            );
        });

        return $this->findOrFail($id);
    }

    /**
     * D01.07: Lưu thứ tự hiển thị hàng loạt không xung đột.
     *
     * @param  array<int|string, mixed>  $orders  Map [category_id => sort_order] hoặc list ordered_ids
     */
    public function reorder(array $orders, bool $asOrderedIds = false): void
    {
        $allIds = DB::table('categories')->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
        if ($allIds === []) {
            return;
        }

        if ($asOrderedIds) {
            $cleanIds = array_values(array_unique(array_map('intval', $orders)));
            foreach ($cleanIds as $catId) {
                abort_unless(in_array($catId, $allIds, true), 422, 'Danh mục không tồn tại.');
            }
            $remaining = array_values(array_diff($allIds, $cleanIds));
            $finalSequence = array_merge($cleanIds, $remaining);
        } else {
            $parsed = [];
            foreach ($orders as $catId => $position) {
                $idInt = (int) $catId;
                abort_unless(in_array($idInt, $allIds, true), 422, 'Danh mục không tồn tại.');
                abort_if(! is_numeric($position) || (int) $position < 0, 422, 'Thứ tự hiển thị phải là số nguyên không âm.');
                $parsed[$idInt] = (int) $position;
            }

            // Chặn xung đột trùng số thứ tự trong cùng yêu cầu sắp xếp.
            abort_if(
                count(array_unique(array_values($parsed))) !== count($parsed),
                422,
                'Thứ tự hiển thị bị trùng nhau. Vui lòng gán thứ tự khác nhau để tránh xung đột.'
            );

            $existingOrders = DB::table('categories')->pluck('sort_order', 'id')->all();
            $sortable = [];
            foreach ($allIds as $idInt) {
                $sortable[] = [
                    'id' => $idInt,
                    'primary' => $parsed[$idInt] ?? (int) ($existingOrders[$idInt] ?? 0),
                    'explicit' => array_key_exists($idInt, $parsed) ? 0 : 1,
                ];
            }

            usort($sortable, static function (array $a, array $b): int {
                return [$a['primary'], $a['explicit'], $a['id']] <=> [$b['primary'], $b['explicit'], $b['id']];
            });

            $finalSequence = array_column($sortable, 'id');
        }

        DB::transaction(function () use ($finalSequence): void {
            $position = 1;
            $map = [];
            foreach ($finalSequence as $catId) {
                DB::table('categories')->where('id', $catId)->update([
                    'sort_order' => $position,
                    'updated_at' => now(),
                ]);
                $map[$catId] = $position;
                $position++;
            }

            AuditService::record(
                action: 'category.reordered',
                subjectType: 'category',
                subjectId: 0,
                details: ['order_map' => $map],
                branchId: RbacService::defaultBranchId(),
            );
        });
    }

    /**
     * D01.05: Kiểm tra gán cha hợp lệ, chặn tự làm cha hoặc tạo vòng lặp cha - con.
     */
    private function assertValidParent(?int $categoryId, ?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        $exists = DB::table('categories')->where('id', $parentId)->exists();
        abort_unless($exists, 422, 'Danh mục cha được chọn không tồn tại.');

        if ($categoryId === null) {
            return;
        }

        abort_if($categoryId === $parentId, 422, 'Danh mục không thể là danh mục cha của chính nó.');

        $cursor = $parentId;
        $visited = [];
        while ($cursor !== null) {
            abort_if($cursor === $categoryId, 422, 'Không thể gán danh mục cha vì sẽ tạo vòng lặp cha - con.');
            if (isset($visited[$cursor])) {
                abort(422, 'Phát hiện vòng lặp trong cây danh mục hiện tại.');
            }
            $visited[$cursor] = true;
            $next = DB::table('categories')->where('id', $cursor)->value('parent_id');
            $cursor = $next !== null ? (int) $next : null;
        }
    }

    /**
     * @param  mixed  $channels
     * @return list<string>
     */
    private function normalizeChannels(mixed $channels, bool $defaultAll): array
    {
        if ($channels === null) {
            return $defaultAll ? array_keys(self::AVAILABLE_CHANNELS) : [];
        }
        if (! is_array($channels)) {
            return [];
        }

        $allowed = array_keys(self::AVAILABLE_CHANNELS);
        $clean = array_values(array_unique(array_intersect($allowed, array_map('strval', $channels))));

        return $clean;
    }

    /**
     * @return list<string>
     */
    private function decodeChannels(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return array_keys(self::AVAILABLE_CHANNELS);
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    private function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'danh-muc';
        }
        $base = mb_substr($base, 0, 100);

        $candidate = $base;
        $suffix = 2;
        while ($this->columnValueExists('slug', $candidate, $ignoreId)) {
            $candidate = mb_substr($base, 0, 100 - strlen((string) $suffix) - 1).'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function generateUniqueCode(string $name, ?int $ignoreId = null): string
    {
        $slugPart = strtoupper(str_replace('-', '', Str::slug($name)));
        $prefix = $slugPart !== '' ? 'DM-'.substr($slugPart, 0, 12) : 'DM';

        $candidate = $prefix;
        $suffix = 1;
        while ($this->columnValueExists('code', $candidate, $ignoreId)) {
            $candidate = substr($prefix, 0, 32).'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function columnValueExists(string $column, string $value, ?int $ignoreId = null): bool
    {
        return DB::table('categories')
            ->where($column, $value)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    private function storeImage(UploadedFile $file): string
    {
        $stored = Storage::disk('public')->putFile('categories', $file);
        abort_unless(is_string($stored) && $stored !== '', 422, 'Không thể lưu ảnh danh mục lên máy chủ.');

        return 'storage/'.$stored;
    }

    private function forgetImage(?string $path): void
    {
        if ($path && str_starts_with($path, 'storage/categories/') && ! str_contains($path, '..')) {
            Storage::disk('public')->delete(substr($path, strlen('storage/')));
        }
    }

    /**
     * @param  Collection<int|string, object>  $byId
     * @param  Collection<int|string, int|string>  $productCounts
     * @param  Collection<int|string, int|string>  $childCounts
     */
    private function hydrateRow(object $row, Collection $byId, Collection $productCounts, Collection $childCounts): object
    {
        $clone = clone $row;
        $clone->active = (bool) ($row->active ?? true);
        $clone->is_featured = (bool) ($row->is_featured ?? false);
        $clone->channels_list = $this->decodeChannels($row->channels ?? null);
        $clone->product_count = (int) ($productCounts[$row->id] ?? 0);
        $clone->child_count = (int) ($childCounts[$row->id] ?? 0);

        $parent = $row->parent_id ? $byId->get($row->parent_id) : null;
        $clone->parent_name = $parent?->name;

        // Tính độ sâu cây cha - con (chống vòng lặp nếu dữ liệu cũ có sự cố).
        $depth = 0;
        $visited = [$row->id => true];
        $cursor = $row->parent_id;
        while ($cursor !== null && ! isset($visited[$cursor]) && $depth < 10) {
            $visited[$cursor] = true;
            $depth++;
            $cursor = $byId->get($cursor)?->parent_id;
        }
        $clone->depth = $depth;

        return $clone;
    }
}
