<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Domains\Management\Services\D02_Product\ProductImportExportService;
use App\Domains\Management\Services\D02_Product\ProductMediaService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use App\Support\ProductImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Module D02 — Quản lý sản phẩm (D02.01..D02.31, V1 scope).
 */
class D02_ProductController extends DomainController
{
    public function __construct(
        private readonly ProductCatalogService $catalogService,
        private readonly ProductMediaService $mediaService,
        private readonly ProductImportExportService $importExportService
    ) {}

    /**
     * D02 catalog index with search/filter and bulk toolbar.
     */
    public function index(Request $request): View
    {
        $this->requireCatalogOrCostAccess();

        $filters = $request->validate([
            'q' => 'nullable|string|max:120',
            'category_id' => 'nullable|integer',
            'status' => 'nullable|in:available,sold_out,draft,discontinued,featured,new,seasonal',
        ]);

        $canViewCost = RbacService::allowed('inventory.cost_view');
        $canEdit = RbacService::allowed('catalog.edit');
        $data = $this->catalogService->listProducts($filters, $canViewCost);

        return view('admin.d02.index', $data + [
            'filters' => $filters,
            'canViewCost' => $canViewCost,
            'canEdit' => $canEdit,
        ]);
    }

    /**
     * D02.01: Create product page.
     */
    public function create(): View
    {
        $this->requirePermission('catalog.edit');

        return view('admin.d02.create', [
            'categories' => DB::table('categories')->orderBy('sort_order')->orderBy('name')->get(),
            'stations' => DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get(),
            'channels' => ProductCatalogService::CHANNELS,
        ]);
    }

    /**
     * D02.01: Store new product (draft or published).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');

        $validated = $request->validate([
            'sku' => 'nullable|string|max:40',
            'name' => 'required|string|max:120',
            'category_id' => 'required|integer|exists:categories,id',
            'price' => 'required|integer|min:0|max:100000000',
            'status' => 'nullable|in:draft,published',
            'short_description' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:5000',
            'ingredients' => 'nullable|string|max:500',
            'allergens' => 'nullable|string|max:255',
            'station_code' => 'nullable|string|max:30',
            'sort_order' => 'nullable|integer|min:0|max:100000',
            'is_featured' => 'nullable|boolean',
            'new_until' => 'nullable|date',
            'season_start' => 'nullable|date',
            'season_end' => 'nullable|date|after_or_equal:season_start',
            'image' => ProductImage::rules(),
            'image_alt' => 'nullable|string|max:160',
            'idempotency_key' => 'nullable|string|max:100',
        ]);

        $id = $this->catalogService->createProduct($validated, $request->file('image'));

        if ($request->expectsJson()) {
            return response()->json(['id' => $id, 'message' => 'Đã tạo sản phẩm thành công.'], 201);
        }

        return redirect()
            ->route('d02.edit', $id)
            ->with('success', 'Đã tạo sản phẩm. Bạn có thể cấu hình size, ảnh và lịch bán chi tiết bên dưới.');
    }

    /**
     * D02.02..D02.28: Edit product page.
     */
    public function edit(int $id): View
    {
        $this->requireCatalogOrCostAccess();

        $canViewCost = RbacService::allowed('inventory.cost_view');
        $canEdit = RbacService::allowed('catalog.edit');
        $detail = $this->catalogService->getProductDetail($id, $canViewCost);

        return view('admin.d02.edit', $detail + [
            'canViewCost' => $canViewCost,
            'canEdit' => $canEdit,
            'channels' => ProductCatalogService::CHANNELS,
        ]);
    }

