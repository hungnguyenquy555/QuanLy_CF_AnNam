<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C03_Bom\RecipeAccess;
use App\Domains\Operations\Services\C03_Bom\RecipeCostingService;
use App\Domains\Operations\Services\C03_Bom\RecipeService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module C03 — Công thức pha chế (BOM): versioned recipes per variant, toppings, option deltas,
 * semi-finished formulas, waste, estimated cost / margin, availability, instructions and permissions.
 */
class C03_BomController extends DomainController
{
    public function __construct(
        private readonly RecipeService $recipes,
        private readonly RecipeCostingService $costing,
    ) {}

    /**
     * C03.01, C03.06..C03.09, C03.16, C03.17: recipe overview.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeAny();
        $access = RecipeAccess::matrix();
        $overview = $this->recipes->overview();

        $availability = [];
        if ($access['quantities']) {
            $withRecipe = array_values(array_filter($overview['variants'], fn (array $variant): bool => $variant['line_count'] > 0));
            $availability = $this->costing->portionsOf(array_map(fn (array $variant): array => [
                'key' => $variant['key'],
                'product_id' => (int) $variant['product']->id,
                'size_id' => $variant['size'] ? (int) $variant['size']->id : null,
            ], $withRecipe));
        }

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $access,
                'variants' => array_map(fn (array $variant): array => [
                    'key' => $variant['key'],
                    'product_id' => (int) $variant['product']->id,
                    'product_name' => $variant['product']->name,
                    'product_size_id' => $variant['size'] ? (int) $variant['size']->id : null,
                    'size_name' => $variant['size']->name ?? null,
                    'line_count' => $access['quantities'] ? $variant['line_count'] : null,
                    'version' => $variant['version'],
                    'pending_versions' => count($variant['pending']),
                    'available_portions' => $availability[$variant['key']] ?? null,
                ], $overview['variants']),
                'cost_snapshots' => $access['cost'] ? $overview['costSnapshots'] : null,
            ]);
        }

        return view('ops.c03.index', $overview + [
            'access' => $access,
            'availability' => $availability,
        ]);
    }

    /**
     * C03.01..C03.06, C03.10..C03.12, C03.14, C03.15: product detail with versions.
     */
    public function show(Request $request, int $productId): View|JsonResponse
    {
        $this->authorizeQuantities();
        $access = RecipeAccess::matrix();
        $detail = $this->recipes->productDetail($productId);

        $estimates = [];
        if ($access['cost']) {
            foreach ($detail['variants'] as $variant) {
                foreach (array_keys(RecipeCostingService::CHANNELS) as $channel) {
                    $estimates[RecipeCostingService::variantKey($productId, $variant['size_id'])][$channel] = $this->costing->estimate($productId, $variant['size_id'], [], [], $channel);
                }
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'product' => $detail['product'],
                'variants' => $detail['variants'],
                'estimates' => $access['cost'] ? $estimates : null,
                'access' => $access,
            ]);
        }

