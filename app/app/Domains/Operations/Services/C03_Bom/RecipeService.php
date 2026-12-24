<?php

namespace App\Domains\Operations\Services\C03_Bom;

use App\Domains\Operations\Services\C02_Ingredient\IngredientService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use App\Support\DailyWarning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * C03.01..C03.10, C03.13..C03.15: versioned product recipes (BOM).
 *
 * - Every change creates a draft version in `recipe_versions` (payload json); used versions are never edited.
 * - Activating a version rewrites the live `product_recipes` lines of that variant only. Confirmed orders keep their
 *   quantities because reservations snapshot requirements at confirmation (`stock_reservations`).
 * - Quantities are integer milli-units of the ingredient base unit; waste is either already included or applied once
 *   as a factor (never both).
 */
class RecipeService
{
    public const STATUS_LABELS = [
        'draft' => 'Bản nháp',
        'scheduled' => 'Chờ hiệu lực',
        'active' => 'Đang áp dụng',
        'archived' => 'Đã thay thế',
        'legacy' => 'Lịch sử cũ',
    ];

    public const MEDIA_DISK = 'local';

    public function __construct(
        private readonly RecipeCostingService $costing,
        private readonly IngredientService $ingredients,
    ) {}

    /**
     * Products with their variants and recipe state for the index screen.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $this->applyDueVersions();

        $products = DB::table('products')->orderBy('category')->orderBy('sort_order')->orderBy('name')->get();
        $sizes = DB::table('product_sizes')->orderBy('sort_order')->orderBy('id')->get()->groupBy('product_id');
        $lineCounts = DB::table('product_recipes')
            ->select('product_id', 'product_size_id', DB::raw('count(*) as line_total'), DB::raw('max(version) as live_version'))
            ->groupBy('product_id', 'product_size_id')->get()
            ->keyBy(fn ($row) => RecipeCostingService::variantKey((int) $row->product_id, $row->product_size_id !== null ? (int) $row->product_size_id : null));
        $drafts = DB::table('recipe_versions')->get()
            ->map(fn ($row) => $this->decodeVersion($row))
            ->whereIn('status', ['draft', 'scheduled'])
            ->groupBy(fn (array $version) => RecipeCostingService::variantKey($version['product_id'], $version['product_size_id']));

        $rows = [];
        foreach ($products as $product) {
            $variants = [null];
            foreach ($sizes->get($product->id, collect()) as $size) {
                $variants[] = $size;
            }
            foreach ($variants as $size) {
                $sizeId = $size ? (int) $size->id : null;
                $key = RecipeCostingService::variantKey((int) $product->id, $sizeId);
                $live = $lineCounts->get($key);
                $rows[] = [
                    'product' => $product,
                    'size' => $size,
                    'key' => $key,
                    'line_count' => (int) ($live->line_total ?? 0),
                    'version' => $live ? (int) $live->live_version : null,
                    'pending' => $drafts->get($key, collect())->values()->all(),
                ];
            }
        }

        return [
            'variants' => $rows,
            'ingredients' => DB::table('ingredients')->orderBy('name')->get(),
            'toppings' => DB::table('product_toppings as t')->join('products as p', 'p.id', '=', 't.product_id')
                ->select('t.*', 'p.name as product_name')->orderBy('p.name')->orderBy('t.name')->get(),
            'toppingLines' => DB::table('topping_recipes')->get()->groupBy('product_topping_id'),
            'optionValues' => DB::table('option_values as v')->join('option_groups as g', 'g.id', '=', 'v.option_group_id')
                ->select('v.*', 'g.name as group_name')->orderBy('g.sort_order')->orderBy('v.sort_order')->get(),
            'semiFinished' => DB::table('ingredients')->where('is_semi_finished', true)->orderBy('name')->get(),
            'semiFormulas' => $this->costing->semiFinishedFormulas(),
            'costSnapshots' => $this->costing->costSnapshots(),
        ];
    }

    /**
     * Product detail: variants with live lines and all versions.
     *
     * @return array<string, mixed>
     */
    public function productDetail(int $productId): array
    {
        $this->applyDueVersions();

        $product = DB::table('products')->find($productId);
        abort_unless($product, 404, 'Không tìm thấy sản phẩm.');
        $sizes = DB::table('product_sizes')->where('product_id', $productId)->orderBy('sort_order')->orderBy('id')->get();
        $ingredients = DB::table('ingredients')->orderBy('name')->get()->keyBy('id');

        $versions = DB::table('recipe_versions')->where('product_id', $productId)->orderByDesc('version')->orderByDesc('id')->get()
            ->map(fn ($row) => $this->decodeVersion($row));

        $variants = [];
        foreach (array_merge([null], $sizes->all()) as $size) {
            $sizeId = $size ? (int) $size->id : null;
            $variants[] = [
                'size' => $size,
                'size_id' => $sizeId,
                'live_lines' => $this->liveLines($productId, $sizeId),
                'versions' => $versions->filter(fn (array $v) => $v['product_size_id'] === $sizeId)->values()->all(),
            ];
        }

        return [
            'product' => $product,
            'sizes' => $sizes,
            'variants' => $variants,
            'ingredients' => $ingredients,
            'toppings' => DB::table('product_toppings')->where('product_id', $productId)->orderBy('name')->get(),
            'optionValues' => DB::table('option_values as v')
                ->join('option_groups as g', 'g.id', '=', 'v.option_group_id')
                ->join('product_option_groups as pog', 'pog.option_group_id', '=', 'g.id')
                ->where('pog.product_id', $productId)
                ->select('v.*', 'g.name as group_name')->orderBy('g.sort_order')->orderBy('v.sort_order')->get(),
            'products' => DB::table('products')->orderBy('name')->get(['id', 'name']),
            'allSizes' => DB::table('product_sizes')->orderBy('product_id')->orderBy('sort_order')->get(['id', 'product_id', 'name']),
        ];
    }

