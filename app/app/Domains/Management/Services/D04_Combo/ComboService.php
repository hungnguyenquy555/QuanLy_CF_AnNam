<?php

namespace App\Domains\Management\Services\D04_Combo;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Support\ComboLines;
use App\Support\StockLots;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Nghiệp vụ quản lý Combo (D04.01..D04.12).
 * - Versioning khi đổi thành phần hoặc giá, không sửa hồi tố đơn cũ (BR-04).
 * - Tiền VND dùng số nguyên int/BIGINT (BR-02).
 * - Tồn kho BOM dùng milli-units qua InventoryService (BR-03).
 * - Idempotency qua IdempotencyService::run() (BR-06).
 */
final class ComboService
{
    public const AVAILABLE_CHANNELS = [
        'pos' => 'Tại quầy (POS)',
        'dine_in' => 'Tại bàn / QR',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng',
        'web' => 'Website',
    ];

    public const WEBSITE_CHANNELS = ['web', 'takeaway', 'delivery'];

    public const POS_CHANNELS = ['pos', 'dine_in'];

    public function __construct(
        private readonly ComboPricingService $pricing,
    ) {}

    /**
     * Danh sách combo kèm bộ lọc, khả dụng kho và giá vốn (chỉ khi $withCost = true).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listCombos(array $filters = [], bool $withCost = false): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $channel = trim((string) ($filters['channel'] ?? ''));

        $rawCombos = DB::table('combo_deals')->orderByDesc('id')->get();
        $hydrated = $this->hydrateCollection($rawCombos, $withCost);

        $stats = [
            'total' => $hydrated->count(),
            'active' => $hydrated->where('active', true)->count(),
            'sellable' => $hydrated->filter(fn (object $c): bool => (bool) ($c->availability['sellable'] ?? false))->count(),
            'expired' => $hydrated->filter(fn (object $c): bool => ($c->availability['schedule_status'] ?? '') === 'expired')->count(),
            'inactive' => $hydrated->where('active', false)->count(),
        ];

        $filtered = $hydrated->filter(function (object $combo) use ($q, $status, $channel): bool {
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $haystack = mb_strtolower(($combo->name ?? '').' '.($combo->code ?? '').' '.($combo->description ?? ''));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            if ($status === 'active' && ! $combo->active) {
                return false;
            }
            if ($status === 'inactive' && $combo->active) {
                return false;
            }
            if ($status === 'sellable' && ! ($combo->availability['sellable'] ?? false)) {
                return false;
            }
            if ($status === 'unavailable' && ($combo->availability['sellable'] ?? false)) {
                return false;
            }
            if ($status === 'expired' && ($combo->availability['schedule_status'] ?? '') !== 'expired') {
                return false;
            }
            if ($status === 'scheduled' && ($combo->availability['schedule_status'] ?? '') !== 'scheduled') {
                return false;
            }

            if ($channel !== '' && ! in_array($channel, $combo->channels_list, true)) {
                return false;
            }

            return true;
        })->values();

        return [
            'combos' => $filtered,
            'stats' => $stats,
            'filters' => [
                'q' => $q,
                'status' => $status,
                'channel' => $channel,
            ],
        ];
    }

    /**
     * Chi tiết 1 combo (chỉ tính giá vốn khi $withCost = true).
     */
    public function findComboOrFail(int $id, bool $withCost = false): object
    {
        $row = DB::table('combo_deals')->find($id);
        abort_unless($row !== null, 404, 'Không tìm thấy combo.');

        $combo = $this->hydrateCollection(collect([$row]), $withCost)->first();
        $combo->has_order_usage = $this->hasOrderUsage($row);
        $combo->has_usage_audit = $this->hasUsageAudit($row);
        $combo->can_hard_delete = ! $combo->active && ! $combo->has_order_usage && ! $combo->has_usage_audit;
        $combo->audit_logs = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.subject_type', ['combo_deal', 'combo'])
            ->where('a.subject_id', $id)
            ->orderByDesc('a.id')
            ->limit(25)
            ->get(['a.*', 'u.name as actor_name']);

        return $combo;
    }

