<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D03_Modifier\ModifierValidationService;
use App\Domains\Management\Services\D03_Modifier\OptionGroupService;
use App\Domains\Management\Services\D03_Modifier\SizeService;
use App\Domains\Management\Services\D03_Modifier\ToppingService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Module D03: Quản lý size, topping và tùy chọn (D03.01..D03.18).
 * Vai trò được phép: Chủ quán (owner), Quản lý (manager) với quyền catalog.view / catalog.edit.
 */
class D03_ModifierController extends DomainController
{
    public function __construct(
        private readonly SizeService $sizes,
        private readonly ToppingService $toppings,
        private readonly OptionGroupService $options,
        private readonly ModifierValidationService $validator,
    ) {
    }

    public function index(): View
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.view');

        $sizeOverview = $this->sizes->overview();
        $toppingOverview = $this->toppings->overview();
        $optionOverview = $this->options->overview();

        $ingredients = DB::table('ingredients')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'unit', 'stock_milli', 'reserved_milli', 'active']);

        return view('admin.d03.index', [
            'products' => $sizeOverview['products'],
            'sizesByProduct' => $sizeOverview['sizes_by_product'],
            'priceHistories' => $sizeOverview['price_histories'],
            'toppingGroups' => $toppingOverview['topping_groups'],
            'toppingGroupItems' => $toppingOverview['group_items'],
            'toppingsByProduct' => $toppingOverview['toppings_by_product'],
            'toppingRecipes' => $toppingOverview['topping_recipes'],
            'optionGroups' => $optionOverview['groups'],
            'optionValuesByGroup' => $optionOverview['values_by_group'],
            'assignedOptionGroups' => $optionOverview['assigned'],
            'ingredients' => $ingredients,
        ]);
    }

    /**
     * D03.01 & D03.03: Tạo size mới cho sản phẩm.
     */
    public function storeSize(Request $request, int $productId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'name' => 'required|string|max:40',
            'code' => 'nullable|string|max:20',
            'pricing_mode' => 'nullable|in:fixed,delta',
            'price' => 'required_unless:pricing_mode,delta|nullable|integer|min:0|max:100000000',
            'price_delta' => 'required_if:pricing_mode,delta|nullable|integer|min:-100000000|max:100000000',
            'sort_order' => 'nullable|integer|min:0|max:10000',
            'available' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
            'request_key' => 'nullable|string|max:100',
        ]);

        $size = $this->sizes->createSize(
            $productId,
            $data,
            Auth::guard('web')->id(),
            $data['request_key'] ?? null
        );

        return $this->respond($request, 'Đã thêm kích thước “'.$size->name.'” cho sản phẩm.', ['size' => $size], 201);
    }

    /**
     * D03.02 & D03.03: Chỉnh sửa size (tên, trạng thái, thứ tự, giá), giữ nguyên snapshot đơn cũ.
     */
    public function updateSize(Request $request, int $sizeId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:40',
            'pricing_mode' => 'nullable|in:fixed,delta',
            'price' => 'nullable|integer|min:0|max:100000000',
            'price_delta' => 'nullable|integer|min:-100000000|max:100000000',
            'sort_order' => 'nullable|integer|min:0|max:10000',
            'available' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
            'effective_at' => 'nullable|date',
        ]);

        $size = $this->sizes->updateSize($sizeId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật kích thước “'.$size->name.'”.', ['size' => $size]);
    }

    /**
     * D03.03: Áp dụng mô hình giá (fixed hoặc delta) nhất quán cho tất cả size của sản phẩm.
     */
    public function applySizePricing(Request $request, int $productId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'pricing_mode' => 'required|in:fixed,delta',
            'entries' => 'required|array|min:1',
            'entries.*.size_id' => 'required|integer',
            'entries.*.price' => 'nullable|integer|min:0|max:100000000',
            'entries.*.price_delta' => 'nullable|integer|min:-100000000|max:100000000',
            'reason' => 'nullable|string|max:255',
            'request_key' => 'nullable|string|max:100',
        ]);

        $updated = $this->sizes->applySizePricingModel(
            $productId,
            $data['pricing_mode'],
            $data['entries'],
            $data['reason'] ?? null,
            Auth::guard('web')->id(),
            $data['request_key'] ?? null
        );

        return $this->respond($request, 'Đã cập nhật mô hình giá size nhất quán.', ['sizes' => $updated]);
    }

    /**
     * D03.04: Tạo nhóm topping với giới hạn chọn.
     */
    public function storeToppingGroup(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'code' => 'required|string|max:40',
            'name' => 'required|string|max:60',
            'required' => 'nullable|boolean',
            'min_select' => 'nullable|integer|min:0|max:20',
            'max_select' => 'required|integer|min:1|max:20',
            'sort_order' => 'nullable|integer|min:0|max:10000',
            'request_key' => 'nullable|string|max:100',
        ]);

        $group = $this->toppings->createGroup($data, Auth::guard('web')->id(), $data['request_key'] ?? null);

        return $this->respond($request, 'Đã tạo nhóm topping “'.$group->name.'”.', ['topping_group' => $group], 201);
    }

    /**
     * D03.04 & D03.09: Cập nhật giới hạn chọn cho nhóm topping.
     */
    public function updateToppingGroup(Request $request, int $groupId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:60',
            'required' => 'nullable|boolean',
            'min_select' => 'nullable|integer|min:0|max:20',
            'max_select' => 'sometimes|required|integer|min:1|max:20',
            'sort_order' => 'nullable|integer|min:0|max:10000',
        ]);

        $group = $this->toppings->updateGroup($groupId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật nhóm topping “'.$group->name.'”.', ['topping_group' => $group]);
    }

    /**
     * D03.05, D03.07, D03.08, D03.09: Thêm topping (mã, tên, trạng thái, nhóm, giá, tối đa, nguyên liệu).
     */
    public function storeTopping(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'topping_group_id' => 'nullable|integer',
            'code' => 'nullable|string|max:40',
            'name' => 'required|string|max:60',
            'price' => 'required|integer|min:0|max:100000000',
            'max_quantity' => 'nullable|integer|min:1|max:20',
            'available' => 'nullable|boolean',
            'ingredient_id' => 'nullable|integer',
            'quantity_decimal' => ['nullable', 'regex:/^\d+(\.\d{1,3})?$/'],
            'quantity_milli' => 'nullable|integer|min:1',
            'product_id' => 'nullable|integer',
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'integer',
            'request_key' => 'nullable|string|max:100',
        ]);

        $result = $this->toppings->createTopping($data, Auth::guard('web')->id(), $data['request_key'] ?? null);

        return $this->respond($request, 'Đã thêm topping “'.$data['name'].'”.', $result, 201);
    }

    /**
     * D03.06, D03.07, D03.09: Chỉnh sửa thông tin, giá, giới hạn và thời điểm hiệu lực topping.
     */
    public function updateTopping(Request $request, int $toppingId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'code' => 'nullable|string|max:40',
            'name' => 'sometimes|required|string|max:60',
            'price' => 'sometimes|required|integer|min:0|max:100000000',
            'max_quantity' => 'nullable|integer|min:1|max:20',
            'available' => 'nullable|boolean',
            'effective_at' => 'nullable|date',
            'reason' => 'nullable|string|max:255',
        ]);

        $topping = $this->toppings->updateTopping($toppingId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật topping “'.$topping->name.'”.', ['topping' => $topping]);
    }

    /**
     * D03.18: Bật hoặc tắt thủ công trạng thái còn/hết topping (đồng bộ kênh, không sửa đơn cũ).
     */
    public function toggleToppingAvailability(Request $request, int $toppingId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'available' => 'required|boolean',
            'sync_same_code' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
        ]);

        $topping = $this->toppings->setAvailability(
            $toppingId,
            (bool) $data['available'],
            (bool) ($data['sync_same_code'] ?? false),
            $data['reason'] ?? null,
            Auth::guard('web')->id()
        );

        $msg = $topping->available
            ? 'Đã mở bán lại topping “'.$topping->name.'”.'
            : 'Đã tạm tắt topping “'.$topping->name.'” trên các kênh (đơn cũ giữ nguyên snapshot).';

        return $this->respond($request, $msg, ['topping' => $topping]);
    }

    /**
     * D03.08: Gán topping theo danh sách sản phẩm.
     */
    public function assignToppings(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
            'source_topping_id' => 'nullable|integer',
            'template_value_id' => 'nullable|integer',
            'code' => 'nullable|string|max:40',
            'name' => 'nullable|string|max:60',
            'price' => 'nullable|integer|min:0|max:100000000',
            'max_quantity' => 'nullable|integer|min:1|max:20',
            'available' => 'nullable|boolean',
        ]);

        $assigned = $this->toppings->assignToProducts($data['product_ids'], $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã gán topping cho '.count($assigned).' sản phẩm.', ['assigned' => $assigned]);
    }

    /**
     * D03.17/C03: Liên kết nguyên liệu (topping_recipes) cho topping.
     */
    public function saveToppingRecipe(Request $request, int $toppingId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'ingredient_id' => 'required|integer',
            'quantity_decimal' => ['required', 'regex:/^\d+(\.\d{1,3})?$/'],
        ]);

        $recipe = $this->toppings->saveToppingRecipe(
            $toppingId,
            (int) $data['ingredient_id'],
            (string) $data['quantity_decimal'],
            Auth::guard('web')->id()
        );

        return $this->respond($request, 'Đã lưu định lượng nguyên liệu cho topping.', ['recipe' => $recipe]);
    }

    /**
     * D03.18: Tự động đồng bộ trạng thái còn/hết topping theo tồn kho thực tế.
     */
    public function syncToppingsByStock(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'auto_enable' => 'nullable|boolean',
            'request_key' => 'nullable|string|max:100',
        ]);

        $result = $this->toppings->syncAvailabilityByStock(
            (bool) ($data['auto_enable'] ?? false),
            Auth::guard('web')->id(),
            $data['request_key'] ?? null
        );

        $msg = sprintf(
            'Đã đồng bộ tồn kho topping: tắt %d, bật lại %d.',
            count($result['disabled']),
            count($result['enabled'])
        );

        return $this->respond($request, $msg, $result);
    }

    /**
     * D03.10..D03.15: Tạo nhóm tùy chọn mới (Đường, Đá, Nhiệt độ hoặc nhóm riêng như Sữa, Shot).
     */
    public function storeOptionGroup(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'code' => 'nullable|string|max:40',
            'name' => 'required|string|max:60',
            'required' => 'nullable|boolean',
            'min_select' => 'nullable|integer|min:0|max:20',
            'max_select' => 'nullable|integer|min:1|max:20',
            'sort_order' => 'nullable|integer|min:0|max:10000',
            'values' => 'required',
            'request_key' => 'nullable|string|max:100',
        ]);

        $group = $this->options->createGroup($data, Auth::guard('web')->id(), $data['request_key'] ?? null);

        return $this->respond($request, 'Đã tạo nhóm tùy chọn “'.$group->name.'”.', ['option_group' => $group], 201);
    }

    /**
     * D03.14 & D03.15: Cập nhật ràng buộc bắt buộc/min/max của nhóm tùy chọn.
     */
    public function updateOptionGroup(Request $request, int $groupId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'code' => 'nullable|string|max:40',
            'name' => 'sometimes|required|string|max:60',
            'required' => 'nullable|boolean',
            'min_select' => 'nullable|integer|min:0|max:20',
            'max_select' => 'nullable|integer|min:1|max:20',
            'sort_order' => 'nullable|integer|min:0|max:10000',
        ]);

        $group = $this->options->updateGroup($groupId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật nhóm tùy chọn “'.$group->name.'”.', ['option_group' => $group]);
    }

    /**
     * D03.15: Thiết lập danh sách giá trị mặc định nằm trong giới hạn nhóm.
     */
    public function setOptionDefaults(Request $request, int $groupId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'default_value_ids' => 'nullable|array',
            'default_value_ids.*' => 'integer',
        ]);

        $values = $this->options->setGroupDefaults($groupId, $data['default_value_ids'] ?? [], Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật lựa chọn mặc định của nhóm.', ['values' => $values]);
    }

    /**
     * D03.10..D03.13, D03.16, D03.17: Thêm lựa chọn vào nhóm tùy chọn.
     */
    public function storeOptionValue(Request $request, int $groupId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'name' => 'required|string|max:40',
            'price_delta' => 'nullable|integer|min:0|max:100000000',
            'is_default' => 'nullable|boolean',
            'available' => 'nullable|boolean',
            'ingredient_id' => 'nullable|integer',
            'quantity_decimal' => ['nullable', 'regex:/^-?\d+(\.\d{1,3})?$/'],
            'quantity_milli' => 'nullable|integer',
        ]);

        $value = $this->options->addValue($groupId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã thêm lựa chọn “'.$value->name.'”.', ['option_value' => $value], 201);
    }

    /**
     * D03.15..D03.17: Cập nhật lựa chọn (mặc định, bật/tắt, phụ thu price_delta, liên kết nguyên liệu).
     */
    public function updateOptionValue(Request $request, int $valueId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'action' => 'nullable|in:update,default,toggle',
            'name' => 'sometimes|required|string|max:40',
            'price_delta' => 'nullable|integer|min:0|max:100000000',
            'is_default' => 'nullable|boolean',
            'available' => 'nullable|boolean',
            'ingredient_id' => 'nullable|integer',
            'quantity_decimal' => ['nullable', 'regex:/^-?\d+(\.\d{1,3})?$/'],
            'quantity_milli' => 'nullable|integer',
        ]);

        $value = $this->options->updateValue($valueId, $data, Auth::guard('web')->id());

        return $this->respond($request, 'Đã cập nhật lựa chọn “'.$value->name.'”.', ['option_value' => $value]);
    }

    /**
     * Gán các nhóm tùy chọn cho từng sản phẩm.
     */
    public function assignOptionGroups(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'assignments' => 'nullable|array',
            'assignments.*' => 'array',
            'assignments.*.*' => 'integer',
        ]);

        $count = $this->options->assignToProducts($data['assignments'] ?? [], Auth::guard('web')->id());

        return $this->respond($request, 'Đã lưu cấu hình tùy chọn cho '.$count.' sản phẩm.', ['assigned_products' => $count]);
    }

    /**
     * Xác thực lựa chọn size, topping, nhóm tùy chọn và tính phụ thu hoàn toàn trên server (BR-02).
     */
    public function validateSelection(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.view');

        $data = $request->validate([
            'product_id' => 'required|integer',
            'size_id' => 'nullable|integer',
            'topping_group_id' => 'nullable|integer',
            'topping_ids' => 'nullable|array',
            'topping_ids.*' => 'integer',
            'toppings' => 'nullable|array',
            'option_value_ids' => 'nullable|array',
            'option_value_ids.*' => 'integer',
            'quantity' => 'nullable|integer|min:1|max:100',
        ]);

        $result = $this->validator->validateAndPrice((int) $data['product_id'], $data);

        if ($request->expectsJson()) {
            return response()->json($result, 200);
        }

        return back()->with('validation_preview', $result)->with('success', 'Lựa chọn hợp lệ: '.$result['formatted_line_total']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, string $message, array $payload = [], int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message] + $payload, $status);
        }

        return back()->with('success', $message);
    }
}