    /**
     * C03.01, C03.02, C03.05, C03.06, C03.10, C03.13, C03.14: create a new draft version for a variant.
     * When no lines are supplied the draft starts from the live recipe (edit = new version).
     *
     * @param  list<array<string, mixed>>|null  $lines
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function createDraft(int $productId, ?int $sizeId, ?array $lines, array $meta = [], ?array $source = null): array
    {
        return DB::transaction(function () use ($productId, $sizeId, $lines, $meta, $source): array {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404, 'Không tìm thấy sản phẩm.');
            $this->assertSizeBelongs($productId, $sizeId);

            $openDraft = $this->variantVersions($productId, $sizeId)->first(fn (array $v) => $v['status'] === 'draft');
            abort_if($openDraft !== null, 409, 'Biến thể này đã có bản nháp v'.($openDraft['version'] ?? '').'; hãy chỉnh sửa hoặc hủy bản nháp đó trước.');

            $current = $this->currentPayload($productId, $sizeId);
            $normalized = $lines !== null ? $this->normalizeLines($lines) : $current['lines'];
            $payload = [
                'status' => 'draft',
                'lines' => $normalized,
                'steps' => array_key_exists('steps', $meta) ? $this->normalizeSteps($meta['steps']) : $current['steps'],
                'sla_seconds' => array_key_exists('sla_seconds', $meta) ? $this->nullableInt($meta['sla_seconds']) : $current['sla_seconds'],
                'station_code' => array_key_exists('station_code', $meta) ? $this->nullableString($meta['station_code']) : ($current['station_code'] ?? $product->station_code ?? null),
                'media' => $current['media'],
                'source' => $source,
                'created_by' => Auth::guard('web')->id(),
                'approved_by' => null,
                'approved_at' => null,
                'effective_at' => null,
            ];
            $version = $this->nextVersion($productId, $sizeId);
            $id = (int) DB::table('recipe_versions')->insertGetId([
                'product_id' => $productId,
                'product_size_id' => $sizeId,
                'version' => $version,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'reason' => $this->nullableString($meta['reason'] ?? null),
                'created_by' => Auth::guard('web')->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record('recipe.draft_created', 'recipe_version', $id, [
                'product_id' => $productId, 'product_size_id' => $sizeId, 'version' => $version, 'source' => $source,
            ], null, $payload, $this->nullableString($meta['reason'] ?? null), RbacService::defaultBranchId());

            return $this->findVersion($id);
        }, 3);
    }

    /**
     * C03.02: only drafts can be edited; a used / approved version is immutable.
     *
     * @param  list<array<string, mixed>>|null  $lines
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function updateDraft(int $versionId, ?array $lines, array $meta = []): array
    {
        return DB::transaction(function () use ($versionId, $lines, $meta): array {
            $row = DB::table('recipe_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');
            $version = $this->decodeVersion($row);
            abort_unless($version['status'] === 'draft', 409, 'Phiên bản đã duyệt/đã dùng không được sửa. Hãy tạo phiên bản mới.');

            $payload = $version['payload'];
            $before = $payload;
            if ($lines !== null) {
                $payload['lines'] = $this->normalizeLines($lines);
            }
            if (array_key_exists('steps', $meta)) {
                $payload['steps'] = $this->normalizeSteps($meta['steps']);
            }
            if (array_key_exists('sla_seconds', $meta)) {
                $payload['sla_seconds'] = $this->nullableInt($meta['sla_seconds']);
            }
            if (array_key_exists('station_code', $meta)) {
                $payload['station_code'] = $this->nullableString($meta['station_code']);
            }
            DB::table('recipe_versions')->where('id', $versionId)->update([
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'reason' => array_key_exists('reason', $meta) ? $this->nullableString($meta['reason']) : $row->reason,
                'updated_at' => now(),
            ]);
            AuditService::record('recipe.draft_updated', 'recipe_version', $versionId, [
                'product_id' => (int) $row->product_id, 'version' => (int) $row->version,
            ], $before, $payload, branchId: RbacService::defaultBranchId());

            return $this->findVersion($versionId);
        }, 3);
    }

    /**
     * Discard an unused draft (never an applied / archived version).
     */
    public function deleteDraft(int $versionId): void
    {
        DB::transaction(function () use ($versionId): void {
            $row = DB::table('recipe_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');
            $version = $this->decodeVersion($row);
            abort_unless($version['status'] === 'draft', 409, 'Chỉ hủy được bản nháp chưa duyệt; phiên bản đã dùng được lưu vĩnh viễn.');
            foreach ($version['payload']['media'] ?? [] as $media) {
                Storage::disk(self::MEDIA_DISK)->delete((string) ($media['path'] ?? ''));
            }
            DB::table('recipe_versions')->where('id', $versionId)->delete();
            AuditService::record('recipe.draft_deleted', 'recipe_version', $versionId, [
                'product_id' => (int) $row->product_id, 'version' => (int) $row->version,
            ], $version['payload'], null, branchId: RbacService::defaultBranchId());
        }, 3);
    }

