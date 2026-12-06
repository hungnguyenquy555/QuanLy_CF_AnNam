<?php

namespace App\Domains\Operations\Services\C05_Supplier;

use App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Supplier price quotes, immutable price change history, and cross-supplier price comparison
 * normalized to base ingredient unit strictly via bcmath (C05.06, C05.07, C05.12, BR-02, BR-03).
 */
final class SupplierQuoteService
{
    /**
     * Record a new supplier quote (always appends a new row to preserve history — C05.06, C05.07).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function addQuote(array $data): array
    {
        $supplierId = (int) $data['supplier_id'];
        $ingredientId = (int) $data['ingredient_id'];
        $totalCost = (int) $data['total_cost'];
        $actorId = Auth::guard('web')->id();

        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');
        abort_unless((bool) $supplier->active, 409, 'Nhà cung cấp đã ngừng hợp tác, không thể thêm báo giá mới.');

        $ingredient = DB::table('ingredients')->find($ingredientId);
        abort_unless($ingredient !== null, 404, 'Không tìm thấy nguyên liệu.');
        abort_if($totalCost < 0, 422, 'Tổng tiền báo giá không được âm.');

        $inputQuantity = IngredientUnitService::normalizeDecimalString((string) $data['quantity']);
        abort_if(bccomp($inputQuantity, '0', 3) <= 0, 422, 'Số lượng báo giá phải lớn hơn 0.');

        $purchaseUnit = isset($data['purchase_unit']) && trim((string) $data['purchase_unit']) !== ''
            ? trim((string) $data['purchase_unit'])
            : (string) $ingredient->unit;
        $conversionFactor = isset($data['conversion_factor']) && trim((string) $data['conversion_factor']) !== ''
            ? IngredientUnitService::normalizeDecimalString((string) $data['conversion_factor'])
            : null;

        if ($conversionFactor === null) {
            if (mb_strtolower($purchaseUnit) === mb_strtolower((string) $ingredient->unit)) {
                $conversionFactor = '1';
            } elseif (
                ! empty($ingredient->purchase_unit)
                && mb_strtolower($purchaseUnit) === mb_strtolower((string) $ingredient->purchase_unit)
                && $ingredient->purchase_factor !== null
                && bccomp((string) $ingredient->purchase_factor, '0', 3) > 0
            ) {
                $conversionFactor = IngredientUnitService::normalizeDecimalString((string) $ingredient->purchase_factor);
            } else {
                // Check supplier-ingredient mapping for default conversion factor.
                $mapped = SupplierSettingsStore::getSupplierIngredients($supplierId)[$ingredientId] ?? null;
                if (
                    is_array($mapped)
                    && ! empty($mapped['purchase_unit'])
                    && mb_strtolower($purchaseUnit) === mb_strtolower((string) $mapped['purchase_unit'])
                    && ! empty($mapped['conversion_factor'])
                    && bccomp((string) $mapped['conversion_factor'], '0', 3) > 0
                ) {
                    $conversionFactor = IngredientUnitService::normalizeDecimalString((string) $mapped['conversion_factor']);
                } else {
                    abort(422, 'Vui lòng khai báo hệ số quy đổi sang đơn vị cơ sở ('.$ingredient->unit.') cho đơn vị mua '.$purchaseUnit.'.');
                }
            }
        }

        IngredientUnitService::assertCompatibleUnits((string) $ingredient->unit, $purchaseUnit, $conversionFactor);

        $baseQuantity = bcmul($inputQuantity, $conversionFactor, 6);
        $quantityMilli = (int) bcmul($baseQuantity, '1000', 0);
        abort_if($quantityMilli <= 0, 422, 'Số lượng quy đổi về đơn vị cơ sở quá nhỏ.');

        $effectiveFrom = isset($data['effective_from']) && trim((string) $data['effective_from']) !== ''
            ? trim((string) $data['effective_from'])
            : now()->toDateString();
        $effectiveTo = isset($data['effective_to']) && trim((string) $data['effective_to']) !== ''
            ? trim((string) $data['effective_to'])
            : null;
        if ($effectiveTo !== null) {
            abort_if($effectiveTo < $effectiveFrom, 422, 'Ngày hết hiệu lực phải lớn hơn hoặc bằng ngày bắt đầu hiệu lực.');
        }

        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        $insert = [
            'supplier_id' => $supplierId,
            'ingredient_id' => $ingredientId,
            'quantity_milli' => $quantityMilli,
            'total_cost' => $totalCost,
            'user_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Fill optional columns if present in supplier_quotes schema.
        $cols = SupplierSettingsStore::columns('supplier_quotes');
        if (in_array('purchase_unit', $cols, true)) {
            $insert['purchase_unit'] = $purchaseUnit;
        }
        if (in_array('effective_from', $cols, true)) {
            $insert['effective_from'] = $effectiveFrom;
        }
        if (in_array('effective_to', $cols, true)) {
            $insert['effective_to'] = $effectiveTo;
        }
        if (in_array('note', $cols, true)) {
            $insert['note'] = $note;
        }

        $quoteId = (int) DB::table('supplier_quotes')->insertGetId($insert);

        SupplierSettingsStore::saveQuoteMeta($quoteId, [
            'purchase_unit' => $purchaseUnit,
            'conversion_factor' => $conversionFactor,
            'input_quantity' => $inputQuantity,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
            'note' => $note,
        ]);

        $unitPriceBase = self::unitPricePerBase($totalCost, $quantityMilli);

        AuditService::record(
            action: 'supplier.quote_added',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: [
                'quote_id' => $quoteId,
                'ingredient_id' => $ingredientId,
                'purchase_unit' => $purchaseUnit,
                'input_quantity' => $inputQuantity,
                'conversion_factor' => $conversionFactor,
                'quantity_milli' => $quantityMilli,
                'total_cost' => $totalCost,
                'unit_price_base' => $unitPriceBase,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
            ],
            actorId: $actorId,
        );

        return [
            'id' => $quoteId,
            'supplier_id' => $supplierId,
            'ingredient_id' => $ingredientId,
            'purchase_unit' => $purchaseUnit,
            'input_quantity' => $inputQuantity,
            'conversion_factor' => $conversionFactor,
            'quantity_milli' => $quantityMilli,
            'quantity_decimal' => InventoryService::milliToDecimal($quantityMilli),
            'total_cost' => $totalCost,
            'unit_price_base' => $unitPriceBase,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
            'note' => $note,
        ];
    }

    /**
     * Exact price per 1 base unit using bcmath (never float): total_cost * 1000 / quantity_milli.
     */
    public static function unitPricePerBase(int $totalCost, int $quantityMilli, int $scale = 2): string
    {
        if ($quantityMilli <= 0) {
            return '0.'.str_repeat('0', $scale);
        }

        return bcdiv(bcmul((string) $totalCost, '1000', $scale + 4), (string) $quantityMilli, $scale);
    }