    /**
     * D02.02: Update product attributes & record price history on price change.
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');

        $validated = $request->validate([
            'sku' => 'nullable|string|max:40',
            'name' => 'required|string|max:120',
            'category_id' => 'required|integer|exists:categories,id',
            'price' => 'required|integer|min:0|max:100000000',
            'available' => 'required|boolean',
            'sold_out_reason' => 'nullable|string|max:255',
            'sold_out_until' => 'nullable|date',
            'price_change_reason' => 'nullable|string|max:255',
            'effective_at' => 'nullable|date',
            'short_description' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:5000',
            'ingredients' => 'nullable|string|max:500',
            'allergens' => 'nullable|string|max:255',
            'station_code' => 'nullable|string|max:30',
            'sort_order' => 'nullable|integer|min:0|max:100000',
            'is_featured' => 'nullable|boolean',
            'new_until' => 'nullable|date',
            'season_start' => 'nullable|date',
            'season_end' => 'nullable|date|after_or_equal:season_start',
            'sale_hours' => 'nullable|array',
            'sale_hours.start' => 'nullable|date_format:H:i',
            'sale_hours.end' => 'nullable|date_format:H:i',
            'sale_hours.days' => 'nullable|array',
            'sale_hours.days.*' => 'integer|min:1|max:7',
            'sale_hours.channels' => 'nullable|array',
            'sale_hours.channels.*' => 'in:dine_in,takeaway,delivery',
            'sale_hours.exceptions' => 'nullable|string|max:500',
            'channel_prices' => 'nullable|array',
            'channel_prices.dine_in' => 'nullable|integer|min:0|max:100000000',
            'channel_prices.takeaway' => 'nullable|integer|min:0|max:100000000',
            'channel_prices.delivery' => 'nullable|integer|min:0|max:100000000',
            'related_product_ids' => 'nullable|array',
            'related_product_ids.*' => 'integer',
            'image' => ProductImage::rules(),
            'remove_image' => 'nullable|boolean',
        ]);

        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['available'] = $request->boolean('available');
        if (! $request->has('related_product_ids')) {
            $validated['related_product_ids'] = [];
        }

        $this->catalogService->updateProduct(
            $id,
            $validated,
            $request->file('image'),
            $request->boolean('remove_image')
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật sản phẩm.']);
        }

        return back()->with('success', 'Đã cập nhật thông tin sản phẩm.');
    }

    /**
     * D02.02: Publish a draft product.
     */
    public function publish(int $id): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $this->catalogService->publishProduct($id);