    /**
     * C03.03: create a draft for a target variant from another product / size (live recipe or a specific version).
     *
     * @return array<string, mixed>
     */
    public function copyToDraft(int $targetProductId, ?int $targetSizeId, int $sourceProductId, ?int $sourceSizeId, ?int $sourceVersionId = null, ?string $reason = null): array
    {
        $this->assertSizeBelongs($sourceProductId, $sourceSizeId);
        if ($sourceVersionId !== null) {
            $sourceRow = DB::table('recipe_versions')->find($sourceVersionId);
            abort_unless($sourceRow, 404, 'Không tìm thấy phiên bản nguồn.');
            $source = $this->decodeVersion($sourceRow);
            $payload = $source['payload'];
            $sourceInfo = ['product_id' => $source['product_id'], 'product_size_id' => $source['product_size_id'], 'version' => $source['version']];
        } else {
            $payload = $this->currentPayload($sourceProductId, $sourceSizeId);
            $sourceInfo = ['product_id' => $sourceProductId, 'product_size_id' => $sourceSizeId, 'version' => $payload['version']];
        }
        abort_if(($payload['lines'] ?? []) === [], 422, 'Công thức nguồn chưa có nguyên liệu để sao chép.');
        abort_if($sourceProductId === $targetProductId && $sourceSizeId === $targetSizeId && $sourceVersionId === null, 422, 'Biến thể nguồn và đích trùng nhau.');

        $lines = array_map(fn (array $line): array => [
            'ingredient_id' => $line['ingredient_id'],
            'quantity' => InventoryService::milliToDecimal((int) $line['net_milli']),
            'waste_mode' => $line['waste_mode'],
            'waste_percent' => $line['waste_percent'],
            'takeaway' => $line['takeaway'],
        ], $payload['lines']);

        return $this->createDraft($targetProductId, $targetSizeId, $lines, [
            'steps' => $payload['steps'] ?? [],
            'sla_seconds' => $payload['sla_seconds'] ?? null,
            'station_code' => $payload['station_code'] ?? null,
            'reason' => $reason ?? 'Sao chép từ công thức khác',
        ], $sourceInfo);
    }