    /**
     * Quote history with price-change delta against previous quote of the same (supplier, ingredient) (C05.07).
     *
     * @return list<array<string, mixed>>
     */
    public function quoteHistory(?int $supplierId = null, ?int $ingredientId = null, int $limit = 100): array
    {
        $rows = DB::table('supplier_quotes as q')
            ->join('suppliers as s', 's.id', '=', 'q.supplier_id')
            ->join('ingredients as i', 'i.id', '=', 'q.ingredient_id')
            ->leftJoin('users as u', 'u.id', '=', 'q.user_id')
            ->when($supplierId !== null, fn ($q) => $q->where('q.supplier_id', $supplierId))
            ->when($ingredientId !== null, fn ($q) => $q->where('q.ingredient_id', $ingredientId))
            ->select(
                'q.*',
                's.code as supplier_code',
                's.name as supplier_name',
                's.active as supplier_active',
                'i.name as ingredient_name',
                'i.unit as base_unit',
                'u.name as quoted_by_name'
            )
            ->orderBy('q.id')
            ->get();

        $allMeta = SupplierSettingsStore::allQuoteMeta();
        $today = now()->toDateString();
        $prevUnitPrice = [];
        $enriched = [];

        foreach ($rows as $row) {
            $qid = (int) $row->id;
            $meta = $allMeta[(string) $qid] ?? [];
            $unitPrice = self::unitPricePerBase((int) $row->total_cost, (int) $row->quantity_milli, 2);
            $pairKey = $row->supplier_id.':'.$row->ingredient_id;
            $prev = $prevUnitPrice[$pairKey] ?? null;

            $delta = null;
            $deltaPercent = null;
            if ($prev !== null) {
                $delta = bcsub($unitPrice, $prev, 2);
                if (bccomp($prev, '0', 2) > 0) {
                    $deltaPercent = bcdiv(bcmul($delta, '100', 4), $prev, 2);
                }
            }
            $prevUnitPrice[$pairKey] = $unitPrice;

            $effectiveFrom = $meta['effective_from'] ?? ($row->effective_from ?? substr((string) $row->created_at, 0, 10));
            $effectiveTo = $meta['effective_to'] ?? ($row->effective_to ?? null);
            $status = 'active';
            if ($effectiveTo !== null && $effectiveTo < $today) {
                $status = 'expired';
            } elseif ($effectiveFrom > $today) {
                $status = 'scheduled';
            }

            $enriched[] = [
                'id' => $qid,
                'supplier_id' => (int) $row->supplier_id,
                'supplier_code' => (string) $row->supplier_code,
                'supplier_name' => (string) $row->supplier_name,
                'supplier_active' => (bool) $row->supplier_active,
                'ingredient_id' => (int) $row->ingredient_id,
                'ingredient_name' => (string) $row->ingredient_name,
                'base_unit' => (string) $row->base_unit,
                'purchase_unit' => (string) ($meta['purchase_unit'] ?? ($row->purchase_unit ?? $row->base_unit)),
                'input_quantity' => (string) ($meta['input_quantity'] ?? InventoryService::milliToDecimal((int) $row->quantity_milli)),
                'conversion_factor' => (string) ($meta['conversion_factor'] ?? '1'),
                'quantity_milli' => (int) $row->quantity_milli,
                'quantity_decimal' => InventoryService::milliToDecimal((int) $row->quantity_milli),
                'total_cost' => (int) $row->total_cost,
                'total_cost_formatted' => MoneyService::formatVnd((int) $row->total_cost),
                'unit_price_base' => $unitPrice,
                'unit_price_formatted' => IngredientUnitService::formatDecimal($unitPrice, 2),
                'previous_unit_price_base' => $prev,
                'price_change_amount' => $delta,
                'price_change_percent' => $deltaPercent,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
                'status' => $status,
                'note' => $meta['note'] ?? ($row->note ?? null),
                'quoted_by_name' => $row->quoted_by_name ?? 'Hệ thống',
                'quoted_at' => (string) $row->created_at,
            ];
        }

        // Return newest first up to $limit.
        return array_slice(array_reverse($enriched), 0, $limit);
    }