    /**
     * D04.01: Tạo combo mới kèm idempotency + transaction + audit.
     *
     * @param  array<string, mixed>  $data
     */
    public function createCombo(array $data, ?string $idempotencyKey = null, ?int $actorId = null): object
    {
        $actorId ??= Auth::guard('web')->id();
        $normalized = $this->prepareAndValidatePayload($data);

        $execute = function () use ($normalized, $actorId): array {
            $code = $normalized['code'] !== ''
                ? $normalized['code']
                : $this->generateUniqueCode($normalized['name']);

            abort_if(
                DB::table('combo_deals')->where('code', $code)->exists(),
                422,
                'Mã combo “'.$code.'” đã tồn tại.'
            );

            $now = now();
            $encodedChoiceGroups = $this->encodeChoiceGroupsPayload(
                $normalized['choice_groups'],
                $normalized['fixed_item_variants']
            );

            $comboId = (int) DB::table('combo_deals')->insertGetId([
                'code' => $code,
                'name' => $normalized['name'],
                'price' => $normalized['price'],
                'description' => $normalized['description'],
                'active' => $normalized['active'],
                'starts_at' => $normalized['starts_at'],
                'ends_at' => $normalized['ends_at'],
                'channels' => json_encode($normalized['channels'], JSON_UNESCAPED_UNICODE),
                'choice_groups' => $encodedChoiceGroups,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($normalized['combo_items'] as $item) {
                DB::table('combo_items')->insert([
                    'combo_id' => $comboId,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $snapshot = $this->captureSnapshot($comboId);
            AuditService::record(
                'd04.combo.created',
                'combo_deal',
                $comboId,
                ['code' => $code, 'version' => 1],
                null,
                $snapshot,
                null,
                null,
                $actorId
            );

            return [
                'resource_type' => 'combo_deal',
                'resource_id' => $comboId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd04.combo.create',
                key: $idempotencyKey,
                payload: $normalized,
                callback: $execute,
                actorId: $actorId
            );

            return $this->findComboOrFail((int) $res['resource_id']);
        }

        $res = DB::transaction($execute, 3);

        return $this->findComboOrFail((int) $res['resource_id']);
    }

    /**
     * D04.02: Cập nhật combo, tự tăng version khi đổi thành phần hoặc giá, lưu audit before/after.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateCombo(int $id, array $data, ?int $actorId = null): object
    {
        $actorId ??= Auth::guard('web')->id();
        $normalized = $this->prepareAndValidatePayload($data, $id);

        DB::transaction(function () use ($id, $normalized, $data, $actorId): void {
            $before = DB::table('combo_deals')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before !== null, 404, 'Không tìm thấy combo.');

            $beforeSnapshot = $this->captureSnapshot($id);

            $code = $normalized['code'] !== '' ? $normalized['code'] : (string) ($before->code ?: $this->generateUniqueCode($normalized['name'], $id));
            abort_if(
                DB::table('combo_deals')->where('code', $code)->where('id', '!=', $id)->exists(),
                422,
                'Mã combo “'.$code.'” đã tồn tại.'
            );

            $priceChanged = (int) $before->price !== $normalized['price'];
            $componentsChanged = $this->haveComponentsChanged($beforeSnapshot, $normalized);
            $currentVersion = max(1, (int) ($before->version ?? 1));
            $newVersion = ($priceChanged || $componentsChanged) ? ($currentVersion + 1) : $currentVersion;

            $now = now();
            $encodedChoiceGroups = $this->encodeChoiceGroupsPayload(
                $normalized['choice_groups'],
                $normalized['fixed_item_variants']
            );

            DB::table('combo_deals')->where('id', $id)->update([
                'code' => $code,
                'name' => $normalized['name'],
                'price' => $normalized['price'],
                'description' => $normalized['description'],
                'active' => $normalized['active'],
                'starts_at' => $normalized['starts_at'],
                'ends_at' => $normalized['ends_at'],
                'channels' => json_encode($normalized['channels'], JSON_UNESCAPED_UNICODE),
                'choice_groups' => $encodedChoiceGroups,
                'version' => $newVersion,
                'updated_at' => $now,
            ]);

            DB::table('combo_items')->where('combo_id', $id)->delete();
            foreach ($normalized['combo_items'] as $item) {
                DB::table('combo_items')->insert([
                    'combo_id' => $id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $afterSnapshot = $this->captureSnapshot($id);
            AuditService::record(
                'd04.combo.updated',
                'combo_deal',
                $id,
                [
                    'code' => $code,
                    'version_before' => $currentVersion,
                    'version_after' => $newVersion,
                    'version_incremented' => $newVersion > $currentVersion,
                    'price_changed' => $priceChanged,
                    'components_changed' => $componentsChanged,
                    'changes' => AuditService::diff(
                        $this->flattenSnapshotForDiff($beforeSnapshot),
                        $this->flattenSnapshotForDiff($afterSnapshot)
                    ),
                ],
                $beforeSnapshot,
                $afterSnapshot,
                isset($data['reason']) ? mb_substr(trim((string) $data['reason']), 0, 255) : null,
                null,
                $actorId
            );
        }, 3);

        return $this->findComboOrFail($id);
    }

    /**
     * D04.02 & D04.08: Bật hoặc tắt trạng thái hoạt động combo.
     */
    public function toggleActive(int $id, ?bool $active = null, ?int $actorId = null): object
    {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($id, $active, $actorId): void {
            $combo = DB::table('combo_deals')->where('id', $id)->lockForUpdate()->first();
            abort_unless($combo !== null, 404, 'Không tìm thấy combo.');

            $newActive = $active ?? ! (bool) $combo->active;

            DB::table('combo_deals')->where('id', $id)->update([
                'active' => $newActive,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd04.combo.toggled',
                'combo_deal',
                $id,
                ['code' => $combo->code, 'active' => $newActive],
                ['active' => (bool) $combo->active],
                ['active' => $newActive],
                null,
                null,
                $actorId
            );
        }, 3);

        return $this->findComboOrFail($id);
    }

    /**
     * D04.02: Chặn xóa cứng (409) nếu combo đang bật hoặc đã phát sinh đơn/audit; chỉ cho xóa combo nháp chưa từng dùng.
     */
    public function deleteCombo(int $id, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($id, $actorId): void {
            $combo = DB::table('combo_deals')->where('id', $id)->lockForUpdate()->first();
            abort_unless($combo !== null, 404, 'Không tìm thấy combo.');

            abort_if(
                (bool) $combo->active,
                409,
                'Không thể xóa combo đang kích hoạt. Vui lòng tắt trạng thái bán trước.'
            );

            abort_if(
                $this->hasOrderUsage($combo),
                409,
                'Combo đã từng được ghi nhận trên đơn hàng, không thể xóa cứng (chỉ cho phép tắt bán).'
            );

            abort_if(
                $this->hasUsageAudit($combo),
                409,
                'Combo đã có lịch sử kích hoạt/kiểm toán, không thể xóa cứng (chỉ cho phép tắt bán).'
            );

            $beforeSnapshot = $this->captureSnapshot($id);

            DB::table('combo_items')->where('combo_id', $id)->delete();
            DB::table('combo_deals')->where('id', $id)->delete();

            AuditService::record(
                'd04.combo.deleted',
                'combo_deal',
                $id,
                ['code' => $combo->code, 'name' => $combo->name],
                $beforeSnapshot,
                null,
                'Xóa combo nháp chưa từng sử dụng',
                null,
                $actorId
            );
        }, 3);
    }

    /**
     * D04.09: Catalog combo hợp lệ cho Website (đang bật, trong hạn, kênh web/takeaway/delivery, đủ tồn kho thành phần bắt buộc).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function catalogForWebsite(?string $channel = null): Collection
    {
        if ($channel !== null && $channel !== '') {
            abort_unless(in_array($channel, self::WEBSITE_CHANNELS, true), 422, 'Kênh website không hợp lệ.');
            $requiredChannels = [$channel];
        } else {
            $requiredChannels = self::WEBSITE_CHANNELS;
        }

        return $this->buildSellableCatalog($requiredChannels, $channel ?: 'web');
    }

    /**
     * D04.10: Catalog combo hợp lệ cho POS.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function catalogForPos(?string $channel = null): Collection
    {
        if ($channel !== null && $channel !== '') {
            abort_unless(array_key_exists($channel, self::AVAILABLE_CHANNELS), 422, 'Kênh bán hàng không hợp lệ.');
            $requiredChannels = [$channel];
        } else {
            $requiredChannels = self::POS_CHANNELS;
        }

        return $this->buildSellableCatalog($requiredChannels, $channel ?: 'pos');
    }

    /**
     * D04.08: Kho hiện có đủ để làm các món này không (màn gọi món dùng để ẩn combo hoặc lựa chọn không làm được).
     *
     * @param  list<array{product_id: int, product_size_id: int|null, quantity: int}>  $lines
     */
    public function hasStockFor(array $lines): bool
    {
        return $this->checkAggregatedStockForLines($lines)['ok'];
    }

    /**
     * D04.05, D04.06, D04.08, D04.10: Xác thực cấu hình lựa chọn combo, kiểm tra tồn kho, phân bổ giá và tách ticket KDS.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateAndSplitSelection(int $comboId, array $input): array
    {
        $comboRow = DB::table('combo_deals')->find($comboId);
        abort_unless($comboRow !== null, 404, 'Không tìm thấy combo.');

        $channel = trim((string) ($input['channel'] ?? 'pos'));
        abort_unless(array_key_exists($channel, self::AVAILABLE_CHANNELS), 422, 'Kênh bán hàng không hợp lệ.');

        $comboQuantity = max(1, (int) ($input['quantity'] ?? 1));
        abort_if($comboQuantity > 50, 422, 'Số lượng combo mỗi lần đặt tối đa 50 gói.');

        $combo = $this->findComboOrFail($comboId, withCost: false);
        $availability = $this->evaluateAvailability($combo, $channel, $comboQuantity);

        if (! $availability['active']) {
            abort(422, 'Combo “'.$combo->name.'” hiện đang tạm tắt.');
        }
        if ($availability['schedule_status'] === 'scheduled') {
            abort(422, 'Combo “'.$combo->name.'” chưa đến thời gian áp dụng.');
        }
        if ($availability['schedule_status'] === 'expired') {
            abort(422, 'Combo “'.$combo->name.'” đã hết hạn áp dụng.');
        }
        if (! $availability['channel_allowed']) {
            abort(422, 'Combo “'.$combo->name.'” không áp dụng cho kênh “'.(self::AVAILABLE_CHANNELS[$channel] ?? $channel).'”.');
        }
        if (! $availability['components_available']) {
            abort(422, implode(' ', $availability['unavailable_reasons']));
        }
        if (! $availability['stock_ok']) {
            abort(422, implode(' ', $availability['unavailable_reasons']));
        }

        // Chuẩn hóa lựa chọn cho choice_groups (D04.06)
        $normalizedSelections = $this->normalizeSelectionInput($input);
        $groupsByCode = [];
        foreach ($combo->choice_groups_list as $group) {
            $groupsByCode[$group['code']] = $group;
        }
        foreach (array_keys($normalizedSelections) as $sentCode) {
            abort_unless(isset($groupsByCode[$sentCode]), 422, 'Nhóm lựa chọn “'.$sentCode.'” không thuộc combo này.');
        }

        $selectedComponents = [];
        $extraPricePerCombo = 0;

        // Tải trước thông tin sản phẩm & size để kiểm tra chặt trên server
        $allOptionProductIds = [];
        $allOptionSizeIds = [];
        foreach ($combo->choice_groups_list as $group) {
            foreach ($group['options'] as $opt) {
                $allOptionProductIds[] = (int) $opt['product_id'];
                if (! empty($opt['product_size_id'])) {
                    $allOptionSizeIds[] = (int) $opt['product_size_id'];
                }
            }
        }
        foreach ($normalizedSelections as $items) {
            foreach ($items as $picked) {
                $allOptionProductIds[] = (int) $picked['product_id'];
                if (! empty($picked['product_size_id'])) {
                    $allOptionSizeIds[] = (int) $picked['product_size_id'];
                }
            }
        }

        $allOptionProductIds = array_values(array_unique(array_filter($allOptionProductIds)));
        $allOptionSizeIds = array_values(array_unique(array_filter($allOptionSizeIds)));

        $productsMap = $allOptionProductIds === []
            ? collect()
            : DB::table('products')->whereIn('id', $allOptionProductIds)->get()->keyBy('id');
        $sizesMap = $allOptionSizeIds === []
            ? collect()
            : DB::table('product_sizes')->whereIn('id', $allOptionSizeIds)->get()->keyBy('id');

        foreach ($combo->choice_groups_list as $group) {
            $groupCode = $group['code'];
            $minSelect = (int) $group['min_select'];
            $maxSelect = (int) $group['max_select'];
            $pickedList = $normalizedSelections[$groupCode] ?? [];
            $pickedCount = count($pickedList);

            abort_if(
                $pickedCount < $minSelect,
                422,
                'Nhóm “'.$group['name'].'” yêu cầu chọn tối thiểu '.$minSelect.' món.'
            );
            abort_if(
                $pickedCount > $maxSelect,
                422,
                'Nhóm “'.$group['name'].'” chỉ được chọn tối đa '.$maxSelect.' món.'
            );

            foreach ($pickedList as $picked) {
                $pid = (int) $picked['product_id'];
                $sid = isset($picked['product_size_id']) && $picked['product_size_id'] !== null ? (int) $picked['product_size_id'] : null;

                $matchedOption = $this->matchAllowedOption($group['options'], $pid, $sid);
                abort_unless(
                    $matchedOption !== null,
                    422,
                    'Món đã chọn không nằm trong danh sách cho phép của nhóm “'.$group['name'].'”.'
                );

                $effectiveSizeId = $sid ?? ($matchedOption['product_size_id'] !== null ? (int) $matchedOption['product_size_id'] : null);
                $product = $productsMap->get($pid);
                abort_unless(
                    $product !== null && $product->discontinued_at === null && (bool) $product->available,
                    422,
                    'Món tự chọn “'.($product?->name ?? '#'.$pid).'” hiện đã ngừng bán hoặc hết món.'
                );

                $size = null;
                if ($effectiveSizeId !== null) {
                    $size = $sizesMap->get($effectiveSizeId);
                    abort_unless(
                        $size !== null && (int) $size->product_id === $pid && (bool) $size->available,
                        422,
                        'Biến thể size của món tự chọn “'.$product->name.'” hiện không khả dụng.'
                    );
                }

                $extraPrice = max(0, (int) ($matchedOption['extra_price'] ?? 0));
                $extraPricePerCombo += $extraPrice;

                $retailUnit = $this->pricing->resolveRetailUnitPrice($product, $size, $channel);
                $selectedComponents[] = [
                    'source' => 'choice',
                    'choice_group_code' => $groupCode,
                    'choice_group_name' => $group['name'],
                    'product_id' => $pid,
                    'product_size_id' => $size ? (int) $size->id : null,
                    'name' => $product->name,
                    'size_name' => $size?->name,
                    'station_code' => $product->station_code ?: 'DEFAULT',
                    'quantity' => $comboQuantity,
                    'retail_unit_price' => $retailUnit,
                    'extra_price_per_unit' => $extraPrice,
                    'weight' => null,
                ];
            }
        }

        // Gộp danh sách thành phần cố định + thành phần khách tự chọn
        $componentLines = [];
        $fixedSizeOverrides = is_array($input['fixed_size_overrides'] ?? null) ? $input['fixed_size_overrides'] : [];

        foreach ($combo->fixed_items as $fixed) {
            $pid = (int) $fixed->product_id;
            $sizeId = $fixed->product_size_id !== null
                ? (int) $fixed->product_size_id
                : (isset($fixedSizeOverrides[$pid]) && $fixedSizeOverrides[$pid] !== '' ? (int) $fixedSizeOverrides[$pid] : null);

            $product = DB::table('products')->find($pid);
            $size = $sizeId !== null ? DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $pid)->where('available', true)->first() : null;
            if ($sizeId !== null && $size === null) {
                abort(422, 'Biến thể size của thành phần cố định “'.$fixed->product_name.'” không hợp lệ.');
            }

            $retailUnit = $this->pricing->resolveRetailUnitPrice($product, $size, $channel);
            $componentLines[] = [
                'source' => 'fixed',
                'choice_group_code' => null,
                'choice_group_name' => null,
                'product_id' => $pid,
                'product_size_id' => $size ? (int) $size->id : null,
                'name' => $product->name,
                'size_name' => $size?->name ?? $fixed->size_name,
                'station_code' => $product->station_code ?: 'DEFAULT',
                'quantity' => (int) $fixed->quantity * $comboQuantity,
                'retail_unit_price' => $retailUnit,
                'extra_price_per_unit' => 0,
                'weight' => $fixed->weight ?? null,
            ];
        }

        foreach ($selectedComponents as $choiceLine) {
            $componentLines[] = $choiceLine;
        }

        abort_if($componentLines === [], 422, 'Combo chưa có thành phần nào để xử lý.');

        // Kiểm tra tồn kho nguyên liệu tổng hợp cho toàn bộ cố định + lựa chọn (D04.08)
        $stockCheck = $this->checkAggregatedStockForLines($componentLines, $channel);
        if (! $stockCheck['ok']) {
            abort(422, implode(' ', $stockCheck['reasons']));
        }

        // Tính tổng tiền combo & phân bổ (D04.05)
        $baseComboTotal = (int) $combo->price * $comboQuantity;
        $extraTotal = $extraPricePerCombo * $comboQuantity;
        $comboTotal = $baseComboTotal + $extraTotal;

        $allocation = $this->pricing->allocateComponents($comboTotal, $componentLines);

        $comboNoteBase = 'COMBO:'.$combo->code.'#v'.$combo->version.' · '.$combo->name;
        $kdsTickets = [];
        foreach ($allocation['lines'] as $line) {
            $note = $comboNoteBase;
            if ($line['source'] === 'choice' && ! empty($line['choice_group_code'])) {
                $note .= ' · Tự chọn ['.$line['choice_group_code'].']';
            }
            if (! empty($line['size_name'])) {
                $note .= ' (Size '.$line['size_name'].')';
            }

            $kdsTickets[] = [
                'product_id' => $line['product_id'],
                'product_size_id' => $line['product_size_id'],
                'name' => $line['name'],
                'size_name' => $line['size_name'],
                'station_code' => $line['station_code'],
                'quantity' => $line['quantity'],
                'source' => $line['source'],
                'choice_group_code' => $line['choice_group_code'],
                'retail_unit_price' => $line['retail_unit_price'],
                'retail_price' => $line['retail_price'],
                'allocated_price' => $line['allocated_price'],
                'allocated_unit_price' => $line['allocated_unit_price'],
                'discount_allocated' => $line['discount_allocated'],
                'refund_amount_per_unit' => $line['refund_amount_per_unit'],
                'refund_amount_full_line' => $line['refund_amount_full_line'],
                'formatted_allocated_price' => $line['formatted_allocated_price'],
                'formatted_discount_allocated' => $line['formatted_discount_allocated'],
                'formatted_refund_per_unit' => $line['formatted_refund_per_unit'],
                'note' => $note,
            ];
        }

        return [
            'valid' => true,
            'combo_id' => (int) $combo->id,
            'combo_code' => $combo->code,
            'combo_name' => $combo->name,
            'combo_version' => (int) $combo->version,
            'channel' => $channel,
            'quantity' => $comboQuantity,
            'base_combo_price' => $baseComboTotal,
            'extra_price_total' => $extraTotal,
            'combo_total' => $allocation['combo_total'],
            'total_retail' => $allocation['total_retail'],
            'total_discount' => $allocation['total_discount'],
            'formatted_combo_total' => MoneyService::formatVnd($allocation['combo_total']),
            'formatted_total_retail' => MoneyService::formatVnd($allocation['total_retail']),
            'formatted_total_discount' => MoneyService::formatVnd($allocation['total_discount']),
            'kds_tickets' => $kdsTickets,
            'refund_policy' => [
                'sum_allocated_equals_combo_total' => array_sum(array_column($kdsTickets, 'allocated_price')) === $allocation['combo_total'],
                'sum_discount_equals_difference' => $allocation['total_retail'] >= $allocation['combo_total']
                    ? array_sum(array_column($kdsTickets, 'discount_allocated')) === ($allocation['total_retail'] - $allocation['combo_total'])
                    : true,
                'items' => array_map(fn (array $t): array => [
                    'product_id' => $t['product_id'],
                    'name' => $t['name'],
                    'quantity' => $t['quantity'],
                    'refund_amount_per_unit' => $t['refund_amount_per_unit'],
                    'refund_amount_full_line' => $t['refund_amount_full_line'],
                ], $kdsTickets),
            ],
        ];
    }

    /**
     * D04.11: Tính giá vốn combo (chỉ dùng cho controller khi đã kiểm tra inventory.cost_view).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function getCostAnalysis(int $comboId, array $input = []): array
    {
        $combo = $this->findComboOrFail($comboId, withCost: false);
        $selectedChoices = null;

        if (! empty($input['selections'])) {
            $validated = $this->validateAndSplitSelection($comboId, $input);
            $selectedChoices = [];
            foreach ($validated['kds_tickets'] as $ticket) {
                if ($ticket['source'] === 'choice') {
                    $selectedChoices[] = [
                        'choice_group_code' => $ticket['choice_group_code'],
                        'product_id' => $ticket['product_id'],
                        'product_size_id' => $ticket['product_size_id'],
                        'quantity' => $ticket['quantity'],
                        'extra_price' => 0,
                    ];
                }
            }
        }

        return $this->pricing->calculateComboCost(
            $combo,
            $combo->fixed_items,
            $combo->choice_groups_list,
            $selectedChoices
        );
    }

    /**
     * D04.12: Thống kê doanh thu combo tách số gói đã bán, doanh thu phân bổ, giá vốn & lợi nhuận (theo quyền).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getSalesStats(array $filters = [], bool $withCost = false): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse((string) $filters['from'])->startOfDay() : null;
        $to = ! empty($filters['to']) ? Carbon::parse((string) $filters['to'])->endOfDay() : null;
        $channel = trim((string) ($filters['channel'] ?? ''));

        $combos = DB::table('combo_deals')->orderBy('name')->get();
        $hydratedCombos = $this->hydrateCollection($combos, $withCost)->keyBy('id');

        $combosByCode = [];
        foreach ($hydratedCombos as $c) {
            if (! empty($c->code)) {
                $combosByCode[mb_strtoupper((string) $c->code)] = $c;
            }
        }

        $hasComboIdCol = Schema::hasColumn('order_items', 'combo_id');

        $query = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->where('o.status', '!=', 'cancelled')
            ->where(function ($sub) use ($hasComboIdCol): void {
                $sub->where('i.options_snapshot', 'like', '%"combo_id"%')
                    ->orWhere('i.note', 'like', '%COMBO:%')
                    ->orWhere('i.note', 'like', '%COMBO_ID:%');
                if ($hasComboIdCol) {
                    $sub->orWhereNotNull('i.combo_id');
                }
            });

        if ($from !== null) {
            $query->where('b.created_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('b.created_at', '<=', $to);
        }
        if ($channel !== '') {
            $query->where('o.channel', $channel);
        }

        $selectCols = [
            'i.id',
            'i.order_batch_id',
            'i.product_id',
            'i.product_size_id',
            'i.unit_price',
            'i.quantity',
            'i.line_total',
            'i.discount_allocated',
            'i.cogs_amount',
            'i.note',
            'i.options_snapshot',
            'b.order_id',
            'o.channel',
        ];
        if ($hasComboIdCol) {
            $selectCols[] = 'i.combo_id';
        }

        $orderItems = $query->get($selectCols);

        $groupedByCombo = [];
        foreach ($orderItems as $item) {
            $matchedCombo = $this->resolveComboFromOrderItem($item, $hydratedCombos, $combosByCode);
            if ($matchedCombo === null) {
                continue;
            }

            $cid = (int) $matchedCombo->id;
            if (! isset($groupedByCombo[$cid])) {
                $groupedByCombo[$cid] = [
                    'combo' => $matchedCombo,
                    'batches' => [],
                    'sold' => [],
                    'order_ids' => [],
                    'allocated_revenue' => 0,
                    'discount_total' => 0,
                    'item_units' => 0,
                    'actual_cogs' => 0,
                    'has_actual_cogs' => false,
                ];
            }

            $qty = max(1, (int) $item->quantity);
            $lineTotal = max(0, (int) $item->line_total);
            $discountAlloc = max(0, (int) ($item->discount_allocated ?? 0));
            $netRevenue = max(0, $lineTotal - $discountAlloc);

            // Món bán từ màn gọi món ghi sẵn đã đặt mấy combo; dòng ghi chú kiểu cũ thì suy ra từ số món.
            if ($sale = ComboLines::of($item->options_snapshot)) {
                $groupedByCombo[$cid]['sold'][$sale['key']] = $sale['quantity'];
            } else {
                $groupedByCombo[$cid]['batches'][(int) $item->order_batch_id] = ($groupedByCombo[$cid]['batches'][(int) $item->order_batch_id] ?? 0) + $qty;
            }
            $groupedByCombo[$cid]['order_ids'][(int) $item->order_id] = true;
            $groupedByCombo[$cid]['allocated_revenue'] += $netRevenue;
            $groupedByCombo[$cid]['discount_total'] += $discountAlloc;
            $groupedByCombo[$cid]['item_units'] += $qty;

            $itemCogs = (int) ($item->cogs_amount ?? 0);
            if ($itemCogs > 0) {
                $groupedByCombo[$cid]['actual_cogs'] += $itemCogs;
                $groupedByCombo[$cid]['has_actual_cogs'] = true;
            }
        }

        $rows = [];
        $summaryPackages = 0;
        $summaryRevenue = 0;
        $summaryDiscount = 0;
        $summaryCogs = 0;
        $summaryHasAnyCogs = false;

        foreach ($groupedByCombo as $cid => $bucket) {
            $combo = $bucket['combo'];
            $unitsPerPackage = $this->unitsPerPackage($combo);

            $packagesSold = (int) array_sum($bucket['sold']);
            foreach ($bucket['batches'] as $batchItemQty) {
                $packagesSold += max(1, intdiv((int) $batchItemQty, max(1, $unitsPerPackage)));
            }

            $allocatedRevenue = (int) $bucket['allocated_revenue'];
            $discountTotal = (int) $bucket['discount_total'];

            $summaryPackages += $packagesSold;
            $summaryRevenue += $allocatedRevenue;
            $summaryDiscount += $discountTotal;

            $row = [
                'combo_id' => $cid,
                'combo_code' => $combo->code,
                'combo_name' => $combo->name,
                'combo_version' => (int) $combo->version,
                'packages_sold' => $packagesSold,
                'orders_count' => count($bucket['order_ids']),
                'item_units_sold' => $bucket['item_units'],
                'allocated_revenue' => $allocatedRevenue,
                'discount_total' => $discountTotal,
                'formatted_revenue' => MoneyService::formatVnd($allocatedRevenue),
                'formatted_discount' => MoneyService::formatVnd($discountTotal),
            ];

            if ($withCost) {
                $estimatedPerPackage = $combo->cost_summary['estimated_cost'] ?? null;
                $estimatedCogsTotal = $estimatedPerPackage !== null ? ((int) $estimatedPerPackage * $packagesSold) : null;
                $effectiveCogs = $bucket['has_actual_cogs'] ? (int) $bucket['actual_cogs'] : $estimatedCogsTotal;

                $grossProfit = $effectiveCogs !== null ? ($allocatedRevenue - $effectiveCogs) : null;
                $grossMarginPct = ($effectiveCogs !== null && $allocatedRevenue > 0)
                    ? bcdiv(bcmul((string) ($allocatedRevenue - $effectiveCogs), '100', 4), (string) $allocatedRevenue, 1)
                    : null;

                if ($effectiveCogs !== null) {
                    $summaryCogs += $effectiveCogs;
                    $summaryHasAnyCogs = true;
                }

                $row['actual_cogs'] = $bucket['has_actual_cogs'] ? (int) $bucket['actual_cogs'] : null;
                $row['estimated_cogs'] = $estimatedCogsTotal;
                $row['cogs_total'] = $effectiveCogs;
                $row['gross_profit'] = $grossProfit;
                $row['gross_margin_pct'] = $grossMarginPct;
                $row['formatted_cogs'] = $effectiveCogs !== null ? MoneyService::formatVnd($effectiveCogs) : 'Chưa có dữ liệu';
                $row['formatted_gross_profit'] = $grossProfit !== null ? MoneyService::formatVnd($grossProfit) : 'Chưa có dữ liệu';
            }

            $rows[] = $row;
        }

        usort($rows, fn (array $a, array $b): int => $b['allocated_revenue'] <=> $a['allocated_revenue']);

        $summary = [
            'packages_sold' => $summaryPackages,
            'allocated_revenue' => $summaryRevenue,
            'discount_total' => $summaryDiscount,
            'formatted_revenue' => MoneyService::formatVnd($summaryRevenue),
            'formatted_discount' => MoneyService::formatVnd($summaryDiscount),
        ];

        if ($withCost) {
            $summaryProfit = $summaryHasAnyCogs ? ($summaryRevenue - $summaryCogs) : null;
            $summaryMargin = ($summaryHasAnyCogs && $summaryRevenue > 0)
                ? bcdiv(bcmul((string) ($summaryRevenue - $summaryCogs), '100', 4), (string) $summaryRevenue, 1)
                : null;

            $summary['cogs_total'] = $summaryHasAnyCogs ? $summaryCogs : null;
            $summary['gross_profit'] = $summaryProfit;
            $summary['gross_margin_pct'] = $summaryMargin;
            $summary['formatted_cogs'] = $summaryHasAnyCogs ? MoneyService::formatVnd($summaryCogs) : 'Chưa có dữ liệu';
            $summary['formatted_gross_profit'] = $summaryProfit !== null ? MoneyService::formatVnd($summaryProfit) : 'Chưa có dữ liệu';
        }

        return [
            'has_data' => $rows !== [],
            'empty_message' => 'Chưa có dữ liệu',
            'rows' => $rows,
            'summary' => $summary,
            'filters' => [
                'from' => $from?->toDateString() ?? '',
                'to' => $to?->toDateString() ?? '',
                'channel' => $channel,
            ],
        ];
    }

    /**
     * Đánh giá khả dụng tổng thể của 1 combo đã hydrate (active, lịch hiệu lực, kênh, thành phần bắt buộc, tồn kho).
     *
     * @return array<string, mixed>
     */
    public function evaluateAvailability(
        object $combo,
        ?string $channel = null,
        int $quantity = 1,
        ?Carbon $at = null,
        ?Collection $productsMap = null,
        ?Collection $sizesMap = null,
        ?Collection $ingredientsMap = null,
        ?bool $hasActiveWarehouse = null,
        ?array $lotIngredientIds = null
    ): array {
        $now = $at ?? now();
        $active = (bool) $combo->active;
        $reasons = [];

        if (! $active) {
            $reasons[] = 'Combo đang tạm tắt.';
        }

        $scheduleStatus = 'active';
        $inSchedule = true;
        if (! empty($combo->starts_at)) {
            $startsAt = Carbon::parse((string) $combo->starts_at);
            if ($now->lt($startsAt)) {
                $inSchedule = false;
                $scheduleStatus = 'scheduled';
                $reasons[] = 'Chưa đến thời gian áp dụng.';
            }
        }
        if ($inSchedule && ! empty($combo->ends_at)) {
            $endsAt = Carbon::parse((string) $combo->ends_at);
            if ($now->gt($endsAt)) {
                $inSchedule = false;
                $scheduleStatus = 'expired';
                $reasons[] = 'Combo đã hết hạn.';
            }
        }

        $channelsList = $combo->channels_list ?? $this->decodeChannels($combo->channels ?? null);
        $channelAllowed = true;
        if ($channel !== null && $channel !== '') {
            if ($channel === 'website_any') {
                $channelAllowed = count(array_intersect($channelsList, self::WEBSITE_CHANNELS)) > 0;
            } elseif ($channel === 'pos_any') {
                $channelAllowed = count(array_intersect($channelsList, self::POS_CHANNELS)) > 0;
            } else {
                $channelAllowed = in_array($channel, $channelsList, true);
            }
            if (! $channelAllowed) {
                $reasons[] = 'Không mở bán trên kênh đã chọn.';
            }
        }

        $fixedItems = $combo->fixed_items ?? [];
        $choiceGroups = $combo->choice_groups_list ?? [];

        if ($productsMap === null || $sizesMap === null) {
            $pids = [];
            $sids = [];
            foreach ($fixedItems as $f) {
                $pids[] = (int) $f->product_id;
                if ($f->product_size_id !== null) {
                    $sids[] = (int) $f->product_size_id;
                }
            }
            foreach ($choiceGroups as $g) {
                foreach ($g['options'] ?? [] as $o) {
                    $pids[] = (int) $o['product_id'];
                    if (! empty($o['product_size_id'])) {
                        $sids[] = (int) $o['product_size_id'];
                    }
                }
            }
            $pids = array_values(array_unique($pids));
            $sids = array_values(array_unique($sids));
            $productsMap ??= $pids === [] ? collect() : DB::table('products')->whereIn('id', $pids)->get()->keyBy('id');
            $sizesMap ??= $sids === [] ? collect() : DB::table('product_sizes')->whereIn('id', $sids)->get()->keyBy('id');
        }

        $componentsAvailable = true;
        $fixedLinesForStock = [];
        foreach ($fixedItems as $fixed) {
            $pid = (int) $fixed->product_id;
            $sid = $fixed->product_size_id !== null ? (int) $fixed->product_size_id : null;
            $product = $productsMap->get($pid);

            if (! $product || $product->discontinued_at !== null || ! (bool) $product->available) {
                $componentsAvailable = false;
                $reasons[] = 'Thành phần bắt buộc “'.($product?->name ?? '#'.$pid).'” hiện hết món hoặc ngừng bán.';

                continue;
            }

            if ($sid !== null) {
                $size = $sizesMap->get($sid);
                if (! $size || (int) $size->product_id !== $pid || ! (bool) $size->available) {
                    $componentsAvailable = false;
                    $reasons[] = 'Size thành phần “'.$product->name.'” hiện không khả dụng.';

                    continue;
                }
            }

            $fixedLinesForStock[] = [
                'product_id' => $pid,
                'product_size_id' => $sid,
                'quantity' => max(1, (int) $fixed->quantity) * max(1, $quantity),
            ];
        }

        $stockCheck = $this->checkAggregatedStockForLines(
            $fixedLinesForStock,
            in_array($channel, ['dine_in', 'takeaway', 'delivery'], true) ? $channel : null,
            $ingredientsMap,
            $hasActiveWarehouse,
            $lotIngredientIds
        );

        if (! $stockCheck['ok']) {
            $reasons = array_merge($reasons, $stockCheck['reasons']);
        }

        // Kiểm tra nhóm lựa chọn bắt buộc có đủ số lượng lựa chọn khả dụng không
        $choiceGroupsFeasible = true;
        foreach ($choiceGroups as $group) {
            $minSelect = (int) ($group['min_select'] ?? 0);
            if ($minSelect <= 0) {
                continue;
            }
            $sellableCount = 0;
            foreach ($group['options'] ?? [] as $opt) {
                $pid = (int) $opt['product_id'];
                $sid = isset($opt['product_size_id']) && $opt['product_size_id'] !== null ? (int) $opt['product_size_id'] : null;
                $product = $productsMap->get($pid);
                if (! $product || $product->discontinued_at !== null || ! (bool) $product->available) {
                    continue;
                }
                if ($sid !== null) {
                    $size = $sizesMap->get($sid);
                    if (! $size || (int) $size->product_id !== $pid || ! (bool) $size->available) {
                        continue;
                    }
                }
                $optStock = $this->checkAggregatedStockForLines(
                    [['product_id' => $pid, 'product_size_id' => $sid, 'quantity' => max(1, $quantity)]],
                    null,
                    $ingredientsMap,
                    $hasActiveWarehouse,
                    $lotIngredientIds
                );
                if ($optStock['ok']) {
                    $sellableCount++;
                }
            }
            if ($sellableCount < $minSelect) {
                $choiceGroupsFeasible = false;
                $reasons[] = 'Nhóm lựa chọn “'.$group['name'].'” không đủ món khả dụng (cần tối thiểu '.$minSelect.').';
            }
        }

        $sellable = $active && $inSchedule && $channelAllowed && $componentsAvailable && $stockCheck['ok'] && $choiceGroupsFeasible;

        return [
            'sellable' => $sellable,
            'active' => $active,
            'in_schedule' => $inSchedule,
            'schedule_status' => $scheduleStatus,
            'channel_allowed' => $channelAllowed,
            'components_available' => $componentsAvailable,
            'stock_ok' => $stockCheck['ok'],
            'choice_groups_feasible' => $choiceGroupsFeasible,
            'unavailable_reasons' => array_values(array_unique($reasons)),
            'missing_ingredients' => $stockCheck['missing'],
        ];
    }

    /**
     * @param  list<string>  $requiredChannels
     * @return Collection<int, array<string, mixed>>
     */
    private function buildSellableCatalog(array $requiredChannels, string $pricingChannel): Collection
    {
        $rawCombos = DB::table('combo_deals')->where('active', true)->orderBy('name')->get();
        $hydrated = $this->hydrateCollection($rawCombos, withCost: false);

        return $hydrated->filter(function (object $combo) use ($requiredChannels): bool {
            if (! ($combo->availability['sellable'] ?? false)) {
                return false;
            }

            return count(array_intersect($combo->channels_list, $requiredChannels)) > 0;
        })->map(function (object $combo) use ($pricingChannel): array {
            $fixedItems = array_map(fn (object $item): array => [
                'product_id' => (int) $item->product_id,
                'product_size_id' => $item->product_size_id,
                'product_name' => $item->product_name,
                'size_name' => $item->size_name,
                'station_code' => $item->station_code,
                'quantity' => (int) $item->quantity,
                'retail_unit_price' => (int) $item->retail_unit_price,
            ], $combo->fixed_items);

            return [
                'id' => (int) $combo->id,
                'code' => $combo->code,
                'name' => $combo->name,
                'description' => $combo->description,
                'price' => (int) $combo->price,
                'formatted_price' => MoneyService::formatVnd((int) $combo->price),
                'total_retail_price' => (int) $combo->total_retail_price,
                'savings_amount' => (int) $combo->savings_amount,
                'version' => (int) $combo->version,
                'starts_at' => $combo->starts_at,
                'ends_at' => $combo->ends_at,
                'channels' => $combo->channels_list,
                'channel_context' => $pricingChannel,
                'sellable' => true,
                'fixed_items' => $fixedItems,
                'choice_groups' => $combo->choice_groups_list,
            ];
        })->values();
    }

    /**
     * Hydrate tập combo cùng lúc, tránh N+1 query.
     *
     * @param  Collection<int, object>  $rawCombos
     * @return Collection<int, object>
     */
    private function hydrateCollection(Collection $rawCombos, bool $withCost = false): Collection
    {
        if ($rawCombos->isEmpty()) {
            return collect();
        }

        $comboIds = $rawCombos->pluck('id')->all();
        $comboItemsByCombo = DB::table('combo_items')
            ->whereIn('combo_id', $comboIds)
            ->orderBy('id')
            ->get()
            ->groupBy('combo_id');

        $productIds = [];
        $sizeIds = [];

        foreach ($comboItemsByCombo as $items) {
            foreach ($items as $item) {
                $productIds[] = (int) $item->product_id;
            }
        }

        $decodedMetaByCombo = [];
        foreach ($rawCombos as $row) {
            $meta = $this->decodeChoiceGroupsAndMeta($row->choice_groups ?? null);
            $decodedMetaByCombo[$row->id] = $meta;
            foreach ($meta['fixed_item_variants'] as $v) {
                $productIds[] = (int) ($v['product_id'] ?? 0);
                if (! empty($v['product_size_id'])) {
                    $sizeIds[] = (int) $v['product_size_id'];
                }
            }
            foreach ($meta['groups'] as $g) {
                foreach ($g['options'] ?? [] as $opt) {
                    $productIds[] = (int) ($opt['product_id'] ?? 0);
                    if (! empty($opt['product_size_id'])) {
                        $sizeIds[] = (int) $opt['product_size_id'];
                    }
                }
            }
        }

        $productIds = array_values(array_unique(array_filter($productIds)));
        $sizeIds = array_values(array_unique(array_filter($sizeIds)));

        $productsMap = $productIds === []
            ? collect()
            : DB::table('products')->whereIn('id', $productIds)->get()->keyBy('id');
        $sizesMap = $sizeIds === []
            ? collect()
            : DB::table('product_sizes')->whereIn('id', $sizeIds)->get()->keyBy('id');
        $ingredientsMap = DB::table('ingredients')->get()->keyBy('id');
        $hasActiveWarehouse = DB::table('warehouses')->where('active', true)->exists();
        $lotIngredientIds = DB::table('stock_lots')->distinct()->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all();

        $now = now();

        return $rawCombos->map(function (object $row) use (
            $comboItemsByCombo,
            $decodedMetaByCombo,
            $productsMap,
            $sizesMap,
            $ingredientsMap,
            $hasActiveWarehouse,
            $lotIngredientIds,
            $now,
            $withCost
        ): object {
            $meta = $decodedMetaByCombo[$row->id] ?? ['groups' => [], 'fixed_item_variants' => []];
            $variantsByProduct = [];
            foreach ($meta['fixed_item_variants'] as $v) {
                $variantsByProduct[(int) $v['product_id']] = $v;
            }

            $fixedItems = [];
            $allocationSeed = [];
            $totalFixedRetail = 0;

            foreach ($comboItemsByCombo->get($row->id, collect()) as $ci) {
                $pid = (int) $ci->product_id;
                $variant = $variantsByProduct[$pid] ?? null;
                $sid = $variant && ! empty($variant['product_size_id']) ? (int) $variant['product_size_id'] : null;
                $weight = $variant && ! empty($variant['weight']) ? (int) $variant['weight'] : null;

                $product = $productsMap->get($pid);
                $size = $sid !== null ? $sizesMap->get($sid) : null;
                $retailUnit = $product ? $this->pricing->resolveRetailUnitPrice($product, $size) : 0;
                $qty = max(1, (int) $ci->quantity);
                $retailTotal = $retailUnit * $qty;
                $totalFixedRetail += $retailTotal;

                $fixedObj = (object) [
                    'id' => (int) $ci->id,
                    'combo_id' => (int) $row->id,
                    'product_id' => $pid,
                    'product_size_id' => $size ? (int) $size->id : $sid,
                    'product_name' => $product?->name ?? ('Món #'.$pid),
                    'size_name' => $size?->name,
                    'station_code' => $product?->station_code ?: 'DEFAULT',
                    'quantity' => $qty,
                    'retail_unit_price' => $retailUnit,
                    'retail_total' => $retailTotal,
                    'available' => $product ? ($product->discontinued_at === null && (bool) $product->available) : false,
                    'discontinued_at' => $product?->discontinued_at,
                    'weight' => $weight,
                ];
                $fixedItems[] = $fixedObj;

                $allocationSeed[] = [
                    'source' => 'fixed',
                    'product_id' => $pid,
                    'product_size_id' => $fixedObj->product_size_id,
                    'name' => $fixedObj->product_name,
                    'size_name' => $fixedObj->size_name,
                    'station_code' => $fixedObj->station_code,
                    'quantity' => $qty,
                    'retail_unit_price' => $retailUnit,
                    'weight' => $weight,
                ];
            }

            $enrichedGroups = [];
            $minChoiceRetail = 0;
            foreach ($meta['groups'] as $group) {
                $enrichedOptions = [];
                $optionPrices = [];
                foreach ($group['options'] ?? [] as $opt) {
                    $pid = (int) ($opt['product_id'] ?? 0);
                    $sid = isset($opt['product_size_id']) && $opt['product_size_id'] !== null ? (int) $opt['product_size_id'] : null;
                    $product = $productsMap->get($pid);
                    $size = $sid !== null ? $sizesMap->get($sid) : null;
                    $retailUnit = $product ? $this->pricing->resolveRetailUnitPrice($product, $size) : 0;
                    $optionPrices[] = $retailUnit;

                    $enrichedOptions[] = [
                        'product_id' => $pid,
                        'product_size_id' => $sid,
                        'product_name' => $product?->name ?? ('Món #'.$pid),
                        'size_name' => $size?->name,
                        'station_code' => $product?->station_code ?: 'DEFAULT',
                        'retail_price' => $retailUnit,
                        'extra_price' => max(0, (int) ($opt['extra_price'] ?? 0)),
                        'available' => $product ? ($product->discontinued_at === null && (bool) $product->available) : false,
                    ];
                }
                sort($optionPrices);
                $minSelect = (int) ($group['min_select'] ?? 0);
                if ($minSelect > 0) {
                    $minChoiceRetail += array_sum(array_slice($optionPrices, 0, $minSelect));
                }

                $enrichedGroups[] = [
                    'code' => $group['code'],
                    'name' => $group['name'],
                    'min_select' => $minSelect,
                    'max_select' => (int) ($group['max_select'] ?? 1),
                    'options' => $enrichedOptions,
                ];
            }

            $channelsList = $this->decodeChannels($row->channels ?? null);
            $totalRetail = $totalFixedRetail + $minChoiceRetail;

            $hydrated = (object) [
                'id' => (int) $row->id,
                'code' => (string) ($row->code ?? ''),
                'name' => (string) $row->name,
                'price' => (int) $row->price,
                'formatted_price' => MoneyService::formatVnd((int) $row->price),
                'description' => $row->description,
                'active' => (bool) $row->active,
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'channels' => $row->channels,
                'channels_list' => $channelsList,
                'choice_groups' => $row->choice_groups,
                'choice_groups_list' => $enrichedGroups,
                'fixed_items' => $fixedItems,
                'total_retail_price' => $totalRetail,
                'formatted_retail_price' => MoneyService::formatVnd($totalRetail),
                'savings_amount' => max(0, $totalRetail - (int) $row->price),
                'formatted_savings' => MoneyService::formatVnd(max(0, $totalRetail - (int) $row->price)),
                'version' => max(1, (int) ($row->version ?? 1)),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];

            $hydrated->availability = $this->evaluateAvailability(
                $hydrated,
                null,
                1,
                $now,
                $productsMap,
                $sizesMap,
                $ingredientsMap,
                $hasActiveWarehouse,
                $lotIngredientIds
            );

            $hydrated->allocation_preview = $allocationSeed !== []
                ? $this->pricing->allocateComponents((int) $row->price, $allocationSeed)
                : ['combo_total' => (int) $row->price, 'total_retail' => 0, 'total_discount' => 0, 'lines' => []];

            if ($withCost) {
                $hydrated->cost_summary = $this->pricing->calculateComboCost($hydrated, $fixedItems, $enrichedGroups);
            }

            return $hydrated;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepareAndValidatePayload(array $data, ?int $comboId = null): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        abort_if($name === '' || mb_strlen($name) > 120, 422, 'Tên combo phải từ 1 đến 120 ký tự.');

        $rawCode = isset($data['code']) ? trim((string) $data['code']) : '';
        $code = $rawCode !== '' ? mb_strtoupper($rawCode) : '';
        if ($code !== '') {
            abort_unless(preg_match('/^[A-Za-z0-9_-]{2,40}$/', $code) === 1, 422, 'Mã combo chỉ gồm chữ, số, gạch ngang (-) hoặc gạch dưới (_), từ 2–40 ký tự.');
        }

        $price = (int) $data['price'];
        abort_if($price < 0, 422, 'Giá combo phải lớn hơn hoặc bằng 0.');

        $startsAt = ! empty($data['starts_at']) ? Carbon::parse((string) $data['starts_at'])->format('Y-m-d H:i:s') : null;
        $endsAt = ! empty($data['ends_at']) ? Carbon::parse((string) $data['ends_at'])->format('Y-m-d H:i:s') : null;
        if ($startsAt !== null && $endsAt !== null) {
            abort_if(Carbon::parse($endsAt)->lt(Carbon::parse($startsAt)), 422, 'Thời gian kết thúc phải sau hoặc bằng thời gian bắt đầu.');
        }

        $channels = $this->normalizeChannels($data['channels'] ?? null, defaultAll: ! array_key_exists('channels', $data));

        // Chuẩn hóa thành phần cố định (D04.03 & D04.04)
        $rawItems = $this->extractRawFixedItems($data);
        $rawChoiceGroups = $this->extractRawChoiceGroups($data);

        abort_if($rawItems === [] && $rawChoiceGroups === [], 422, 'Combo phải có ít nhất 1 sản phẩm thành phần cố định hoặc 1 nhóm món tự chọn.');

        $allPids = [];
        $allSids = [];
        foreach ($rawItems as $item) {
            $allPids[] = (int) ($item['product_id'] ?? 0);
            if (! empty($item['product_size_id'])) {
                $allSids[] = (int) $item['product_size_id'];
            }
        }
        foreach ($rawChoiceGroups as $grp) {
            foreach ($grp['options'] ?? [] as $opt) {
                $allPids[] = (int) ($opt['product_id'] ?? 0);
                if (! empty($opt['product_size_id'])) {
                    $allSids[] = (int) $opt['product_size_id'];
                }
            }
        }

        $allPids = array_values(array_unique(array_filter($allPids)));
        $allSids = array_values(array_unique(array_filter($allSids)));

        $productsMap = $allPids === [] ? collect() : DB::table('products')->whereIn('id', $allPids)->get()->keyBy('id');
        $sizesMap = $allSids === [] ? collect() : DB::table('product_sizes')->whereIn('id', $allSids)->get()->keyBy('id');

        $comboItems = [];
        $fixedVariants = [];
        $seenFixedProducts = [];

        foreach ($rawItems as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 1);
            $sid = isset($item['product_size_id']) && $item['product_size_id'] !== '' && $item['product_size_id'] !== null
                ? (int) $item['product_size_id']
                : null;
            $weight = isset($item['weight']) && $item['weight'] !== '' && (int) $item['weight'] > 0 ? (int) $item['weight'] : null;

            abort_if($qty < 1 || $qty > 99, 422, 'Số lượng mỗi thành phần trong combo phải từ 1 đến 99.');
            $product = $productsMap->get($pid);
            abort_unless($product !== null, 422, 'Sản phẩm thành phần #'.$pid.' không tồn tại.');
            abort_if($product->discontinued_at !== null, 422, 'Sản phẩm “'.$product->name.'” đã ngừng kinh doanh, không thể đưa vào combo.');

            if ($sid !== null) {
                $size = $sizesMap->get($sid);
                abort_unless($size !== null && (int) $size->product_id === $pid && (bool) $size->available, 422, 'Biến thể size đã chọn cho “'.$product->name.'” không hợp lệ hoặc đang tắt.');
            }

            if (isset($seenFixedProducts[$pid])) {
                $existingIdx = $seenFixedProducts[$pid];
                $comboItems[$existingIdx]['quantity'] = min(99, $comboItems[$existingIdx]['quantity'] + $qty);
            } else {
                $seenFixedProducts[$pid] = count($comboItems);
                $comboItems[] = [
                    'product_id' => $pid,
                    'quantity' => $qty,
                ];
            }

            if ($sid !== null || $weight !== null) {
                $fixedVariants[$pid] = [
                    'product_id' => $pid,
                    'product_size_id' => $sid,
                    'weight' => $weight,
                ];
            }
        }

        // Chuẩn hóa nhóm tự chọn (D04.06)
        $choiceGroups = [];
        $seenGroupCodes = [];

        foreach ($rawChoiceGroups as $idx => $grp) {
            $gName = trim((string) ($grp['name'] ?? ''));
            abort_if($gName === '' || mb_strlen($gName) > 80, 422, 'Tên nhóm lựa chọn phải từ 1 đến 80 ký tự.');

            $rawGCode = trim((string) ($grp['code'] ?? ''));
            $gCode = $rawGCode !== '' ? mb_strtoupper(preg_replace('/[^A-Za-z0-9_-]+/', '_', $rawGCode) ?: '') : ('GRP_'.($idx + 1));
            abort_if($gCode === '', 422, 'Mã nhóm lựa chọn không hợp lệ.');
            abort_if(isset($seenGroupCodes[$gCode]), 422, 'Mã nhóm lựa chọn “'.$gCode.'” bị trùng trong combo.');
            $seenGroupCodes[$gCode] = true;

            $minSelect = max(0, (int) ($grp['min_select'] ?? 1));
            $maxSelect = max(1, (int) ($grp['max_select'] ?? 1));
            abort_if($maxSelect < $minSelect, 422, 'Nhóm “'.$gName.'”: số chọn tối đa (max_select) phải >= tối thiểu (min_select).');

            $rawOpts = is_array($grp['options'] ?? null) ? $grp['options'] : [];
            abort_if(count($rawOpts) === 0, 422, 'Nhóm “'.$gName.'” phải có ít nhất 1 món lựa chọn.');
            abort_if(count($rawOpts) < $minSelect, 422, 'Nhóm “'.$gName.'” có số món ít hơn yêu cầu tối thiểu ('.$minSelect.').');

            $options = [];
            foreach ($rawOpts as $opt) {
                $optPid = (int) ($opt['product_id'] ?? 0);
                $optSid = isset($opt['product_size_id']) && $opt['product_size_id'] !== '' && $opt['product_size_id'] !== null
                    ? (int) $opt['product_size_id']
                    : null;
                $extraPrice = (int) ($opt['extra_price'] ?? 0);
                abort_if($extraPrice < 0, 422, 'Phụ thu món tự chọn không được âm.');

                $product = $productsMap->get($optPid);
                abort_unless($product !== null, 422, 'Món tự chọn #'.$optPid.' không tồn tại.');
                abort_if($product->discontinued_at !== null, 422, 'Món tự chọn “'.$product->name.'” đã ngừng kinh doanh.');

                if ($optSid !== null) {
                    $size = $sizesMap->get($optSid);
                    abort_unless($size !== null && (int) $size->product_id === $optPid && (bool) $size->available, 422, 'Size của món tự chọn “'.$product->name.'” không hợp lệ.');
                }

                $options[] = [
                    'product_id' => $optPid,
                    'product_size_id' => $optSid,
                    'extra_price' => $extraPrice,
                ];
            }

            $choiceGroups[] = [
                'code' => $gCode,
                'name' => $gName,
                'min_select' => $minSelect,
                'max_select' => $maxSelect,
                'options' => $options,
            ];
        }

        return [
            'code' => $code,
            'name' => $name,
            'price' => $price,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? mb_substr(trim((string) $data['description']), 0, 1000) : null,
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'channels' => $channels,
            'combo_items' => $comboItems,
            'fixed_item_variants' => array_values($fixedVariants),
            'choice_groups' => $choiceGroups,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function extractRawFixedItems(array $data): array
    {
        if (! empty($data['items']) && is_array($data['items'])) {
            $out = [];
            foreach ($data['items'] as $row) {
                if (! is_array($row) || empty($row['product_id'])) {
                    continue;
                }
                $out[] = $row;
            }

            return $out;
        }

        if (! empty($data['product_ids']) && is_array($data['product_ids'])) {
            $quantities = is_array($data['quantities'] ?? null) ? $data['quantities'] : [];
            $sizes = is_array($data['product_size_ids'] ?? null) ? $data['product_size_ids'] : [];
            $out = [];
            foreach ($data['product_ids'] as $pid) {
                $id = (int) $pid;
                if ($id <= 0) {
                    continue;
                }
                $out[] = [
                    'product_id' => $id,
                    'product_size_id' => $sizes[$id] ?? null,
                    'quantity' => (int) ($quantities[$id] ?? 1),
                ];
            }

            return $out;
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function extractRawChoiceGroups(array $data): array
    {
        if (isset($data['choice_groups']) && is_array($data['choice_groups'])) {
            return array_values($data['choice_groups']);
        }

        if (isset($data['choice_groups_json']) && is_string($data['choice_groups_json']) && trim($data['choice_groups_json']) !== '') {
            $decoded = json_decode($data['choice_groups_json'], true);
            abort_unless(is_array($decoded), 422, 'Cấu hình JSON nhóm món tự chọn không hợp lệ.');

            return array_values($decoded);
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  list<array<string, mixed>>  $fixedVariants
     */
    private function encodeChoiceGroupsPayload(array $groups, array $fixedVariants): ?string
    {
        if ($groups === [] && $fixedVariants === []) {
            return null;
        }

        if ($fixedVariants === []) {
            return json_encode($groups, JSON_UNESCAPED_UNICODE);
        }

        return json_encode([
            'groups' => $groups,
            'fixed_item_variants' => $fixedVariants,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{groups: list<array<string, mixed>>, fixed_item_variants: list<array<string, mixed>>}
     */
    private function decodeChoiceGroupsAndMeta(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['groups' => [], 'fixed_item_variants' => []];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return ['groups' => [], 'fixed_item_variants' => []];
        }

        if (array_key_exists('groups', $decoded) || array_key_exists('fixed_item_variants', $decoded)) {
            return [
                'groups' => array_values(is_array($decoded['groups'] ?? null) ? $decoded['groups'] : []),
                'fixed_item_variants' => array_values(is_array($decoded['fixed_item_variants'] ?? null) ? $decoded['fixed_item_variants'] : []),
            ];
        }

        return [
            'groups' => array_values(array_filter($decoded, 'is_array')),
            'fixed_item_variants' => [],
        ];
    }

    /**
     * @return list<string>
     */
    private function decodeChannels(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return array_keys(self::AVAILABLE_CHANNELS);
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return array_keys(self::AVAILABLE_CHANNELS);
        }

        return array_values(array_intersect($decoded, array_keys(self::AVAILABLE_CHANNELS)));
    }

    /**
     * @return list<string>
     */
    private function normalizeChannels(mixed $channels, bool $defaultAll = true): array
    {
        if ($channels === null && $defaultAll) {
            return array_keys(self::AVAILABLE_CHANNELS);
        }
        if (! is_array($channels)) {
            return [];
        }

        $allowed = array_keys(self::AVAILABLE_CHANNELS);
        $clean = [];
        foreach ($channels as $ch) {
            $val = trim((string) $ch);
            if (in_array($val, $allowed, true) && ! in_array($val, $clean, true)) {
                $clean[] = $val;
            }
        }

        return $clean;
    }

    private function generateUniqueCode(string $name, ?int $ignoreId = null): string
    {
        $slug = Str::upper(Str::slug($name, ''));
        $prefix = 'CB-'.substr($slug !== '' ? $slug : 'COMBO', 0, 8);
        $candidate = $prefix;
        $counter = 1;

        while (
            DB::table('combo_deals')
                ->where('code', $candidate)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $counter++;
            $candidate = $prefix.'-'.$counter;
        }

        return $candidate;
    }

    /**
     * @return array<string, mixed>
     */
    private function captureSnapshot(int $comboId): array
    {
        $combo = DB::table('combo_deals')->find($comboId);
        $items = DB::table('combo_items')->where('combo_id', $comboId)->orderBy('product_id')->get(['product_id', 'quantity'])->map(fn ($r) => (array) $r)->all();
        $meta = $this->decodeChoiceGroupsAndMeta($combo->choice_groups ?? null);

        return [
            'id' => (int) $combo->id,
            'code' => $combo->code,
            'name' => $combo->name,
            'price' => (int) $combo->price,
            'description' => $combo->description,
            'active' => (bool) $combo->active,
            'starts_at' => $combo->starts_at,
            'ends_at' => $combo->ends_at,
            'channels' => $this->decodeChannels($combo->channels ?? null),
            'version' => (int) ($combo->version ?? 1),
            'combo_items' => $items,
            'fixed_item_variants' => $meta['fixed_item_variants'],
            'choice_groups' => $meta['groups'],
        ];
    }

    /**
     * AuditService::diff() ép kiểu chuỗi từng khóa nên cần serialize các mảng lồng nhau.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function flattenSnapshotForDiff(array $snapshot): array
    {
        $flat = [];
        foreach ($snapshot as $key => $value) {
            $flat[$key] = is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE)
                : $value;
        }

        return $flat;
    }

    /**
     * @param  array<string, mixed>  $beforeSnapshot
     * @param  array<string, mixed>  $normalized
     */
    private function haveComponentsChanged(array $beforeSnapshot, array $normalized): bool
    {
        $normFixedBefore = $beforeSnapshot['combo_items'] ?? [];
        usort($normFixedBefore, fn ($a, $b) => (int) $a['product_id'] <=> (int) $b['product_id']);

        $normFixedAfter = $normalized['combo_items'] ?? [];
        usort($normFixedAfter, fn ($a, $b) => (int) $a['product_id'] <=> (int) $b['product_id']);

        if (json_encode($normFixedBefore) !== json_encode($normFixedAfter)) {
            return true;
        }

        $variantsBefore = $beforeSnapshot['fixed_item_variants'] ?? [];
        usort($variantsBefore, fn ($a, $b) => (int) ($a['product_id'] ?? 0) <=> (int) ($b['product_id'] ?? 0));
        $variantsAfter = $normalized['fixed_item_variants'] ?? [];
        usort($variantsAfter, fn ($a, $b) => (int) ($a['product_id'] ?? 0) <=> (int) ($b['product_id'] ?? 0));

        if (json_encode($variantsBefore) !== json_encode($variantsAfter)) {
            return true;
        }

        return json_encode($beforeSnapshot['choice_groups'] ?? []) !== json_encode($normalized['choice_groups'] ?? []);
    }

    private function hasOrderUsage(object $combo): bool
    {
        if (Schema::hasColumn('order_items', 'combo_id')) {
            if (DB::table('order_items')->where('combo_id', $combo->id)->exists()) {
                return true;
            }
        }

        $code = trim((string) ($combo->code ?? ''));

        return DB::table('order_items')
            ->where(function ($q) use ($combo, $code): void {
                $q->where('options_snapshot', 'like', '%"combo_id":'.$combo->id.',%')
                    ->orWhere('note', 'like', '%COMBO_ID:'.$combo->id.'%');
                if ($code !== '') {
                    $q->orWhere('note', 'like', '%COMBO:'.$code.'%');
                }
            })
            ->exists();
    }

    private function hasUsageAudit(object $combo): bool
    {
        $logs = DB::table('audit_logs')
            ->whereIn('subject_type', ['combo_deal', 'combo'])
            ->where('subject_id', $combo->id)
            ->get(['action', 'before_snapshot', 'after_snapshot']);

        foreach ($logs as $log) {
            if (! in_array($log->action, ['d04.combo.created', 'd04.combo.updated'], true)) {
                return true;
            }
            $before = json_decode((string) ($log->before_snapshot ?? '{}'), true);
            $after = json_decode((string) ($log->after_snapshot ?? '{}'), true);
            if ((is_array($before) && ! empty($before['active'])) || (is_array($after) && ! empty($after['active']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<array{product_id: int, product_size_id: ?int}>>
     */
    private function normalizeSelectionInput(array $input): array
    {
        $raw = $input['selections'] ?? ($input['selected_options'] ?? []);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            abort_unless(is_array($decoded), 422, 'Dữ liệu lựa chọn combo không hợp lệ.');
            $raw = $decoded;
        }
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $byGroup = [];
        if (array_is_list($raw)) {
            foreach ($raw as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $gCode = mb_strtoupper(trim((string) ($entry['group_code'] ?? $entry['code'] ?? '')));
                $pid = (int) ($entry['product_id'] ?? 0);
                abort_if($gCode === '' || $pid <= 0, 422, 'Lựa chọn trong nhóm phải có group_code và product_id hợp lệ.');
                $sid = isset($entry['product_size_id']) && $entry['product_size_id'] !== '' && $entry['product_size_id'] !== null
                    ? (int) $entry['product_size_id']
                    : null;
                $byGroup[$gCode][] = ['product_id' => $pid, 'product_size_id' => $sid];
            }

            return $byGroup;
        }

        foreach ($raw as $groupCode => $items) {
            $gCode = mb_strtoupper(trim((string) $groupCode));
            if (! is_array($items)) {
                $items = [$items];
            }
            $byGroup[$gCode] = [];
            foreach ($items as $item) {
                if (is_array($item)) {
                    $pid = (int) ($item['product_id'] ?? 0);
                    $sid = isset($item['product_size_id']) && $item['product_size_id'] !== '' && $item['product_size_id'] !== null
                        ? (int) $item['product_size_id']
                        : null;
                } else {
                    $pid = (int) $item;
                    $sid = null;
                }
                abort_if($pid <= 0, 422, 'Mã sản phẩm lựa chọn trong nhóm “'.$gCode.'” không hợp lệ.');
                $byGroup[$gCode][] = ['product_id' => $pid, 'product_size_id' => $sid];
            }
        }

        return $byGroup;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, mixed>|null
     */
    private function matchAllowedOption(array $options, int $productId, ?int $sizeId): ?array
    {
        // Lựa chọn ghi đúng size này được ưu tiên, để phụ thu của size đó không bị bỏ qua.
        foreach ($options as $opt) {
            if ($sizeId !== null && (int) ($opt['product_id'] ?? 0) === $productId && (int) ($opt['product_size_id'] ?? 0) === $sizeId) {
                return $opt;
            }
        }
        foreach ($options as $opt) {
            if ((int) ($opt['product_id'] ?? 0) !== $productId) {
                continue;
            }
            $optSizeId = isset($opt['product_size_id']) && $opt['product_size_id'] !== null ? (int) $opt['product_size_id'] : null;
            if ($optSizeId === null || $sizeId === null || $optSizeId === $sizeId) {
                return $opt;
            }
        }

        return null;
    }

    /**
     * Kiểm tra tồn nguyên liệu tổng hợp cho danh sách dòng món (D04.08).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{ok: bool, reasons: list<string>, missing: list<array<string, mixed>>}
     */
    private function checkAggregatedStockForLines(
        array $lines,
        ?string $channel = null,
        ?Collection $ingredientsMap = null,
        ?bool $hasActiveWarehouse = null,
        ?array $lotIngredientIds = null
    ): array {
        if ($lines === []) {
            return ['ok' => true, 'reasons' => [], 'missing' => []];
        }

        $aggregatedMilli = [];
        foreach ($lines as $line) {
            $reqs = InventoryService::requirementsForItem((object) [
                'product_id' => (int) $line['product_id'],
                'product_size_id' => $line['product_size_id'] ?? null,
                'channel' => $channel,
                'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            ]);
            foreach ($reqs as $ingId => $milli) {
                $aggregatedMilli[(int) $ingId] = ($aggregatedMilli[(int) $ingId] ?? 0) + (int) $milli;
            }
        }

        if ($aggregatedMilli === []) {
            return ['ok' => true, 'reasons' => [], 'missing' => []];
        }

        $ingredientsMap ??= DB::table('ingredients')->whereIn('id', array_keys($aggregatedMilli))->get()->keyBy('id');
        $hasActiveWarehouse ??= DB::table('warehouses')->where('active', true)->exists();
        $lotIngredientIds ??= DB::table('stock_lots')->whereIn('ingredient_id', array_keys($aggregatedMilli))->distinct()->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all();
        $lotLookup = array_flip($lotIngredientIds);

        $missing = [];
        $reasons = [];

        foreach ($aggregatedMilli as $ingId => $neededMilli) {
            $ing = $ingredientsMap->get($ingId);
            if (! $ing || ! (bool) ($ing->active ?? true)) {
                $name = $ing?->name ?? ('NL #'.$ingId);
                $missing[] = [
                    'ingredient_id' => $ingId,
                    'name' => $name,
                    'required_milli' => $neededMilli,
                    'available_milli' => 0,
                    'unit' => $ing?->unit ?? '',
                ];
                $reasons[] = 'Nguyên liệu “'.$name.'” đã ngừng sử dụng hoặc không đủ tồn kho.';

                continue;
            }

            $available = (int) $ing->stock_milli - (int) $ing->reserved_milli;
            if ($hasActiveWarehouse && isset($lotLookup[$ingId])) {
                $usableLots = StockLots::usable($ing);
                $available = min((int) $ing->stock_milli, $usableLots) - (int) $ing->reserved_milli;
            }
            $available = max(0, $available);

            if ($available < $neededMilli) {
                $missing[] = [
                    'ingredient_id' => $ingId,
                    'name' => $ing->name,
                    'required_milli' => $neededMilli,
                    'available_milli' => $available,
                    'unit' => $ing->unit,
                ];
                $reasons[] = sprintf(
                    'Không đủ tồn kho %s (cần %s %s, còn khả dụng %s %s).',
                    $ing->name,
                    InventoryService::format($neededMilli),
                    $ing->unit,
                    InventoryService::format($available),
                    $ing->unit
                );
            }
        }

        return [
            'ok' => $missing === [],
            'reasons' => $reasons,
            'missing' => $missing,
        ];
    }

    /**
     * @param  Collection<int, object>  $combosById
     * @param  array<string, object>  $combosByCode
     */
    private function resolveComboFromOrderItem(object $item, Collection $combosById, array $combosByCode): ?object
    {
        if ($sale = ComboLines::of($item->options_snapshot ?? null)) {
            return $combosById->get($sale['combo_id']);
        }

        if (isset($item->combo_id) && $item->combo_id !== null) {
            $found = $combosById->get((int) $item->combo_id);
            if ($found) {
                return $found;
            }
        }

        $note = (string) ($item->note ?? '');
        if ($note === '') {
            return null;
        }

        if (preg_match('/COMBO_ID:(\d+)/i', $note, $m) === 1) {
            $found = $combosById->get((int) $m[1]);
            if ($found) {
                return $found;
            }
        }

        if (preg_match('/COMBO:([A-Za-z0-9_-]+)/i', $note, $m) === 1) {
            $code = mb_strtoupper($m[1]);
            if (isset($combosByCode[$code])) {
                return $combosByCode[$code];
            }
        }

        return null;
    }

    private function unitsPerPackage(object $combo): int
    {
        $fixedUnits = 0;
        foreach ($combo->fixed_items ?? [] as $item) {
            $fixedUnits += max(1, (int) $item->quantity);
        }

        $choiceUnits = 0;
        foreach ($combo->choice_groups_list ?? [] as $group) {
            $choiceUnits += max(0, (int) ($group['min_select'] ?? 0));
        }

        return max(1, $fixedUnits + $choiceUnits);
    }
}