    /**
     * C03.04: approve a draft. Effective now -> becomes the live recipe; future -> scheduled.
     * Idempotent per version (double submit replays) and transactional.
     *
     * @return array<string, mixed>
     */
    public function activate(int $versionId, ?string $effectiveAt, string $idempotencyKey): array
    {
        $effective = $effectiveAt !== null && trim($effectiveAt) !== '' ? Carbon::parse($effectiveAt) : null;
        $key = $idempotencyKey !== '' ? $idempotencyKey : 'recipe-version-'.$versionId.'-activate';

        return IdempotencyService::run('c03.activate', $key, [
            'version_id' => $versionId,
            'effective_at' => $effective?->toIso8601String(),
        ], function () use ($versionId, $effective): array {
            $row = DB::table('recipe_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');
            $version = $this->decodeVersion($row);
            abort_unless(in_array($version['status'], ['draft', 'scheduled'], true), 409, 'Phiên bản này đã được áp dụng hoặc đã bị thay thế.');
            abort_if(($version['payload']['lines'] ?? []) === [], 422, 'Công thức phải có ít nhất 1 nguyên liệu trước khi duyệt.');
            $this->assertLinesUsable($version['payload']['lines']);

            $payload = $version['payload'];
            $payload['approved_by'] = Auth::guard('web')->id();
            $payload['approved_at'] = now()->toIso8601String();

            if ($effective !== null && $effective->isFuture()) {
                $payload['status'] = 'scheduled';
                $payload['effective_at'] = $effective->toIso8601String();
                DB::table('recipe_versions')->where('id', $versionId)->update([
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
                ]);
                AuditService::record('recipe.version_scheduled', 'recipe_version', $versionId, [
                    'product_id' => $version['product_id'], 'product_size_id' => $version['product_size_id'],
                    'version' => $version['version'], 'effective_at' => $payload['effective_at'],
                ], branchId: RbacService::defaultBranchId());

                return ['resource_type' => 'recipe_version', 'resource_id' => $versionId, 'status' => 'scheduled', 'version' => $version['version']];
            }

            $this->applyVersion($row, $payload);

            return ['resource_type' => 'recipe_version', 'resource_id' => $versionId, 'status' => 'active', 'version' => $version['version']];
        });
    }

    /**
     * Activate scheduled versions whose effective time has passed.
     */
    public function applyDueVersions(): int
    {
        return $this->runDueVersions()['applied'];
    }

    /**
     * Like applyDueVersions(), and also tells how many due versions could not be applied. Each version has its own
     * transaction: a broken one only leaves a warning and never holds back the others.
     *
     * @return array{applied: int, failed: int}
     */
    public function runDueVersions(): array
    {
        $result = ['applied' => 0, 'failed' => 0];
        // Status and effective time live in the json payload, so go through the table in small portions. Within one
        // variant a higher version always has a higher id, so the newest due version is applied last.
        DB::table('recipe_versions')->orderBy('id')->chunkById(200, function (Collection $rows) use (&$result): void {
            foreach ($rows as $row) {
                try {
                    $version = $this->decodeVersion($row);
                    if ($version['status'] === 'scheduled' && $version['effective_at'] !== null
                        && Carbon::parse($version['effective_at'])->lte(now()) && $this->applyDueVersion((int) $row->id)) {
                        $result['applied']++;
                    }
                } catch (Throwable $exception) {
                    $result['failed']++;
                    DailyWarning::write('c03:apply-due:'.$row->id, 'Không áp dụng được phiên bản công thức #'.$row->id.' của món #'.$row->product_id, $exception, [
                        'version_id' => (int) $row->id, 'product_id' => (int) $row->product_id,
                    ]);
                }
            }
        });

        return $result;
    }

    private function applyDueVersion(int $versionId): bool
    {
        return DB::transaction(function () use ($versionId): bool {
            $row = DB::table('recipe_versions')->where('id', $versionId)->lockForUpdate()->first();
            $version = $row ? $this->decodeVersion($row) : null;
            if ($version === null || $version['status'] !== 'scheduled') {
                return false;
            }
            // Approval already requires at least one line: without any, applying would wipe the live recipe.
            abort_if($version['payload']['lines'] === [], 422, 'Phiên bản không có nguyên liệu nào.');
            $this->applyVersion($row, $version['payload']);

            return true;
        }, 3);
    }