        return view('ops.c03.show', $detail + [
            'access' => $access,
            'estimates' => $estimates,
        ]);
    }

    /**
     * C03.01, C03.02, C03.05, C03.06, C03.10, C03.13, C03.14: new draft version for a variant.
     */
    public function storeDraft(Request $request, int $productId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request);
        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:100'],
            'product_size_id' => ['nullable', 'integer'],
            'start_from_live' => ['nullable', 'boolean'],
            'lines' => ['nullable', 'array', 'max:50'],
            'lines.*.ingredient_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required'],
            'lines.*.waste_mode' => ['nullable', 'in:included,factor'],
            'lines.*.waste_percent' => ['nullable'],
            'lines.*.takeaway' => ['nullable', 'boolean'],
            'steps' => ['nullable'],
            'sla_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'station_code' => ['nullable', 'string', 'max:30'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $sizeId = isset($data['product_size_id']) ? (int) $data['product_size_id'] : null;
        $lines = $request->boolean('start_from_live') || ! $request->has('lines') ? null : array_values($data['lines'] ?? []);
        $meta = array_intersect_key($data, array_flip(['steps', 'sla_seconds', 'station_code', 'reason']));

        $result = IdempotencyService::run('c03.draft', $data['request_key'], [
            'product_id' => $productId, 'product_size_id' => $sizeId, 'lines' => $lines, 'meta' => $meta,
        ], function () use ($productId, $sizeId, $lines, $meta): array {
            $version = $this->recipes->createDraft($productId, $sizeId, $lines, $meta);

            return ['resource_type' => 'recipe_version', 'resource_id' => $version['id'], 'version' => $version['version'], 'status_code' => 201];
        });

        return $this->respond($request, $result + ['message' => 'Đã tạo bản nháp công thức v'.$result['version'].'.'], 201);
    }

    /**
     * C03.02: edit a draft (approved / used versions are immutable).
     */
    public function updateDraft(Request $request, int $versionId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request);
        $data = $request->validate([
            'lines' => ['nullable', 'array', 'max:50'],
            'lines.*.ingredient_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required'],
            'lines.*.waste_mode' => ['nullable', 'in:included,factor'],
            'lines.*.waste_percent' => ['nullable'],
            'lines.*.takeaway' => ['nullable', 'boolean'],
            'steps' => ['nullable'],
            'sla_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'station_code' => ['nullable', 'string', 'max:30'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $lines = $request->has('lines') ? array_values($data['lines'] ?? []) : null;
        $meta = array_intersect_key($data, array_flip(['steps', 'sla_seconds', 'station_code', 'reason']));
        $version = $this->recipes->updateDraft($versionId, $lines, $meta);

        return $this->respond($request, ['version' => $version, 'message' => 'Đã lưu bản nháp v'.$version['version'].'.']);
    }

    public function discardDraft(Request $request, int $versionId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->recipes->deleteDraft($versionId);

        return $this->respond($request, ['message' => 'Đã hủy bản nháp.']);
    }

    /**
     * C03.03: copy another product / size recipe into a new draft.
     */
    public function copy(Request $request, int $productId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:100'],
            'product_size_id' => ['nullable', 'integer'],
            'source_product_id' => ['required', 'integer'],
            'source_size_id' => ['nullable', 'integer'],
            'source_version_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $sizeId = isset($data['product_size_id']) ? (int) $data['product_size_id'] : null;
        $sourceSizeId = isset($data['source_size_id']) ? (int) $data['source_size_id'] : null;
        $sourceVersionId = isset($data['source_version_id']) ? (int) $data['source_version_id'] : null;

        $result = IdempotencyService::run('c03.copy', $data['request_key'], [
            'product_id' => $productId, 'product_size_id' => $sizeId, 'source_product_id' => (int) $data['source_product_id'],
            'source_size_id' => $sourceSizeId, 'source_version_id' => $sourceVersionId,
        ], function () use ($productId, $sizeId, $data, $sourceSizeId, $sourceVersionId): array {
            $version = $this->recipes->copyToDraft($productId, $sizeId, (int) $data['source_product_id'], $sourceSizeId, $sourceVersionId, $data['reason'] ?? null);

            return ['resource_type' => 'recipe_version', 'resource_id' => $version['id'], 'version' => $version['version'], 'status_code' => 201];
        });

        return $this->respond($request, $result + ['message' => 'Đã sao chép thành bản nháp v'.$result['version'].'.'], 201);
    }

    /**
     * C03.04: approve a draft now or schedule it for a future effective time.
     */
    public function activate(Request $request, int $versionId): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:100'],
            'effective_at' => ['nullable', 'date'],
        ]);
        $result = $this->recipes->activate($versionId, $data['effective_at'] ?? null, $data['request_key']);
        $message = $result['status'] === 'scheduled'
            ? 'Đã duyệt v'.$result['version'].', chờ đến thời điểm hiệu lực.'
            : 'Đã duyệt và áp dụng công thức v'.$result['version'].'.';

        return $this->respond($request, $result + ['message' => $message]);
    }

    /**
     * C03.15: attach a private image / video to a draft.
     */
    public function attachMedia(Request $request, int $versionId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $request->validate([
            'file' => ['required', 'file', 'max:51200', 'mimes:jpg,jpeg,png,webp,gif,mp4,webm,mov'],
        ]);
        $version = $this->recipes->attachMedia($versionId, $request->file('file'));

        return $this->respond($request, ['version_id' => $version['id'], 'media' => count($version['payload']['media']), 'message' => 'Đã đính kèm tệp hướng dẫn.'], 201);
    }

    /**
     * C03.15: private media stream; drafts only for recipe managers.
     */
    public function media(int $versionId, int $index): StreamedResponse
    {
        $this->authorizeInstructions();
        $version = $this->recipes->findVersion($versionId);
        abort_unless(in_array($version['status'], ['active', 'archived'], true) || RecipeAccess::canManage(), 403, 'Tài khoản không có quyền xem tệp của bản nháp.');
        $file = $this->recipes->mediaFile($versionId, $index);

        return Storage::disk(RecipeService::MEDIA_DISK)->response($file['path'], $file['name'], ['Content-Type' => $file['mime']]);
    }

    /**
     * C03.13..C03.15: preparation guide (steps for baristas; quantities only with permission).
     */
    public function instructions(Request $request, int $productId): View|JsonResponse
    {
        $this->authorizeInstructions();
        $this->recipes->applyDueVersions();
        $sizeId = $request->filled('size_id') ? $request->integer('size_id') : null;
        $guide = $this->recipes->instructions($productId, $sizeId);
        $canQuantities = RecipeAccess::canViewQuantities();
        if (! $canQuantities) {
            $guide['lines'] = null;
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $guide]);
        }

        return view('ops.c03.instructions', [
            'guide' => $guide,
            'canQuantities' => $canQuantities,
            'sizes' => DB::table('product_sizes')->where('product_id', $productId)->orderBy('sort_order')->get(),
        ]);
    }

    /**
     * C03.07: extra ingredients consumed per selected topping.
     */
    public function saveTopping(Request $request, int $toppingId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request);
        $data = $request->validate([
            'lines' => ['nullable', 'array', 'max:20'],
            'lines.*.ingredient_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required'],
        ]);
        $lines = $this->recipes->saveToppingRecipe($toppingId, array_values($data['lines'] ?? []));

        return $this->respond($request, ['lines' => $lines, 'message' => 'Đã lưu định lượng topping.']);
    }

    /**
     * C03.08: ingredient delta of a customer choice (sugar, ice, hot/cold, packaging).
     */
    public function saveOption(Request $request, int $optionValueId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'ingredient_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'string', 'max:20'],
        ]);
        $ingredientId = ! empty($data['ingredient_id']) ? (int) $data['ingredient_id'] : null;
        $saved = $this->recipes->saveOptionBom($optionValueId, $ingredientId, $data['quantity'] ?? null);

        return $this->respond($request, ['option' => $saved, 'message' => 'Đã lưu định lượng theo lựa chọn.']);
    }

    /**
     * C03.09: semi-finished formula (inputs, output yield) with cycle detection.
     */
    public function saveSemiFinished(Request $request, int $ingredientId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request, 'components');
        $data = $request->validate([
            'yield_quantity' => ['required', 'string', 'max:20'],
            'components' => ['required', 'array', 'min:1', 'max:30'],
            'components.*.ingredient_id' => ['required', 'integer'],
            'components.*.quantity' => ['required'],
            'instructions' => ['nullable', 'string', 'max:2000'],
        ]);
        $saved = $this->recipes->saveSemiFinished($ingredientId, $data['yield_quantity'], array_values($data['components']), $data['instructions'] ?? null);

        return $this->respond($request, ['formula' => $saved, 'message' => 'Đã lưu công thức bán thành phẩm.']);
    }

    /**
     * C03.11, C03.12, C03.16: estimate cost, margin and availability for a configuration.
     */
    public function estimate(Request $request, int $productId): JsonResponse
    {
        $this->authorizeCost();
        $data = $request->validate([
            'size_id' => ['nullable', 'integer'],
            'topping_ids' => ['nullable', 'array'],
            'topping_ids.*' => ['integer'],
            'option_value_ids' => ['nullable', 'array'],
            'option_value_ids.*' => ['integer'],
            'channel' => ['nullable', 'in:'.implode(',', array_keys(RecipeCostingService::CHANNELS))],
        ]);
        $estimate = $this->costing->estimate(
            $productId,
            isset($data['size_id']) ? (int) $data['size_id'] : null,
            array_map('intval', $data['topping_ids'] ?? []),
            array_map('intval', $data['option_value_ids'] ?? []),
            $data['channel'] ?? 'dine_in',
        );
        if (! RecipeAccess::canViewQuantities()) {
            $estimate['requirements'] = null;
            $estimate['cost_lines'] = array_map(fn (array $line): array => array_diff_key($line, ['quantity_milli' => true]), $estimate['cost_lines']);
            $estimate['availability'] = ['portions' => $estimate['availability']['portions'], 'limiting' => []];
        }

        return response()->json(['data' => $estimate]);
    }

    /**
     * C03.17: recalculate expected costs; historical cogs are never touched.
     */
    public function recalculate(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeCost();
        $result = $this->costing->recalculateAll();

        return $this->respond($request, $result + [
            'message' => 'Đã tính lại giá vốn dự kiến cho '.$result['recalculated'].' biến thể ('.$result['changed'].' thay đổi).',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, array $payload, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json($payload, $status);
        }

        return back()->with('success', (string) ($payload['message'] ?? 'Đã lưu.'));
    }

    /**
     * Remove form rows without an ingredient before validation.
     */
    private function dropBlankLines(Request $request, string $key = 'lines'): void
    {
        $lines = $request->input($key);
        if (is_array($lines)) {
            $request->merge([$key => array_values(array_filter($lines, fn ($line): bool => is_array($line) && ! empty($line['ingredient_id'])))]);
        }
    }

    private function authorizeAny(): void
    {
        abort_unless(RecipeAccess::canViewAny(), 403, 'Tài khoản không có quyền xem công thức.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeQuantities(): void
    {
        abort_unless(RecipeAccess::canViewQuantities(), 403, 'Tài khoản không có quyền xem định lượng công thức.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeInstructions(): void
    {
        abort_unless(RecipeAccess::canViewInstructions(), 403, 'Tài khoản không có quyền xem hướng dẫn pha chế.');
    }

    private function authorizeCost(): void
    {
        abort_unless(RecipeAccess::canViewCost(), 403, 'Tài khoản không có quyền xem giá vốn.');
    }

    private function authorizeManage(): void
    {
        abort_unless(RecipeAccess::canManage(), 403, 'Tài khoản không có quyền chỉnh sửa công thức.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeApprove(): void
    {
        abort_unless(RecipeAccess::canApprove(), 403, 'Tài khoản không có quyền duyệt công thức.');
        $this->requireBranch($this->defaultBranchId());
    }
}