    /**
     * Compare latest effective quotes across active suppliers for one ingredient,
     * normalized to the ingredient's base unit using bcmath (C05.12).
     *
     * @return array{
     *   ingredient: object,
     *   as_of: string,
     *   rows: list<array<string, mixed>>
     * }
     */
    public function compareByIngredient(int $ingredientId, ?string $asOfDate = null): array
    {
        $ingredient = DB::table('ingredients')->find($ingredientId);
        abort_unless($ingredient !== null, 404, 'Không tìm thấy nguyên liệu.');

        $asOf = $asOfDate && trim($asOfDate) !== '' ? trim($asOfDate) : now()->toDateString();
        $history = $this->quoteHistory(null, $ingredientId, 1000);

        // Pick latest valid quote per active supplier (history is already newest-first).
        $latestBySupplier = [];
        foreach ($history as $q) {
            if (! $q['supplier_active']) {
                continue;
            }
            $sid = (int) $q['supplier_id'];
            if (isset($latestBySupplier[$sid])) {
                continue;
            }
            if ($q['effective_from'] > $asOf) {
                continue;
            }
            if ($q['effective_to'] !== null && $q['effective_to'] < $asOf) {
                continue;
            }
            $latestBySupplier[$sid] = $q;
        }

        $rows = array_values($latestBySupplier);
        usort($rows, function (array $a, array $b): int {
            $cmp = bccomp((string) $a['unit_price_base'], (string) $b['unit_price_base'], 4);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $b['quoted_at'], (string) $a['quoted_at']);
        });

        $lowestPrice = $rows !== [] ? (string) $rows[0]['unit_price_base'] : null;

        // Attach supplier quality rating summary & supplier SKU if mapped.
        $allMappings = SupplierSettingsStore::allSupplierIngredients();
        foreach ($rows as $idx => &$row) {
            $sid = (int) $row['supplier_id'];
            $diff = $lowestPrice !== null ? bcsub((string) $row['unit_price_base'], $lowestPrice, 2) : '0.00';
            $diffPct = ($lowestPrice !== null && bccomp($lowestPrice, '0', 2) > 0)
                ? bcdiv(bcmul($diff, '100', 4), $lowestPrice, 2)
                : '0.00';

            $row['rank'] = $idx + 1;
            $row['is_lowest'] = $idx === 0;
            $row['diff_from_lowest'] = $diff;
            $row['diff_percent'] = $diffPct;
            $row['supplier_sku'] = $allMappings[(string) $sid][(string) $ingredientId]['supplier_sku'] ?? null;
        }
        unset($row);

        return [
            'ingredient' => $ingredient,
            'as_of' => $asOf,
            'rows' => $rows,
        ];
    }
}