    /**
     * C03.15: attach a private image / video to a draft version.
     *
     * @return array<string, mixed>
     */
    public function attachMedia(int $versionId, UploadedFile $file): array
    {
        return DB::transaction(function () use ($versionId, $file): array {
            $row = DB::table('recipe_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');
            $version = $this->decodeVersion($row);
            abort_unless($version['status'] === 'draft', 409, 'Chỉ đính kèm tệp vào bản nháp; hãy tạo phiên bản mới.');
            $payload = $version['payload'];
            abort_if(count($payload['media'] ?? []) >= 10, 422, 'Mỗi phiên bản chỉ đính kèm tối đa 10 tệp.');

            $path = $file->store('recipe-media/'.(int) $row->product_id, self::MEDIA_DISK);
            abort_if($path === false, 500, 'Không lưu được tệp hướng dẫn.');
            $payload['media'][] = [
                'path' => $path,
                'name' => mb_substr($file->getClientOriginalName(), 0, 120),
                'mime' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ];
            DB::table('recipe_versions')->where('id', $versionId)->update([
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);
            AuditService::record('recipe.media_attached', 'recipe_version', $versionId, [
                'name' => end($payload['media'])['name'],
            ], branchId: RbacService::defaultBranchId());

            return $this->findVersion($versionId);
        }, 3);
    }

    /**
     * @return array{path: string, name: string, mime: string}
     */
    public function mediaFile(int $versionId, int $index): array
    {
        $row = DB::table('recipe_versions')->find($versionId);
        abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');
        $media = $this->decodeVersion($row)['payload']['media'][$index] ?? null;
        abort_unless(is_array($media) && Storage::disk(self::MEDIA_DISK)->exists((string) $media['path']), 404, 'Không tìm thấy tệp hướng dẫn.');

        return ['path' => (string) $media['path'], 'name' => (string) $media['name'], 'mime' => (string) $media['mime']];
    }

    /**
     * C03.13, C03.14, C03.15: live preparation guide of a variant.
     *
     * @return array<string, mixed>
     */
    public function instructions(int $productId, ?int $sizeId): array
    {
        $product = DB::table('products')->find($productId);
        abort_unless($product, 404, 'Không tìm thấy sản phẩm.');
        $this->assertSizeBelongs($productId, $sizeId);
        $current = $this->currentPayload($productId, $sizeId);
        $linesSizeId = $sizeId;
        if ($sizeId !== null && $current['version'] === null) {
            $current = $this->currentPayload($productId, null);
            $linesSizeId = null;
        }

        return [
            'product' => ['id' => (int) $product->id, 'name' => $product->name],
            'product_size_id' => $sizeId,
            'version' => $current['version'],
            'version_id' => $current['version_id'],
            'steps' => $current['steps'],
            'sla_seconds' => $current['sla_seconds'],
            'station_code' => $current['station_code'] ?? $product->station_code ?? null,
            'media' => array_values(array_map(fn (array $m, int $i): array => ['index' => $i, 'name' => $m['name'], 'mime' => $m['mime']], $current['media'], array_keys($current['media']))),
            'lines' => $this->liveLines($productId, $linesSizeId),
        ];
    }

    /**
     * C03.07: replace the extra ingredient lines consumed when a topping is chosen.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{ingredient_id: int, quantity_milli: int}>
     */
    public function saveToppingRecipe(int $toppingId, array $lines): array
    {
        return DB::transaction(function () use ($toppingId, $lines): array {
            $topping = DB::table('product_toppings')->where('id', $toppingId)->lockForUpdate()->first();
            abort_unless($topping, 404, 'Không tìm thấy topping.');
            $normalized = [];
            foreach ($lines as $line) {
                $ingredientId = (int) ($line['ingredient_id'] ?? 0);
                abort_if(isset($normalized[$ingredientId]), 422, 'Không được lặp cùng một nguyên liệu trong định lượng topping.');
                $this->assertIngredientActive($ingredientId);
                $milli = $this->positiveMilli($line['quantity'] ?? null);
                $normalized[$ingredientId] = ['ingredient_id' => $ingredientId, 'quantity_milli' => $milli];
            }
            $before = DB::table('topping_recipes')->where('product_topping_id', $toppingId)->orderBy('ingredient_id')
                ->get(['ingredient_id', 'quantity_milli'])->map(fn ($r) => (array) $r)->all();
            DB::table('topping_recipes')->where('product_topping_id', $toppingId)->delete();
            foreach ($normalized as $line) {
                DB::table('topping_recipes')->insert($line + ['product_topping_id' => $toppingId, 'created_at' => now(), 'updated_at' => now()]);
            }
            $after = array_values($normalized);
            AuditService::record('recipe.topping_saved', 'product_topping', $toppingId, [
                'lines' => count($after),
            ], ['lines' => $before], ['lines' => $after], branchId: RbacService::defaultBranchId());

            return $after;
        }, 3);
    }

    /**
     * C03.08: ingredient delta (may be negative, e.g. less sugar / no ice) applied when a customer option is chosen.
     *
     * @return array{ingredient_id: int|null, quantity_milli: int}
     */
    public function saveOptionBom(int $optionValueId, ?int $ingredientId, ?string $quantity): array
    {
        return DB::transaction(function () use ($optionValueId, $ingredientId, $quantity): array {
            $option = DB::table('option_values')->where('id', $optionValueId)->lockForUpdate()->first();
            abort_unless($option, 404, 'Không tìm thấy lựa chọn.');
            $milli = 0;
            if ($ingredientId !== null) {
                $this->assertIngredientActive($ingredientId);
                abort_if($quantity === null || ! preg_match('/^-?\d{1,6}(\.\d{1,3})?$/', trim($quantity)), 422, 'Lượng chênh lệch phải là số, tối đa 3 chữ số thập phân.');
                $milli = InventoryService::decimalToMilli(trim($quantity));
                abort_if($milli === 0, 422, 'Lượng chênh lệch phải khác 0; bỏ chọn nguyên liệu để xóa định lượng.');
            }
            $before = ['ingredient_id' => $option->ingredient_id, 'quantity_milli' => (int) $option->quantity_milli];
            $after = ['ingredient_id' => $ingredientId, 'quantity_milli' => $milli];
            DB::table('option_values')->where('id', $optionValueId)->update($after + ['updated_at' => now()]);
            AuditService::record('recipe.option_delta_saved', 'option_value', $optionValueId, [], $before, $after, branchId: RbacService::defaultBranchId());

            return $after;
        }, 3);
    }

    /**
     * C03.09: semi-finished formula (inputs, output yield, base unit) with full cycle detection,
     * stored through the C02 ingredient service.
     *
     * @param  list<array{ingredient_id: int|string, quantity: string|int}>  $components
     * @return array<string, mixed>
     */
    public function saveSemiFinished(int $ingredientId, string $yieldQuantity, array $components, ?string $instructions): array
    {
        $formulas = $this->costing->semiFinishedFormulas();
        $graph = [];
        foreach ($formulas as $id => $formula) {
            $graph[(int) $id] = array_map(fn ($c) => (int) ($c['ingredient_id'] ?? 0), (array) ($formula['components'] ?? []));
        }
        $graph[$ingredientId] = array_map(fn ($c) => (int) ($c['ingredient_id'] ?? 0), $components);
        abort_if($this->hasCycle($graph, $ingredientId), 422, 'Phát hiện vòng lặp bán thành phẩm: thành phần đang (gián tiếp) dùng lại chính bán thành phẩm này.');

        return $this->ingredients->saveSemiFinishedRecipe($ingredientId, $yieldQuantity, array_map(fn ($c) => [
            'ingredient_id' => (int) $c['ingredient_id'],
            'quantity' => (string) $c['quantity'],
        ], $components), $instructions);
    }

    /**
     * @return array<string, mixed>
     */
    public function findVersion(int $versionId): array
    {
        $row = DB::table('recipe_versions')->find($versionId);
        abort_unless($row, 404, 'Không tìm thấy phiên bản công thức.');

        return $this->decodeVersion($row);
    }

    /**
     * Decode a recipe_versions row (legacy rows store a bare list of lines).
     *
     * @return array<string, mixed>
     */
    public function decodeVersion(object $row): array
    {
        $raw = json_decode((string) $row->payload, true);
        $raw = is_array($raw) ? $raw : [];
        if (array_is_list($raw)) {
            $raw = [
                'status' => 'legacy',
                'lines' => array_map(fn (array $l): array => [
                    'ingredient_id' => (int) ($l['ingredient_id'] ?? 0),
                    'net_milli' => (int) ($l['quantity_milli'] ?? 0),
                    'waste_mode' => 'included',
                    'waste_percent' => '0.00',
                    'quantity_milli' => (int) ($l['quantity_milli'] ?? 0),
                    'takeaway' => (bool) ($l['takeaway'] ?? false),
                ], array_filter($raw, 'is_array')),
            ];
        }
        $payload = $raw + ['status' => 'draft', 'lines' => [], 'steps' => [], 'sla_seconds' => null, 'station_code' => null, 'media' => [], 'source' => null, 'approved_by' => null, 'approved_at' => null, 'effective_at' => null];

        return [
            'id' => (int) $row->id,
            'product_id' => (int) $row->product_id,
            'product_size_id' => $row->product_size_id !== null ? (int) $row->product_size_id : null,
            'version' => (int) $row->version,
            'status' => (string) $payload['status'],
            'status_label' => self::STATUS_LABELS[(string) $payload['status']] ?? (string) $payload['status'],
            'reason' => $row->reason,
            'created_by' => $row->created_by !== null ? (int) $row->created_by : null,
            'created_at' => (string) $row->created_at,
            'approved_by' => $payload['approved_by'],
            'approved_at' => $payload['approved_at'],
            'effective_at' => $payload['effective_at'],
            'payload' => $payload,
        ];
    }

    /**
     * Live lines of exactly one variant (size lines only for that size; base lines for size null).
     *
     * @return list<array<string, mixed>>
     */
    public function liveLines(int $productId, ?int $sizeId): array
    {
        $names = DB::table('ingredients')->pluck('name', 'id');
        $units = DB::table('ingredients')->pluck('unit', 'id');

        return $this->variantQuery('product_recipes', $productId, $sizeId)->orderBy('id')->get()
            ->map(fn ($line): array => [
                'ingredient_id' => (int) $line->ingredient_id,
                'name' => (string) ($names[$line->ingredient_id] ?? '#'.$line->ingredient_id),
                'unit' => (string) ($units[$line->ingredient_id] ?? ''),
                'quantity_milli' => (int) $line->quantity_milli,
                'waste_percent' => (string) $line->waste_percent,
                'takeaway' => (bool) $line->takeaway,
                'version' => (int) $line->version,
            ])->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{ingredient_id: int, net_milli: int, waste_mode: string, waste_percent: string, quantity_milli: int, takeaway: bool}>
     */
    public function normalizeLines(array $lines): array
    {
        abort_if(count($lines) > 50, 422, 'Một công thức tối đa 50 dòng nguyên liệu.');
        $normalized = [];
        foreach (array_values($lines) as $line) {
            $ingredientId = (int) ($line['ingredient_id'] ?? 0);
            abort_if(isset($normalized[$ingredientId]), 422, 'Mỗi nguyên liệu chỉ xuất hiện một lần trong một biến thể.');
            $this->assertIngredientActive($ingredientId);
            $netMilli = $this->positiveMilli($line['quantity'] ?? null);

            $mode = (string) ($line['waste_mode'] ?? 'included');
            abort_unless(in_array($mode, ['included', 'factor'], true), 422, 'Cách tính hao hụt không hợp lệ.');
            $percent = trim((string) ($line['waste_percent'] ?? '0'));
            $percent = $percent === '' ? '0' : $percent;
            abort_unless((bool) preg_match('/^\d{1,2}(\.\d{1,2})?$|^100(\.0{1,2})?$/', $percent), 422, 'Tỷ lệ hao hụt phải từ 0 đến 100, tối đa 2 chữ số thập phân.');
            $percentBp = (int) bcmul($percent, '100', 0);
            abort_if($mode === 'included' && $percentBp > 0, 422, 'Định lượng đã gồm hao hụt thì không nhập thêm tỷ lệ hao hụt (tránh cộng hai lần).');
            abort_if($mode === 'factor' && $percentBp <= 0, 422, 'Chọn tính theo hệ số hao hụt thì tỷ lệ phải lớn hơn 0.');

            $effective = $mode === 'factor' ? intdiv($netMilli * (10000 + $percentBp) + 5000, 10000) : $netMilli;
            $normalized[$ingredientId] = [
                'ingredient_id' => $ingredientId,
                'net_milli' => $netMilli,
                'waste_mode' => $mode,
                'waste_percent' => bcdiv((string) $percentBp, '100', 2),
                'quantity_milli' => $effective,
                'takeaway' => filter_var($line['takeaway'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return array_values($normalized);
    }

    /**
     * Payload of the version currently applied to a variant (falls back to live lines for un-versioned data).
     *
     * @return array<string, mixed>
     */
    public function currentPayload(int $productId, ?int $sizeId): array
    {
        $active = $this->variantVersions($productId, $sizeId)->first(fn (array $v) => $v['status'] === 'active');
        if ($active !== null) {
            return $active['payload'] + ['version' => $active['version'], 'version_id' => $active['id']];
        }
        $rows = $this->variantQuery('product_recipes', $productId, $sizeId)->orderBy('id')->get();
        $first = $rows->first();

        return [
            'lines' => $rows->map(fn ($r): array => [
                'ingredient_id' => (int) $r->ingredient_id,
                'net_milli' => (int) $r->quantity_milli,
                'waste_mode' => 'included',
                'waste_percent' => '0.00',
                'quantity_milli' => (int) $r->quantity_milli,
                'takeaway' => (bool) $r->takeaway,
            ])->all(),
            'steps' => $first && $first->instructions ? array_values(array_filter(array_map('trim', explode("\n", (string) $first->instructions)))) : [],
            'sla_seconds' => $first?->sla_seconds !== null ? (int) $first->sla_seconds : null,
            'station_code' => null,
            'media' => [],
            'version' => $first ? (int) $rows->max('version') : null,
            'version_id' => null,
        ];
    }

    /**
     * Rewrite the live recipe of the version's variant and archive the previously active version.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyVersion(object $row, array $payload): void
    {
        $productId = (int) $row->product_id;
        $sizeId = $row->product_size_id !== null ? (int) $row->product_size_id : null;

        $beforeLines = $this->liveLines($productId, $sizeId);
        foreach ($this->variantVersions($productId, $sizeId) as $other) {
            if ($other['status'] === 'active' && $other['id'] !== (int) $row->id) {
                $otherPayload = $other['payload'];
                $otherPayload['status'] = 'archived';
                $otherPayload['archived_at'] = now()->toIso8601String();
                DB::table('recipe_versions')->where('id', $other['id'])->update([
                    'payload' => json_encode($otherPayload, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
                ]);
            }
        }

        $this->variantQuery('product_recipes', $productId, $sizeId)->delete();
        $steps = implode("\n", $payload['steps'] ?? []);
        $firstMedia = $payload['media'][0]['path'] ?? null;
        foreach ($payload['lines'] as $line) {
            DB::table('product_recipes')->insert([
                'product_id' => $productId,
                'product_size_id' => $sizeId,
                'ingredient_id' => (int) $line['ingredient_id'],
                'quantity_milli' => (int) $line['quantity_milli'],
                'quantity_decimal' => InventoryService::milliToDecimal((int) $line['quantity_milli']),
                'waste_percent' => $line['waste_mode'] === 'factor' ? $line['waste_percent'] : '0.00',
                'version' => (int) $row->version,
                'takeaway' => (bool) $line['takeaway'],
                'instructions' => $steps !== '' ? $steps : null,
                'sla_seconds' => $payload['sla_seconds'] ?? null,
                'media_path' => $firstMedia,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $payload['status'] = 'active';
        $payload['effective_at'] = now()->toIso8601String();
        $payload['approved_at'] ??= now()->toIso8601String();
        DB::table('recipe_versions')->where('id', $row->id)->update([
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ]);

        AuditService::record('recipe.version_activated', 'recipe_version', (int) $row->id, [
            'product_id' => $productId, 'product_size_id' => $sizeId, 'version' => (int) $row->version,
        ], ['lines' => $beforeLines], ['lines' => $payload['lines']], branchId: RbacService::defaultBranchId());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function variantVersions(int $productId, ?int $sizeId): Collection
    {
        return $this->variantQuery('recipe_versions', $productId, $sizeId)->orderByDesc('version')->get()
            ->map(fn ($row) => $this->decodeVersion($row));
    }

    private function variantQuery(string $table, int $productId, ?int $sizeId): \Illuminate\Database\Query\Builder
    {
        return DB::table($table)->where('product_id', $productId)
            ->when($sizeId !== null, fn ($q) => $q->where('product_size_id', $sizeId), fn ($q) => $q->whereNull('product_size_id'));
    }

    private function nextVersion(int $productId, ?int $sizeId): int
    {
        $versions = (int) ($this->variantQuery('recipe_versions', $productId, $sizeId)->max('version') ?? 0);
        $live = (int) ($this->variantQuery('product_recipes', $productId, $sizeId)->max('version') ?? 0);

        return max($versions, $live) + 1;
    }

    private function assertSizeBelongs(int $productId, ?int $sizeId): void
    {
        if ($sizeId !== null) {
            abort_unless(DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $productId)->exists(), 422, 'Size không thuộc sản phẩm này.');
        }
    }

    private function assertIngredientActive(int $ingredientId): void
    {
        $ingredient = $ingredientId > 0 ? DB::table('ingredients')->find($ingredientId) : null;
        abort_unless($ingredient, 422, 'Nguyên liệu không tồn tại.');
        abort_unless((bool) ($ingredient->active ?? true), 422, 'Nguyên liệu '.$ingredient->name.' đã ngừng sử dụng.');
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertLinesUsable(array $lines): void
    {
        foreach ($lines as $line) {
            $this->assertIngredientActive((int) $line['ingredient_id']);
            abort_if((int) $line['quantity_milli'] <= 0, 422, 'Định lượng phải lớn hơn 0.');
        }
    }

    private function positiveMilli(mixed $quantity): int
    {
        $value = trim((string) $quantity);
        abort_unless((bool) preg_match('/^\d{1,6}(\.\d{1,3})?$/', $value), 422, 'Định lượng phải là số dương theo đơn vị cơ sở, tối đa 3 chữ số thập phân.');
        $milli = InventoryService::decimalToMilli($value);
        abort_if($milli <= 0, 422, 'Định lượng phải lớn hơn 0.');

        return $milli;
    }

    /**
     * @return list<string>
     */
    private function normalizeSteps(mixed $steps): array
    {
        if (is_string($steps)) {
            $steps = explode("\n", $steps);
        }
        $clean = array_values(array_filter(array_map(fn ($s) => mb_substr(trim((string) $s), 0, 300), (array) $steps), fn (string $s) => $s !== ''));
        abort_if(count($clean) > 30, 422, 'Hướng dẫn tối đa 30 bước.');

        return $clean;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        $clean = trim((string) ($value ?? ''));

        return $clean === '' ? null : mb_substr($clean, 0, 255);
    }

    /**
     * @param  array<int, list<int>>  $graph
     */
    private function hasCycle(array $graph, int $start): bool
    {
        $stack = $graph[$start] ?? [];
        $seen = [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node === $start) {
                return true;
            }
            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;
            foreach ($graph[$node] ?? [] as $next) {
                $stack[] = $next;
            }
        }

        return false;
    }
}