        return back()->with('success', 'Đã xuất bản sản phẩm lên thực đơn.');
    }

    /**
     * D02.03: Duplicate product as draft.
     */
    public function duplicate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate(['sku' => 'nullable|string|max:40']);

        $newId = $this->catalogService->duplicateProduct($id, $data['sku'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['id' => $newId, 'message' => 'Đã sao chép sản phẩm nháp.'], 201);
        }

        return redirect()
            ->route('d02.edit', $newId)
            ->with('success', 'Đã sao chép sản phẩm sang bản nháp mới.');
    }

    /**
     * D02.04: Discontinue product (keep order history intact).
     */
    public function discontinue(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        $this->catalogService->discontinueProduct($id, $data['reason'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ngừng kinh doanh sản phẩm.']);
        }

        return back()->with('success', 'Đã ngừng kinh doanh sản phẩm (giữ nguyên lịch sử đơn hàng).');
    }

    /**
     * Restore a discontinued product back into draft state.
     */
    public function restore(int $id): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $this->catalogService->restoreProduct($id);

        return back()->with('success', 'Đã khôi phục sản phẩm về trạng thái nháp.');
    }

    /**
     * D02.04: Delete unused draft product (blocks 409 if order_items/combo_items exist).
     */
    public function destroy(int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $this->catalogService->deleteProduct($id);

        if (request()->expectsJson()) {
            return response()->json(['message' => 'Đã xóa sản phẩm nháp chưa phát sinh đơn.']);
        }

        return redirect()->route('d02.index')->with('success', 'Đã xóa sản phẩm nháp.');
    }

    /**
     * D02.23: Toggle manual availability / sold-out with reason and optional time limit.
     */
    public function toggleAvailability(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'available' => 'required|boolean',
            'sold_out_reason' => 'nullable|string|max:255',
            'sold_out_until' => 'nullable|date',
        ]);

        $this->catalogService->toggleAvailability(
            $id,
            (bool) $data['available'],
            $data['sold_out_reason'] ?? null,
            $data['sold_out_until'] ?? null
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật trạng thái bán.']);
        }

        return back()->with('success', 'Đã cập nhật tình trạng bán của món.');
    }

    /**
     * D02.14: Save sizes (absolute or delta) with price history tracking.
     */
    public function saveSizes(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'reason' => 'nullable|string|max:255',
            'sizes' => 'required|array|min:1',
            'sizes.*.id' => 'nullable|integer',
            'sizes.*.name' => 'required|string|max:40',
            'sizes.*.price_mode' => 'nullable|in:absolute,delta',
            'sizes.*.price' => 'nullable|integer|min:0|max:100000000',
            'sizes.*.price_delta' => 'nullable|integer|min:-100000000|max:100000000',
            'sizes.*.available' => 'nullable|boolean',
            'sizes.*.sort_order' => 'nullable|integer|min:0|max:1000',
        ]);

        $this->catalogService->saveSizes($id, $data['sizes'], $data['reason'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật giá theo size.']);
        }

        return back()->with('success', 'Đã cập nhật danh sách size và giá bán.');
    }

    /**
     * D02.15: Save channel price overrides.
     */
    public function saveChannelPrices(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'channel_prices' => 'nullable|array',
            'channel_prices.dine_in' => 'nullable|integer|min:0|max:100000000',
            'channel_prices.takeaway' => 'nullable|integer|min:0|max:100000000',
            'channel_prices.delivery' => 'nullable|integer|min:0|max:100000000',
        ]);

        $this->catalogService->saveChannelPrices($id, $data['channel_prices'] ?? []);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật giá theo kênh bán.']);
        }

        return back()->with('success', 'Đã lưu giá theo kênh bán hàng.');
    }

    /**
     * D02.26 & D02.27: Link active recipe version and kitchen station.
     */
    public function updateRecipeLink(Request $request, int $id): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'station_code' => 'nullable|string|max:30',
            'recipe_version_id' => 'nullable|integer',
        ]);

        $this->catalogService->updateRecipeAndStationLink(
            $id,
            $data['station_code'] ?? null,
            isset($data['recipe_version_id']) ? (int) $data['recipe_version_id'] : null
        );

        return back()->with('success', 'Đã cập nhật liên kết quầy pha chế và công thức.');
    }

    /**
     * D02.10: Upload gallery images.
     */
    public function storeImages(Request $request, int $id): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $request->validate([
            'images' => 'required|array|min:1|max:10',
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'alt_texts' => 'nullable|array',
            'alt_texts.*' => 'nullable|string|max:160',
        ]);

        $this->mediaService->storeImages($id, $request->file('images', []), (array) $request->input('alt_texts', []));

        return back()->with('success', 'Đã thêm ảnh vào bộ ảnh sản phẩm.');
    }

    /**
     * D02.10: Reorder gallery images and edit alt text.
     */
    public function reorderImages(Request $request, int $id): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'ordered_ids' => 'required_without:positions|array',
            'ordered_ids.*' => 'integer',
            'positions' => 'required_without:ordered_ids|array',
            'positions.*' => 'nullable|integer|min:0|max:1000',
            'alt_texts' => 'nullable|array',
            'alt_texts.*' => 'nullable|string|max:160',
        ]);

        $orderedIds = $data['ordered_ids'] ?? [];
        if ($orderedIds === [] && ! empty($data['positions'])) {
            // Form-based ordering: positions[imageId] => desired position (stable on ties).
            $positions = [];
            foreach ($data['positions'] as $imageId => $position) {
                $positions[] = ['id' => (int) $imageId, 'pos' => (int) ($position ?? 0)];
            }
            usort($positions, fn (array $a, array $b): int => [$a['pos'], $a['id']] <=> [$b['pos'], $b['id']]);
            $orderedIds = array_column($positions, 'id');
        }

        $this->mediaService->reorderImages($id, $orderedIds, $data['alt_texts'] ?? []);

        return back()->with('success', 'Đã cập nhật thứ tự và mô tả ảnh.');
    }

    /**
     * D02.09 & D02.10: Set a gallery image as primary product thumbnail.
     */
    public function setPrimaryImage(int $id, int $imageId): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $this->mediaService->setPrimaryImage($id, $imageId);

        return back()->with('success', 'Đã đặt làm ảnh đại diện chính.');
    }

    /**
     * D02.10: Remove a gallery image.
     */
    public function deleteImage(int $id, int $imageId): RedirectResponse
    {
        $this->requirePermission('catalog.edit');
        $this->mediaService->deleteImage($id, $imageId);

        return back()->with('success', 'Đã xóa ảnh khỏi bộ ảnh sản phẩm.');
    }

    /**
     * D02.17 & D02.18: Cost & gross margin view/JSON (strictly gated by inventory.cost_view).
     */
    public function costAnalysis(Request $request, int $id): JsonResponse|View
    {
        $this->requirePermission('inventory.cost_view');

        $product = DB::table('products')->find($id);
        abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');
        $analysis = $this->catalogService->calculateCostAndMargin($id);

        if ($request->expectsJson()) {
            return response()->json($analysis);
        }

        return view('admin.d02.cost', [
            'product' => $product,
            'analysis' => $analysis,
        ]);
    }

    /**
     * D02.28: Price change history JSON or partial view.
     */
    public function priceHistories(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->requireCatalogOrCostAccess();
        abort_unless(DB::table('products')->where('id', $id)->exists(), 404, 'Không tìm thấy sản phẩm.');

        $histories = DB::table('product_price_histories as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.changed_by')
            ->leftJoin('product_sizes as s', 's.id', '=', 'h.product_size_id')
            ->where('h.product_id', $id)
            ->orderByDesc('h.id')
            ->get(['h.*', 'u.name as changed_by_name', 's.name as size_name']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $histories]);
        }

        return redirect()->route('d02.edit', $id);
    }

    /**
     * D02.29: Bulk update page.
     */
    public function bulkForm(Request $request): View
    {
        $this->requirePermission('catalog.edit');

        return view('admin.d02.bulk', [
            'products' => DB::table('products')->orderBy('name')->get(),
            'categories' => DB::table('categories')->orderBy('sort_order')->orderBy('name')->get(),
            'stations' => DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get(),
            'preview' => session('bulk_preview'),
        ]);
    }

    /**
     * D02.29: Preview bulk update changes before committing.
     */
    public function bulkPreview(Request $request): View|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
            'action' => 'required|in:set_available,set_sold_out,discontinue,change_category,change_station,adjust_price_fixed,adjust_price_delta,adjust_price_percent',
            'category_id' => 'nullable|integer',
            'station_code' => 'nullable|string|max:30',
            'price_value' => 'nullable|string|max:30',
            'sold_out_reason' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:255',
        ]);

        $preview = $this->catalogService->bulkPreview($data);

        if ($request->expectsJson()) {
            return response()->json($preview);
        }

        return view('admin.d02.bulk', [
            'products' => DB::table('products')->orderBy('name')->get(),
            'categories' => DB::table('categories')->orderBy('sort_order')->orderBy('name')->get(),
            'stations' => DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get(),
            'preview' => $preview,
        ]);
    }

    /**
     * D02.29: Commit bulk updates atomically with idempotency_key.
     */
    public function bulkCommit(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $data = $request->validate([
            'idempotency_key' => 'required|string|max:100',
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
            'action' => 'required|in:set_available,set_sold_out,discontinue,change_category,change_station,adjust_price_fixed,adjust_price_delta,adjust_price_percent',
            'category_id' => 'nullable|integer',
            'station_code' => 'nullable|string|max:30',
            'price_value' => 'nullable|string|max:30',
            'sold_out_reason' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:255',
        ]);

        $payload = $data;
        unset($payload['idempotency_key']);
        $result = $this->catalogService->bulkCommit($payload, (string) $data['idempotency_key']);

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()
            ->route('d02.index')
            ->with('success', 'Đã cập nhật hàng loạt '.$result['updated_count'].' sản phẩm.');
    }

    /**
     * D02.30: Import screen.
     */
    public function importForm(): View
    {
        $this->requirePermission('catalog.edit');

        return view('admin.d02.import', [
            'preview' => null,
        ]);
    }

    /**
     * D02.30: Download CSV import template.
     */
    public function importTemplate(): Response
    {
        $this->requireCatalogOrCostAccess();

        return response($this->importExportService->templateCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="mau-import-san-pham.csv"',
        ]);
    }

    /**
     * D02.30: Parse & validate uploaded CSV/XLSX for preview.
     */
    public function importPreview(Request $request): View|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx|max:5120',
        ]);

        $rawRows = $this->importExportService->parseUploadedFile($request->file('file'));
        $preview = $this->importExportService->previewRows($rawRows);

        if ($request->expectsJson()) {
            return response()->json($preview);
        }

        return view('admin.d02.import', [
            'preview' => $preview,
            'rawRowsJson' => json_encode($rawRows, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * D02.30: Atomic import commit (accepts either uploaded file directly or previewed rows JSON).
     * Any validation error rolls back 100% — zero partial writes.
     */
    public function importCommit(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('catalog.edit');
        $validated = $request->validate([
            'idempotency_key' => 'required|string|max:100',
            'file' => 'nullable|file|mimes:csv,txt,xlsx|max:5120',
            'rows_json' => 'nullable|string',
        ]);

        $rawRows = [];
        if ($request->hasFile('file')) {
            $rawRows = $this->importExportService->parseUploadedFile($request->file('file'));
        } elseif (! empty($validated['rows_json'])) {
            $decoded = json_decode((string) $validated['rows_json'], true);
            abort_unless(is_array($decoded) && array_is_list($decoded), 422, 'Dữ liệu dòng import không hợp lệ.');
            foreach ($decoded as $row) {
                abort_unless(is_array($row), 422, 'Dữ liệu dòng import không hợp lệ.');
                $cleanRow = [];
                foreach ($row as $column => $value) {
                    abort_unless(is_string($column) && (is_scalar($value) || $value === null), 422, 'Dữ liệu dòng import không hợp lệ.');
                    $cleanRow[$column] = (string) $value;
                }
                $rawRows[] = $cleanRow;
            }
        } else {
            abort(422, 'Vui lòng tải tệp CSV/Excel hoặc thực hiện xem trước trước khi xác nhận.');
        }

        $result = $this->importExportService->commitRows($rawRows, (string) $validated['idempotency_key']);

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()
            ->route('d02.index')
            ->with('success', 'Import thành công: tạo mới '.$result['created'].' món, cập nhật '.$result['updated'].' món.');
    }

    /**
     * D02.31: Export product list to CSV/XLSX (cost columns strictly gated by inventory.cost_view).
     */
    public function export(Request $request): Response
    {
        $this->requireCatalogOrCostAccess();

        $filters = $request->validate([
            'q' => 'nullable|string|max:120',
            'category_id' => 'nullable|integer',
            'status' => 'nullable|in:available,sold_out,draft,discontinued,featured,new,seasonal',
            'format' => 'nullable|in:csv,xlsx',
            'include_cost' => 'nullable|boolean',
        ]);

        $canViewCost = RbacService::allowed('inventory.cost_view');
        if ($request->has('include_cost') && $request->boolean('include_cost') && ! $canViewCost) {
            abort(403, 'Tài khoản không có quyền xuất giá vốn sản phẩm.');
        }

        $includeCost = $canViewCost && ($request->input('include_cost', '1') !== '0');
        $format = (string) ($filters['format'] ?? 'csv');

        AuditService::record('d02.products.exported', 'product', 0, [
            'format' => $format,
            'include_cost' => $includeCost,
            'filters' => $filters,
        ]);

        if ($format === 'xlsx') {
            $binary = $this->importExportService->exportXlsx($filters, $includeCost);

            return response($binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="danh-sach-san-pham.xlsx"',
            ]);
        }

        $csv = $this->importExportService->exportCsv($filters, $includeCost);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="danh-sach-san-pham.csv"',
        ]);
    }

    private function requireCatalogOrCostAccess(): void
    {
        $allowed = RbacService::allowed('catalog.edit') || RbacService::allowed('inventory.cost_view');
        abort_unless($allowed, 403, 'Tài khoản không có quyền truy cập quản lý sản phẩm.');
    }
}
