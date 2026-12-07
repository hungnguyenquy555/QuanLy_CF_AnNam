<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Operations\Services\C04_Inventory\StockLedgerService;
use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Domains\Shared\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D13.19..D13.25 (Kho & Mua hàng) và D13.34..D13.40 (Vận hành, Hủy/Hoàn, Ca, Thanh toán, KDS, Bàn, Đánh giá).
 *
 * CHỈ ĐỌC. Tôn trọng tuyệt đối cờ `$canViewCost`: không trả/không xuất giá trị tồn, giá vốn, giá trị nhập/xuất/NCC khi false.
 */
final class InventoryOpsReportService
{
    /**
     * D13.19 — Báo cáo tồn kho tại thời điểm hiện tại (`available = stock_milli - reserved_milli`).
     *
     * @return array<string, mixed>
     */
    public function inventory(bool $canViewCost): array
    {
        $rows = DB::table('ingredients')
            ->where(fn ($q) => $q->where('active', true)->orWhere('stock_milli', '!=', 0)->orWhere('reserved_milli', '!=', 0))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'unit', 'stock_milli', 'reserved_milli', 'avg_cost', 'low_stock_milli', 'active']);

        $items = [];
        $lowCount = 0;
        $totalValue = 0;

        foreach ($rows as $ing) {
            $onHandMilli = (int) $ing->stock_milli;
            $reservedMilli = (int) $ing->reserved_milli;
            $availableMilli = $onHandMilli - $reservedMilli;
            $lowMilli = (int) $ing->low_stock_milli;
            $isLow = $lowMilli > 0 && $availableMilli <= $lowMilli;
            if ($isLow) {
                $lowCount++;
            }

            $item = [
                'ingredient_id' => (int) $ing->id,
                'code' => (string) $ing->code,
                'name' => (string) $ing->name,
                'unit' => (string) $ing->unit,
                'on_hand_milli' => $onHandMilli,
                'reserved_milli' => $reservedMilli,
                'available_milli' => $availableMilli,
                'on_hand_decimal' => InventoryService::milliToDecimal($onHandMilli),
                'reserved_decimal' => InventoryService::milliToDecimal($reservedMilli),
                'available_decimal' => InventoryService::milliToDecimal($availableMilli),
                'low_stock_milli' => $lowMilli,
                'low_stock_decimal' => InventoryService::milliToDecimal($lowMilli),
                'is_low' => $isLow,
            ];

            if ($canViewCost) {
                $val = StockLedgerService::valueOf(max(0, $onHandMilli), (string) $ing->avg_cost);
                $item['avg_cost'] = (string) $ing->avg_cost;
                $item['stock_value'] = $val;
                $totalValue += $val;
            }

            $items[] = $item;
        }

        $result = [
            'ingredients_count' => count($items),
            'low_stock_count' => $lowCount,
            'rows' => $items,
        ];

        if ($canViewCost) {
            $result['total_value'] = $totalValue;
        }

        return $result;
    }

    /**
     * D13.20 — Báo cáo Nhập – Xuất – Tồn trong kỳ (`opening + in - out + adjust = closing`).
     *
     * @return array<string, mixed>
     */
    public function stockInOutBalance(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $ingredients = DB::table('ingredients')
            ->where(fn ($q) => $q->where('active', true)->orWhere('stock_milli', '!=', 0))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'unit', 'stock_milli', 'avg_cost']);

        $afterTo = DB::table('stock_movements')
            ->where('created_at', '>', $to)
            ->selectRaw('ingredient_id, COALESCE(SUM(change_milli), 0) as delta_milli')
            ->groupBy('ingredient_id')
            ->pluck('delta_milli', 'ingredient_id');

        $inPeriod = DB::table('stock_movements')
            ->whereBetween('created_at', [$from, $to])
            ->get(['ingredient_id', 'type', 'change_milli', 'unit_cost'])
            ->groupBy('ingredient_id');

        $adjustTypes = ['stocktake', 'stocktake_adjust', 'adjustment', 'reversal'];
        $rows = [];
        $totals = [
            'opening_value' => 0,
            'in_value' => 0,
            'out_value' => 0,
            'adjust_value' => 0,
            'closing_value' => 0,
        ];

        foreach ($ingredients as $ing) {
            $iid = (int) $ing->id;
            $closingMilli = (int) $ing->stock_milli - (int) ($afterTo[$iid] ?? 0);

            $inMilli = 0;
            $outMilli = 0;
            $adjustMilli = 0;
            $inCost = '0';
            $outCost = '0';
            $adjustCost = '0';

            foreach ($inPeriod->get($iid, collect()) as $mv) {
                $delta = (int) $mv->change_milli;
                $mvCost = bcmul(bcdiv((string) abs($delta), '1000', 3), (string) ($mv->unit_cost ?? $ing->avg_cost ?? '0'), 6);

                if (in_array((string) $mv->type, $adjustTypes, true)) {
                    $adjustMilli += $delta;
                    $adjustCost = $delta >= 0 ? bcadd($adjustCost, $mvCost, 6) : bcsub($adjustCost, $mvCost, 6);
                } elseif ($delta >= 0) {
                    $inMilli += $delta;
                    $inCost = bcadd($inCost, $mvCost, 6);
                } else {
                    $outMilli += abs($delta);
                    $outCost = bcadd($outCost, $mvCost, 6);
                }
            }

            $openingMilli = $closingMilli - $inMilli + $outMilli - $adjustMilli;

            $row = [
                'ingredient_id' => $iid,
                'code' => (string) $ing->code,
                'name' => (string) $ing->name,
                'unit' => (string) $ing->unit,
                'opening_milli' => $openingMilli,
                'in_milli' => $inMilli,
                'out_milli' => $outMilli,
                'adjust_milli' => $adjustMilli,
                'closing_milli' => $closingMilli,
                'opening_decimal' => InventoryService::milliToDecimal($openingMilli),
                'in_decimal' => InventoryService::milliToDecimal($inMilli),
                'out_decimal' => InventoryService::milliToDecimal($outMilli),
                'adjust_decimal' => InventoryService::milliToDecimal($adjustMilli),
                'closing_decimal' => InventoryService::milliToDecimal($closingMilli),
            ];

            if ($canViewCost) {
                $openVal = StockLedgerService::valueOf(max(0, $openingMilli), (string) $ing->avg_cost);
                $inVal = StockLedgerService::roundVnd($inCost);
                $outVal = StockLedgerService::roundVnd($outCost);
                $adjVal = StockLedgerService::roundVnd($adjustCost);
                $closeVal = StockLedgerService::valueOf(max(0, $closingMilli), (string) $ing->avg_cost);

                $row['opening_value'] = $openVal;
                $row['in_value'] = $inVal;
                $row['out_value'] = $outVal;
                $row['adjust_value'] = $adjVal;
                $row['closing_value'] = $closeVal;

                $totals['opening_value'] += $openVal;
                $totals['in_value'] += $inVal;
                $totals['out_value'] += $outVal;
                $totals['adjust_value'] += $adjVal;
                $totals['closing_value'] += $closeVal;
            }

            $rows[] = $row;
        }

        $res = ['rows' => $rows];
        if ($canViewCost) {
            $res['totals'] = $totals;
        }

        return $res;
    }

    /**
     * D13.21 — Báo cáo tiêu hao nguyên liệu theo mục đích (bán hàng, hao hụt, nội bộ, sản xuất).
     *
     * @return array<string, mixed>
     */
    public function consumption(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $bucketOf = fn (string $type): ?string => match ($type) {
            'consume' => 'sales',
            'reprepare', 'waste', 'damaged', 'loss' => 'waste',
            'internal' => 'internal',
            'production_out' => 'production',
            default => null,
        };

        $map = [];
        $add = function (int $ingredientId, string $bucket, int $milli, string $cost) use (&$map): void {
            $map[$ingredientId][$bucket]['milli'] = ($map[$ingredientId][$bucket]['milli'] ?? 0) + $milli;
            $map[$ingredientId][$bucket]['cost'] = bcadd($map[$ingredientId][$bucket]['cost'] ?? '0', $cost, 6);
        };

        $movements = DB::table('stock_movements')
            ->where('change_milli', '<', 0)
            ->whereBetween('created_at', [$from, $to])
            ->get(['ingredient_id', 'type', 'change_milli', 'unit_cost']);

        foreach ($movements as $mv) {
            $bucket = $bucketOf((string) $mv->type);
            if ($bucket === null) {
                continue;
            }
            $milli = abs((int) $mv->change_milli);
            $cost = bcmul(bcdiv((string) $milli, '1000', 3), (string) ($mv->unit_cost ?? '0'), 6);
            $add((int) $mv->ingredient_id, $bucket, $milli, $cost);
        }

        $classified = DB::table('waste_classifications')
            ->where('kind', 'cancelled_after_prep')
            ->whereBetween('created_at', [$from, $to])
            ->get(['ingredient_id', 'quantity_milli', 'cost_amount']);

        foreach ($classified as $wc) {
            if ($wc->ingredient_id === null) {
                continue;
            }
            $add((int) $wc->ingredient_id, 'sales', -(int) $wc->quantity_milli, '-'.(int) $wc->cost_amount);
            $add((int) $wc->ingredient_id, 'waste', (int) $wc->quantity_milli, (string) (int) $wc->cost_amount);
        }

        $ingredients = $map !== []
            ? DB::table('ingredients')->whereIn('id', array_keys($map))->get(['id', 'code', 'name', 'unit'])->keyBy('id')
            : collect();

        $buckets = array_keys(StockQueryService::CONSUMPTION_BUCKETS);
        $totals = [];
        foreach ($buckets as $b) {
            $totals[$b] = ['quantity_milli' => 0, 'quantity_decimal' => '0.000'];
            if ($canViewCost) {
                $totals[$b]['cost'] = 0;
            }
        }

        $rows = [];
        foreach ($map as $iid => $bucketData) {
            $ing = $ingredients->get($iid);
            $row = [
                'ingredient_id' => $iid,
                'code' => (string) ($ing->code ?? ''),
                'name' => (string) ($ing->name ?? '#'.$iid),
                'unit' => (string) ($ing->unit ?? ''),
            ];
            $totalMilli = 0;
            $totalCost = 0;

            foreach ($buckets as $b) {
                $milli = max(0, (int) ($bucketData[$b]['milli'] ?? 0));
                $row[$b] = [
                    'quantity_milli' => $milli,
                    'quantity_decimal' => InventoryService::milliToDecimal($milli),
                ];
                $totals[$b]['quantity_milli'] += $milli;
                $totalMilli += $milli;

                if ($canViewCost) {
                    $cost = max(0, StockLedgerService::roundVnd($bucketData[$b]['cost'] ?? '0'));
                    $row[$b]['cost'] = $cost;
                    $totals[$b]['cost'] += $cost;
                    $totalCost += $cost;
                }
            }

            $row['total_milli'] = $totalMilli;
            $row['total_decimal'] = InventoryService::milliToDecimal($totalMilli);
            if ($canViewCost) {
                $row['total_cost'] = $totalCost;
            }
            $rows[] = $row;
        }

        foreach ($buckets as $b) {
            $totals[$b]['quantity_decimal'] = InventoryService::milliToDecimal($totals[$b]['quantity_milli']);
        }

        usort($rows, fn (array $a, array $b): int => [$b['total_milli'], $a['name']] <=> [$a['total_milli'], $b['name']]);

        return [
            'buckets' => StockQueryService::CONSUMPTION_BUCKETS,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * D13.22 — Báo cáo thất thoát & hao hụt: tách hủy sau pha, hỏng/hao hụt, pha lại (remake), chênh lệch kiểm kê; không tính trùng.
     *
     * @return array<string, mixed>
     */
    public function waste(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $classifications = DB::table('waste_classifications as w')
            ->leftJoin('ingredients as i', 'i.id', '=', 'w.ingredient_id')
            ->whereBetween('w.created_at', [$from, $to])
            ->get(['w.*', 'i.name as ingredient_name', 'i.unit']);

        $wcMovementIds = [];
        $cancelledAfterPrepMilli = 0;
        $cancelledAfterPrepCost = 0;
        $otherWasteClassMilli = 0;
        $otherWasteClassCost = 0;
        $entries = [];

        foreach ($classifications as $wc) {
            if ($wc->stock_movement_id !== null) {
                $wcMovementIds[(int) $wc->stock_movement_id] = true;
            }
            $qty = (int) $wc->quantity_milli;
            $cost = (int) $wc->cost_amount;
            if ($wc->kind === 'cancelled_after_prep') {
                $cancelledAfterPrepMilli += $qty;
                $cancelledAfterPrepCost += $cost;
            } else {
                $otherWasteClassMilli += $qty;
                $otherWasteClassCost += $cost;
            }
            $entry = [
                'category' => $wc->kind === 'cancelled_after_prep' ? 'cancelled_after_prep' : 'waste',
                'category_label' => $wc->kind === 'cancelled_after_prep' ? 'Hủy món sau khi pha' : 'Hao hụt phân loại',
                'ingredient_name' => (string) ($wc->ingredient_name ?? 'Không rõ'),
                'unit' => (string) ($wc->unit ?? ''),
                'quantity_milli' => $qty,
                'quantity_decimal' => InventoryService::milliToDecimal($qty),
                'reason' => (string) ($wc->reason ?? ''),
                'created_at' => (string) $wc->created_at,
            ];
            if ($canViewCost) {
                $entry['cost_amount'] = $cost;
            }
            $entries[] = $entry;
        }

        $movements = DB::table('stock_movements as m')
            ->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')
            ->whereIn('m.type', ['waste', 'damaged', 'loss', 'reprepare', 'stocktake_adjust'])
            ->whereBetween('m.created_at', [$from, $to])
            ->get(['m.id', 'm.type', 'm.change_milli', 'm.unit_cost', 'm.reason', 'm.created_at', 'i.name as ingredient_name', 'i.unit']);

        $remakeMilli = 0;
        $remakeCost = 0;
        $damagedMilli = $otherWasteClassMilli;
        $damagedCost = $otherWasteClassCost;
        $stocktakeLossMilli = 0;
        $stocktakeLossCost = 0;

        foreach ($movements as $mv) {
            if (isset($wcMovementIds[(int) $mv->id])) {
                continue;
            }
            $qty = abs((int) $mv->change_milli);
            $cost = StockLedgerService::valueOf($qty, (string) ($mv->unit_cost ?? '0'));

            if ($mv->type === 'reprepare') {
                $remakeMilli += $qty;
                $remakeCost += $cost;
                $cat = 'remake';
                $label = 'Pha lại (remake)';
            } elseif ($mv->type === 'stocktake_adjust') {
                if ((int) $mv->change_milli >= 0) {
                    continue;
                }
                $stocktakeLossMilli += $qty;
                $stocktakeLossCost += $cost;
                $cat = 'stocktake_shortage';
                $label = 'Thiếu hụt kiểm kê';
            } else {
                $damagedMilli += $qty;
                $damagedCost += $cost;
                $cat = 'damaged';
                $label = StockQueryService::movementLabel((string) $mv->type);
            }

            $entry = [
                'category' => $cat,
                'category_label' => $label,
                'ingredient_name' => (string) $mv->ingredient_name,
                'unit' => (string) $mv->unit,
                'quantity_milli' => $qty,
                'quantity_decimal' => InventoryService::milliToDecimal($qty),
                'reason' => (string) ($mv->reason ?? ''),
                'created_at' => (string) $mv->created_at,
            ];
            if ($canViewCost) {
                $entry['cost_amount'] = $cost;
            }
            $entries[] = $entry;
        }

        // Bổ sung thiếu hụt từ stocktake_lines đã post nếu chưa ghi qua stocktake_adjust
        if ($stocktakeLossMilli === 0 && ReportScope::hasTable('stocktake_lines')) {
            $postedLines = DB::table('stocktake_lines as l')
                ->join('stocktakes as s', 's.id', '=', 'l.stocktake_id')
                ->where('s.status', 'posted')
                ->where('l.delta_milli', '<', 0)
                ->whereBetween('s.created_at', [$from, $to])
                ->get(['l.delta_milli', 'l.value_delta']);
            foreach ($postedLines as $pl) {
                $stocktakeLossMilli += abs((int) $pl->delta_milli);
                $stocktakeLossCost += abs((int) $pl->value_delta);
            }
        }

        $summary = [
            'cancelled_after_prep_milli' => $cancelledAfterPrepMilli,
            'cancelled_after_prep_decimal' => InventoryService::milliToDecimal($cancelledAfterPrepMilli),
            'damaged_milli' => $damagedMilli,
            'damaged_decimal' => InventoryService::milliToDecimal($damagedMilli),
            'remake_milli' => $remakeMilli,
            'remake_decimal' => InventoryService::milliToDecimal($remakeMilli),
            'stocktake_shortage_milli' => $stocktakeLossMilli,
            'stocktake_shortage_decimal' => InventoryService::milliToDecimal($stocktakeLossMilli),
            'total_milli' => $cancelledAfterPrepMilli + $damagedMilli + $remakeMilli + $stocktakeLossMilli,
            'total_decimal' => InventoryService::milliToDecimal($cancelledAfterPrepMilli + $damagedMilli + $remakeMilli + $stocktakeLossMilli),
        ];

        if ($canViewCost) {
            $summary['cancelled_after_prep_cost'] = $cancelledAfterPrepCost;
            $summary['damaged_cost'] = $damagedCost;
            $summary['remake_cost'] = $remakeCost;
            $summary['stocktake_shortage_cost'] = $stocktakeLossCost;
            $summary['total_cost'] = $cancelledAfterPrepCost + $damagedCost + $remakeCost + $stocktakeLossCost;
        }

        return [
            'summary' => $summary,
            'entries' => $entries,
        ];
    }

    /**
     * D13.23 — Báo cáo chênh lệch kiểm kê.
     *
     * @return array<string, mixed>
     */
    public function stocktakes(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $sessions = DB::table('stocktakes as s')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as cu', 'cu.id', '=', 's.created_by')
            ->leftJoin('users as au', 'au.id', '=', 's.approved_by')
            ->whereBetween('s.created_at', [$from, $to])
            ->select('s.*', 'w.name as warehouse_name', 'cu.name as creator_name', 'au.name as approver_name')
            ->orderByDesc('s.id')
            ->get();

        $sessionIds = $sessions->pluck('id')->all();
        $linesBySession = $sessionIds !== []
            ? DB::table('stocktake_lines as l')
                ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
                ->whereIn('l.stocktake_id', $sessionIds)
                ->select('l.*', 'i.name as ingredient_name', 'i.code as ingredient_code', 'i.unit')
                ->get()
                ->groupBy('stocktake_id')
            : collect();

        $rows = [];
        $varianceLines = [];
        $totalValueDelta = 0;

        foreach ($sessions as $s) {
            $sLines = $linesBySession->get($s->id, collect());
            $diffLines = $sLines->where('delta_milli', '!=', 0);
            $posDelta = (int) $diffLines->where('delta_milli', '>', 0)->sum('delta_milli');
            $negDelta = (int) $diffLines->where('delta_milli', '<', 0)->sum('delta_milli');
            $netDelta = $posDelta + $negDelta;

            $row = [
                'id' => (int) $s->id,
                'kind' => (string) $s->kind,
                'status' => (string) $s->status,
                'warehouse_name' => (string) $s->warehouse_name,
                'reason' => (string) ($s->reason ?? ''),
                'creator_name' => (string) ($s->creator_name ?? ''),
                'approver_name' => (string) ($s->approver_name ?? ''),
                'total_lines' => $sLines->count(),
                'diff_lines' => $diffLines->count(),
                'positive_delta_milli' => $posDelta,
                'negative_delta_milli' => $negDelta,
                'net_delta_milli' => $netDelta,
                'positive_delta_decimal' => InventoryService::milliToDecimal($posDelta),
                'negative_delta_decimal' => InventoryService::milliToDecimal($negDelta),
                'net_delta_decimal' => InventoryService::milliToDecimal($netDelta),
                'created_at' => (string) $s->created_at,
            ];

            if ($canViewCost) {
                $valDelta = (int) $diffLines->sum('value_delta');
                $row['value_delta'] = $valDelta;
                if ($s->status === 'posted') {
                    $totalValueDelta += $valDelta;
                }
            }

            $rows[] = $row;

            foreach ($diffLines as $dl) {
                $lineRow = [
                    'stocktake_id' => (int) $s->id,
                    'status' => (string) $s->status,
                    'warehouse_name' => (string) $s->warehouse_name,
                    'ingredient_code' => (string) $dl->ingredient_code,
                    'ingredient_name' => (string) $dl->ingredient_name,
                    'unit' => (string) $dl->unit,
                    'system_milli' => (int) $dl->system_milli,
                    'counted_milli' => (int) $dl->counted_milli,
                    'delta_milli' => (int) $dl->delta_milli,
                    'system_decimal' => InventoryService::milliToDecimal((int) $dl->system_milli),
                    'counted_decimal' => InventoryService::milliToDecimal((int) $dl->counted_milli),
                    'delta_decimal' => InventoryService::milliToDecimal((int) $dl->delta_milli),
                    'reason' => (string) ($s->reason ?? ''),
                    'approver_name' => (string) ($s->approver_name ?? ''),
                ];
                if ($canViewCost) {
                    $lineRow['value_delta'] = (int) $dl->value_delta;
                }
                $varianceLines[] = $lineRow;
            }
        }

        $res = [
            'sessions_count' => count($rows),
            'posted_count' => $sessions->where('status', 'posted')->count(),
            'sessions' => $rows,
            'variance_lines' => $varianceLines,
        ];
        if ($canViewCost) {
            $res['posted_value_delta'] = $totalValueDelta;
        }

        return $res;
    }

    /**
     * D13.24 — Báo cáo nhà cung cấp (lượt mua, giao đúng hạn, trả hàng/chất lượng; giá trị & nợ chỉ hiện khi có quyền tài chính).
     *
     * @return array<string, mixed>
     */
    public function suppliers(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $suppliers = DB::table('suppliers')->orderBy('name')->get(['id', 'code', 'name', 'phone', 'active']);
        if ($suppliers->isEmpty()) {
            return ['rows' => []];
        }

        $poCounts = DB::table('purchase_orders')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('supplier_id, COUNT(*) as total_orders')
            ->groupBy('supplier_id')
            ->pluck('total_orders', 'supplier_id');

        $docsInPeriod = DB::table('stock_documents as d')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'd.purchase_order_id')
            ->leftJoin('stock_document_lines as l', 'l.stock_document_id', '=', 'd.id')
            ->where('d.status', 'posted')
            ->whereIn('d.kind', ['receipt', 'return'])
            ->whereNotNull('d.supplier_id')
            ->whereBetween(DB::raw('COALESCE(d.posted_at, d.created_at)'), [$from, $to])
            ->groupBy('d.id', 'd.supplier_id', 'd.kind', 'd.posted_at', 'd.created_at', 'po.due_on')
            ->select(
                'd.id',
                'd.supplier_id',
                'd.kind',
                'd.posted_at',
                'd.created_at',
                'po.due_on',
                DB::raw('COALESCE(SUM(l.quantity_milli), 0) as qty_milli'),
                DB::raw('COALESCE(SUM(l.total_cost), 0) as total_cost')
            )
            ->get()
            ->groupBy('supplier_id');

        $allDocBalances = [];
        $allPayBalances = [];
        $periodPays = [];

        if ($canViewCost) {
            $allDocBalances = DB::table('stock_documents as d')
                ->join('stock_document_lines as l', 'l.stock_document_id', '=', 'd.id')
                ->where('d.status', 'posted')
                ->whereIn('d.kind', ['receipt', 'return'])
                ->whereNotNull('d.supplier_id')
                ->groupBy('d.supplier_id')
                ->selectRaw("d.supplier_id, COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN l.total_cost ELSE -l.total_cost END), 0) as net_purchased")
                ->pluck('net_purchased', 'supplier_id')
                ->all();

            $allPayBalances = DB::table('supplier_payments')
                ->groupBy('supplier_id')
                ->selectRaw("supplier_id, COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE -amount END), 0) as net_paid")
                ->pluck('net_paid', 'supplier_id')
                ->all();

            $periodPays = DB::table('supplier_payments')
                ->whereBetween('created_at', [$from, $to])
                ->groupBy('supplier_id')
                ->selectRaw("supplier_id, COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE -amount END), 0) as paid_period")
                ->pluck('paid_period', 'supplier_id')
                ->all();
        }

        $rows = [];
        foreach ($suppliers as $sup) {
            $sid = (int) $sup->id;
            $docs = $docsInPeriod->get($sid, collect());
            $receipts = $docs->where('kind', 'receipt');
            $returns = $docs->where('kind', 'return');

            $onTime = 0;
            $late = 0;
            foreach ($receipts as $rec) {
                if (empty($rec->due_on)) {
                    continue;
                }
                $postedDate = substr((string) ($rec->posted_at ?: $rec->created_at), 0, 10);
                if ($postedDate <= (string) $rec->due_on) {
                    $onTime++;
                } else {
                    $late++;
                }
            }

            $receivedMilli = (int) $receipts->sum('qty_milli');
            $returnedMilli = (int) $returns->sum('qty_milli');

            $row = [
                'supplier_id' => $sid,
                'code' => (string) $sup->code,
                'name' => (string) $sup->name,
                'active' => (bool) $sup->active,
                'orders_count' => (int) ($poCounts[$sid] ?? 0),
                'receipts_count' => $receipts->count(),
                'returns_count' => $returns->count(),
                'on_time_deliveries' => $onTime,
                'late_deliveries' => $late,
                'on_time_rate_bp' => ReportScope::basisPoints($onTime, $onTime + $late),
                'received_milli' => $receivedMilli,
                'received_decimal' => InventoryService::milliToDecimal($receivedMilli),
                'returned_milli' => $returnedMilli,
                'returned_decimal' => InventoryService::milliToDecimal($returnedMilli),
                'return_rate_bp' => ReportScope::basisPoints($returnedMilli, $receivedMilli),
            ];

            if ($canViewCost) {
                $purchasedVal = (int) $receipts->sum('total_cost');
                $returnedVal = (int) $returns->sum('total_cost');
                $row['purchased_value'] = $purchasedVal;
                $row['returned_value'] = $returnedVal;
                $row['net_purchased_value'] = $purchasedVal - $returnedVal;
                $row['paid_in_period'] = (int) ($periodPays[$sid] ?? 0);
                $row['debt_balance'] = (int) ($allDocBalances[$sid] ?? 0) - (int) ($allPayBalances[$sid] ?? 0);
            }

            $rows[] = $row;
        }

        return ['rows' => $rows];
    }

    /**
     * D13.25 — Báo cáo mua hàng (đơn mua, đã nhận, trả hàng; giá trị chỉ hiện khi có quyền tài chính).
     *
     * @return array<string, mixed>
     */
    public function purchasing(CarbonImmutable $from, CarbonImmutable $to, bool $canViewCost): array
    {
        $orders = DB::table('purchase_orders as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->whereBetween('p.created_at', [$from, $to])
            ->select('p.*', 's.code as supplier_code', 's.name as supplier_name', 'u.name as creator_name')
            ->orderByDesc('p.id')
            ->get();

        $orderIds = $orders->pluck('id')->all();

        $lineStats = $orderIds !== []
            ? DB::table('purchase_order_lines')
                ->whereIn('purchase_order_id', $orderIds)
                ->selectRaw('purchase_order_id, COUNT(*) as lines_count, COALESCE(SUM(quantity_milli), 0) as ordered_milli, COALESCE(SUM(total_cost), 0) as ordered_value')
                ->groupBy('purchase_order_id')
                ->get()
                ->keyBy('purchase_order_id')
            : collect();

        $docStats = $orderIds !== []
            ? DB::table('stock_document_lines as dl')
                ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
                ->whereIn('d.purchase_order_id', $orderIds)
                ->where('d.status', 'posted')
                ->groupBy('d.purchase_order_id')
                ->selectRaw("
                    d.purchase_order_id,
                    COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.quantity_milli ELSE 0 END), 0) as received_milli,
                    COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.total_cost ELSE 0 END), 0) as received_value,
                    COALESCE(SUM(CASE WHEN d.kind = 'return' THEN dl.quantity_milli ELSE 0 END), 0) as returned_milli,
                    COALESCE(SUM(CASE WHEN d.kind = 'return' THEN dl.total_cost ELSE 0 END), 0) as returned_value
                ")
                ->get()
                ->keyBy('purchase_order_id')
            : collect();

        $byStatus = [];
        $rows = [];
        $totals = [
            'orders_count' => 0,
            'ordered_milli' => 0,
            'received_milli' => 0,
            'returned_milli' => 0,
        ];
        if ($canViewCost) {
            $totals['ordered_value'] = 0;
            $totals['received_value'] = 0;
            $totals['returned_value'] = 0;
        }

        foreach ($orders as $po) {
            $ls = $lineStats->get($po->id);
            $ds = $docStats->get($po->id);
            $orderedMilli = (int) ($ls->ordered_milli ?? 0);
            $receivedMilli = (int) ($ds->received_milli ?? 0);
            $returnedMilli = (int) ($ds->returned_milli ?? 0);
            $status = (string) $po->status;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;

            $row = [
                'id' => (int) $po->id,
                'code' => (string) ($po->code ?? ('PO-'.$po->id)),
                'supplier_name' => $po->supplier_code.' · '.$po->supplier_name,
                'status' => $status,
                'status_label' => PurchaseOrderService::STATUS_LABELS[$status] ?? $status,
                'ordered_milli' => $orderedMilli,
                'received_milli' => $receivedMilli,
                'returned_milli' => $returnedMilli,
                'ordered_decimal' => InventoryService::milliToDecimal($orderedMilli),
                'received_decimal' => InventoryService::milliToDecimal($receivedMilli),
                'returned_decimal' => InventoryService::milliToDecimal($returnedMilli),
                'due_on' => $po->due_on ? (string) $po->due_on : null,
                'created_at' => (string) $po->created_at,
            ];

            $totals['orders_count']++;
            $totals['ordered_milli'] += $orderedMilli;
            $totals['received_milli'] += $receivedMilli;
            $totals['returned_milli'] += $returnedMilli;

            if ($canViewCost) {
                $ordVal = (int) ($ls->ordered_value ?? 0);
                $recVal = (int) ($ds->received_value ?? 0);
                $retVal = (int) ($ds->returned_value ?? 0);
                $row['ordered_value'] = $ordVal;
                $row['received_value'] = $recVal;
                $row['returned_value'] = $retVal;
                $totals['ordered_value'] += $ordVal;
                $totals['received_value'] += $recVal;
                $totals['returned_value'] += $retVal;
            }

            $rows[] = $row;
        }

        $totals['ordered_decimal'] = InventoryService::milliToDecimal($totals['ordered_milli']);
        $totals['received_decimal'] = InventoryService::milliToDecimal($totals['received_milli']);
        $totals['returned_decimal'] = InventoryService::milliToDecimal($totals['returned_milli']);

        return [
            'totals' => $totals,
            'by_status' => $byStatus,
            'rows' => $rows,
        ];
    }

    /**
     * D13.34 — Báo cáo đơn hàng và món bị hủy.
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function cancellations(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $cancelledOrders = ReportScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'cancelled')
            ->whereBetween('o.updated_at', [$from, $to])
            ->orderByDesc('o.updated_at')
            ->get(['o.id', 'o.channel', 'o.updated_at', 'o.created_at']);

        $cancelledItems = ReportScope::applyOrderScope(
            DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id')
                ->leftJoin('users as u', 'u.id', '=', 'i.cancelled_by'),
            $filters
        )
            ->where('i.status', 'cancelled')
            ->whereBetween(DB::raw('COALESCE(i.cancelled_at, i.updated_at)'), [$from, $to])
            ->orderByDesc('i.id')
            ->get([
                'i.id', 'b.order_id', 'i.name_snapshot', 'i.quantity', 'i.line_total',
                'i.cancel_reason', 'i.cancelled_by', 'i.cancelled_at', 'i.updated_at', 'u.name as actor_name', 'o.channel',
            ]);

        $byReason = [];
        $byActor = [];
        $items = [];

        foreach ($cancelledItems as $item) {
            $reason = trim((string) ($item->cancel_reason ?? '')) ?: 'Không ghi lý do';
            $actor = trim((string) ($item->actor_name ?? '')) ?: 'Hệ thống / Khách';
            $qty = (int) $item->quantity;
            $val = (int) $item->line_total;

            $byReason[$reason] = [
                'reason' => $reason,
                'lines' => ($byReason[$reason]['lines'] ?? 0) + 1,
                'quantity' => ($byReason[$reason]['quantity'] ?? 0) + $qty,
                'value' => ($byReason[$reason]['value'] ?? 0) + $val,
            ];
            $byActor[$actor] = [
                'actor' => $actor,
                'lines' => ($byActor[$actor]['lines'] ?? 0) + 1,
                'quantity' => ($byActor[$actor]['quantity'] ?? 0) + $qty,
                'value' => ($byActor[$actor]['value'] ?? 0) + $val,
            ];
            $items[] = [
                'item_id' => (int) $item->id,
                'order_id' => (int) $item->order_id,
                'name' => (string) $item->name_snapshot,
                'quantity' => $qty,
                'value' => $val,
                'reason' => $reason,
                'actor_name' => $actor,
                'cancelled_at' => (string) ($item->cancelled_at ?: $item->updated_at),
            ];
        }

        $reasonsList = array_values($byReason);
        usort($reasonsList, fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        $actorsList = array_values($byActor);
        usort($actorsList, fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return [
            'cancelled_orders_count' => $cancelledOrders->count(),
            'cancelled_items_count' => count($items),
            'cancelled_quantity' => (int) $cancelledItems->sum('quantity'),
            'cancelled_value' => (int) $cancelledItems->sum('line_total'),
            'by_reason' => $reasonsList,
            'by_actor' => $actorsList,
            'items' => $items,
        ];
    }

    /**
     * D13.35 — Báo cáo giao dịch hoàn tiền.
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function refunds(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $rows = ReportScope::applyOrderScope(
            DB::table('refunds as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.user_id'),
            $filters
        )
            ->whereBetween('r.created_at', [$from, $to])
            ->orderByDesc('r.id')
            ->get([
                'r.id', 'r.order_id', 'r.order_item_id', 'r.method', 'r.amount', 'r.revenue_adjustment',
                'r.status', 'r.reason', 'r.created_at', 'o.channel', 'u.name as actor_name',
            ]);

        $byMethod = [];
        $byStatus = [];
        $list = [];
        $totalAmount = 0;
        $totalAdjustment = 0;

        foreach ($rows as $r) {
            $method = (string) $r->method;
            $status = (string) ($r->status ?: 'succeeded');
            $amt = (int) $r->amount;
            $adj = (int) $r->revenue_adjustment;

            if ($status === 'succeeded') {
                $totalAmount += $amt;
                $totalAdjustment += $adj;
            }

            $byMethod[$method] = [
                'method' => $method,
                'label' => CashShiftService::PAYMENT_METHODS[$method] ?? $method,
                'count' => ($byMethod[$method]['count'] ?? 0) + 1,
                'amount' => ($byMethod[$method]['amount'] ?? 0) + $amt,
                'revenue_adjustment' => ($byMethod[$method]['revenue_adjustment'] ?? 0) + $adj,
            ];
            $byStatus[$status] = [
                'status' => $status,
                'count' => ($byStatus[$status]['count'] ?? 0) + 1,
                'amount' => ($byStatus[$status]['amount'] ?? 0) + $amt,
            ];
            $list[] = [
                'id' => (int) $r->id,
                'order_id' => (int) $r->order_id,
                'order_item_id' => $r->order_item_id ? (int) $r->order_item_id : null,
                'method' => $method,
                'method_label' => CashShiftService::PAYMENT_METHODS[$method] ?? $method,
                'status' => $status,
                'amount' => $amt,
                'revenue_adjustment' => $adj,
                'reason' => (string) ($r->reason ?? ''),
                'actor_name' => (string) ($r->actor_name ?? ''),
                'created_at' => (string) $r->created_at,
            ];
        }

        return [
            'count' => count($list),
            'total_amount' => $totalAmount,
            'total_revenue_adjustment' => $totalAdjustment,
            'by_method' => array_values($byMethod),
            'by_status' => array_values($byStatus),
            'rows' => $list,
        ];
    }

    /**
     * D13.36 — Báo cáo chốt ca bán hàng.
     *
     * @param  array{branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function shifts(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $query = DB::table('cash_shifts as c')
            ->leftJoin('users as uo', 'uo.id', '=', 'c.opened_by')
            ->leftJoin('users as uc', 'uc.id', '=', 'c.closed_by')
            ->where(function ($q) use ($from, $to): void {
                $q->whereBetween('c.opened_at', [$from, $to])
                    ->orWhereBetween('c.closed_at', [$from, $to]);
            })
            ->select('c.*', 'uo.name as opened_by_name', 'uc.name as closed_by_name')
            ->orderByDesc('c.id');

        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($query, (int) $filters['branch_id'], 'c.branch_id');
        }

        $shifts = $query->get();
        $rows = [];
        $mismatched = 0;
        $totalOpening = 0;
        $totalExpected = 0;
        $totalCounted = 0;
        $totalDiff = 0;

        foreach ($shifts as $s) {
            $opening = (int) $s->opening_cash;
            $expected = $s->expected_cash !== null ? (int) $s->expected_cash : null;
            $counted = $s->counted_cash !== null ? (int) $s->counted_cash : null;
            $diff = $s->difference !== null ? (int) $s->difference : null;

            $totalOpening += $opening;
            if ($expected !== null) {
                $totalExpected += $expected;
            }
            if ($counted !== null) {
                $totalCounted += $counted;
            }
            if ($diff !== null) {
                $totalDiff += $diff;
                if ($diff !== 0) {
                    $mismatched++;
                }
            }

            $rows[] = [
                'id' => (int) $s->id,
                'register_name' => (string) ($s->register_name ?? 'Két chính'),
                'status' => (string) $s->status,
                'opened_by_name' => (string) ($s->opened_by_name ?? ''),
                'closed_by_name' => (string) ($s->closed_by_name ?? ''),
                'opened_at' => (string) $s->opened_at,
                'closed_at' => $s->closed_at ? (string) $s->closed_at : null,
                'opening_cash' => $opening,
                'expected_cash' => $expected,
                'counted_cash' => $counted,
                'difference' => $diff,
                'close_note' => (string) ($s->close_note ?? ''),
            ];
        }

        return [
            'total_shifts' => count($rows),
            'open_shifts' => $shifts->where('status', 'open')->count(),
            'closed_shifts' => $shifts->where('status', 'closed')->count(),
            'mismatched_shifts' => $mismatched,
            'total_opening_cash' => $totalOpening,
            'total_expected_cash' => $totalExpected,
            'total_counted_cash' => $totalCounted,
            'total_difference' => $totalDiff,
            'rows' => $rows,
        ];
    }

    /**
     * D13.37 — Báo cáo tiền thực thu ròng theo phương thức thanh toán (`payments - refunds`).
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function paymentMethods(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $paid = ReportScope::applyOrderScope(
            DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id'),
            $filters
        )
            ->where('p.status', 'succeeded')
            ->whereBetween('p.created_at', [$from, $to])
            ->selectRaw('p.method, COUNT(*) as pay_count, SUM(p.amount) as total')
            ->groupBy('p.method')
            ->get()
            ->keyBy('method');

        $refunded = ReportScope::applyOrderScope(
            DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id'),
            $filters
        )
            ->where(fn ($q) => $q->where('r.status', 'succeeded')->orWhereNull('r.status'))
            ->whereBetween('r.created_at', [$from, $to])
            ->selectRaw('r.method, COUNT(*) as ref_count, SUM(r.amount) as total')
            ->groupBy('r.method')
            ->get()
            ->keyBy('method');

        $methods = collect(array_keys(CashShiftService::PAYMENT_METHODS))
            ->merge($paid->keys())
            ->merge($refunded->keys())
            ->unique()
            ->values();

        $rows = [];
        $collectedTotal = 0;
        $refundedTotal = 0;

        foreach ($methods as $method) {
            $pRow = $paid->get($method);
            $rRow = $refunded->get($method);
            $col = (int) ($pRow->total ?? 0);
            $ref = (int) ($rRow->total ?? 0);
            if ($col === 0 && $ref === 0) {
                continue;
            }
            $collectedTotal += $col;
            $refundedTotal += $ref;
            $rows[] = [
                'method' => (string) $method,
                'label' => CashShiftService::PAYMENT_METHODS[$method] ?? (string) $method,
                'payment_count' => (int) ($pRow->pay_count ?? 0),
                'refund_count' => (int) ($rRow->ref_count ?? 0),
                'collected' => $col,
                'refunded' => $ref,
                'net' => $col - $ref,
            ];
        }

        return [
            'collected_total' => $collectedTotal,
            'refunded_total' => $refundedTotal,
            'net_total' => $collectedTotal - $refundedTotal,
            'rows' => $rows,
        ];
    }

    /**
     * D13.38 — Báo cáo hiệu suất pha chế (KDS: thời gian chờ, thời gian pha, số món, pha lại).
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function kitchenPerformance(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $events = ReportScope::applyOrderScope(
            DB::table('kitchen_events as e')
                ->join('order_items as i', 'i.id', '=', 'e.order_item_id')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id')
                ->leftJoin('users as u', 'u.id', '=', 'e.actor_id'),
            $filters
        )
            ->whereBetween('e.created_at', [$from, $to])
            ->get(['e.event_type', 'e.duration_seconds', 'e.actor_id', 'u.name as actor_name', 'i.product_id', 'i.name_snapshot']);

        $waits = $events->where('event_type', 'start')->whereNotNull('duration_seconds');
        $makes = $events->where('event_type', 'ready')->whereNotNull('duration_seconds');
        $remakes = $events->where('event_type', 'remake');

        $served = ReportScope::applyOrderScope(
            DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id'),
            $filters
        )
            ->where('i.status', 'served')
            ->whereBetween(DB::raw('COALESCE(i.served_at, i.updated_at)'), [$from, $to])
            ->get(['i.id', 'i.product_id', 'i.name_snapshot', 'i.quantity']);

        $staffNames = $events->pluck('actor_name', 'actor_id')->filter();
        $byStaff = $makes->groupBy('actor_id')->map(function (Collection $rows, $actorId) use ($staffNames, $remakes): array {
            $sum = (int) $rows->sum('duration_seconds');
            $cnt = $rows->count();

            return [
                'staff_id' => $actorId !== '' ? (int) $actorId : null,
                'name' => (string) ($staffNames[$actorId] ?? 'Chưa xác định'),
                'items_completed' => $cnt,
                'make_avg_seconds' => $cnt > 0 ? intdiv($sum, $cnt) : null,
                'remakes' => $remakes->where('actor_id', $actorId)->count(),
            ];
        })->sortByDesc('items_completed')->values()->all();

        $byProductMap = [];
        foreach ($served as $s) {
            $pid = (int) $s->product_id;
            $byProductMap[$pid]['product_id'] = $pid;
            $byProductMap[$pid]['name'] = (string) $s->name_snapshot;
            $byProductMap[$pid]['served_quantity'] = ($byProductMap[$pid]['served_quantity'] ?? 0) + (int) $s->quantity;
            $byProductMap[$pid]['make_sum'] = $byProductMap[$pid]['make_sum'] ?? 0;
            $byProductMap[$pid]['make_cnt'] = $byProductMap[$pid]['make_cnt'] ?? 0;
            $byProductMap[$pid]['remakes'] = $byProductMap[$pid]['remakes'] ?? 0;
        }
        foreach ($makes as $m) {
            $pid = (int) $m->product_id;
            $byProductMap[$pid]['product_id'] = $pid;
            $byProductMap[$pid]['name'] = $byProductMap[$pid]['name'] ?? (string) $m->name_snapshot;
            $byProductMap[$pid]['served_quantity'] = $byProductMap[$pid]['served_quantity'] ?? 0;
            $byProductMap[$pid]['make_sum'] = ($byProductMap[$pid]['make_sum'] ?? 0) + (int) $m->duration_seconds;
            $byProductMap[$pid]['make_cnt'] = ($byProductMap[$pid]['make_cnt'] ?? 0) + 1;
            $byProductMap[$pid]['remakes'] = $byProductMap[$pid]['remakes'] ?? 0;
        }
        foreach ($remakes as $r) {
            $pid = (int) $r->product_id;
            $byProductMap[$pid]['product_id'] = $pid;
            $byProductMap[$pid]['name'] = $byProductMap[$pid]['name'] ?? (string) $r->name_snapshot;
            $byProductMap[$pid]['served_quantity'] = $byProductMap[$pid]['served_quantity'] ?? 0;
            $byProductMap[$pid]['make_sum'] = $byProductMap[$pid]['make_sum'] ?? 0;
            $byProductMap[$pid]['make_cnt'] = $byProductMap[$pid]['make_cnt'] ?? 0;
            $byProductMap[$pid]['remakes'] = ($byProductMap[$pid]['remakes'] ?? 0) + 1;
        }

        $byProduct = array_map(fn (array $p): array => [
            'product_id' => $p['product_id'],
            'name' => $p['name'],
            'served_quantity' => $p['served_quantity'],
            'make_avg_seconds' => $p['make_cnt'] > 0 ? intdiv($p['make_sum'], $p['make_cnt']) : null,
            'remakes' => $p['remakes'],
        ], array_values($byProductMap));
        usort($byProduct, fn (array $a, array $b): int => [$b['served_quantity'], $a['name']] <=> [$a['served_quantity'], $b['name']]);

        $waitCount = $waits->count();
        $makeCount = $makes->count();

        return [
            'wait_avg_seconds' => $waitCount > 0 ? intdiv((int) $waits->sum('duration_seconds'), $waitCount) : null,
            'make_avg_seconds' => $makeCount > 0 ? intdiv((int) $makes->sum('duration_seconds'), $makeCount) : null,
            'wait_samples' => $waitCount,
            'make_samples' => $makeCount,
            'served_quantity' => (int) $served->sum('quantity'),
            'remake_count' => $remakes->count(),
            'by_staff' => $byStaff,
            'by_product' => $byProduct,
        ];
    }

    /**
     * D13.39 — Báo cáo hiệu suất sử dụng bàn (tỷ lệ sử dụng, vòng quay bàn, thời gian phục vụ).
     *
     * @param  array{branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function tableUtilization(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $tablesQuery = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->whereNull('t.deleted_at')
            ->where('t.is_demo', false);

        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($tablesQuery, (int) $filters['branch_id'], 't.branch_id');
        }

        $tables = $tablesQuery
            ->orderBy('t.name')
            ->get(['t.id', 't.code', 't.name', 't.area', 'a.name as area_name']);

        if ($tables->isEmpty()) {
            return [
                'tables_count' => 0,
                'sessions_count' => 0,
                'total_guests' => 0,
                'total_occupied_minutes' => 0,
                'avg_duration_minutes' => null,
                'turnover_bp' => null,
                'occupancy_bp' => null,
                'by_table' => [],
                'by_area' => [],
            ];
        }

        $tableIds = $tables->pluck('id')->all();
        $sessions = DB::table('table_sessions')
            ->whereIn('cafe_table_id', $tableIds)
            ->where('created_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $from))
            ->get(['id', 'cafe_table_id', 'guests_count', 'created_at', 'closed_at']);

        $now = CarbonImmutable::now(ReportScope::TIMEZONE);
        $effectiveEnd = $to->lt($now) ? $to : $now;
        $periodMinutes = max(1, (int) $from->diffInMinutes($to) + 1);

        $statsByTable = [];
        foreach ($tables as $t) {
            $area = trim((string) ($t->area_name ?: $t->area ?: '')) ?: 'Khu vực chung';
            $statsByTable[(int) $t->id] = [
                'table_id' => (int) $t->id,
                'code' => (string) ($t->code ?? ''),
                'name' => (string) $t->name,
                'area' => $area,
                'sessions' => 0,
                'guests' => 0,
                'occupied_minutes' => 0,
            ];
        }

        foreach ($sessions as $s) {
            $tid = (int) $s->cafe_table_id;
            if (! isset($statsByTable[$tid])) {
                continue;
            }
            $sStart = CarbonImmutable::parse((string) $s->created_at, ReportScope::TIMEZONE);
            $sEnd = $s->closed_at ? CarbonImmutable::parse((string) $s->closed_at, ReportScope::TIMEZONE) : $effectiveEnd;

            $clampedStart = $sStart->gt($from) ? $sStart : $from;
            $clampedEnd = $sEnd->lt($effectiveEnd) ? $sEnd : $effectiveEnd;
            $mins = $clampedEnd->gt($clampedStart) ? (int) $clampedStart->diffInMinutes($clampedEnd) : 0;

            $statsByTable[$tid]['sessions']++;
            $statsByTable[$tid]['guests'] += (int) ($s->guests_count ?? 0);
            $statsByTable[$tid]['occupied_minutes'] += $mins;
        }

        $byArea = [];
        $byTable = [];
        $totalSessions = 0;
        $totalGuests = 0;
        $totalOccupied = 0;

        foreach ($statsByTable as $row) {
            $totalSessions += $row['sessions'];
            $totalGuests += $row['guests'];
            $totalOccupied += $row['occupied_minutes'];

            $row['avg_duration_minutes'] = $row['sessions'] > 0 ? intdiv($row['occupied_minutes'], $row['sessions']) : null;
            $row['occupancy_bp'] = min(10000, ReportScope::basisPoints($row['occupied_minutes'], $periodMinutes) ?? 0);
            $byTable[] = $row;

            $area = $row['area'];
            if (! isset($byArea[$area])) {
                $byArea[$area] = ['area' => $area, 'tables' => 0, 'sessions' => 0, 'guests' => 0, 'occupied_minutes' => 0];
            }
            $byArea[$area]['tables']++;
            $byArea[$area]['sessions'] += $row['sessions'];
            $byArea[$area]['guests'] += $row['guests'];
            $byArea[$area]['occupied_minutes'] += $row['occupied_minutes'];
        }

        $areaList = array_map(function (array $a) use ($periodMinutes): array {
            $cap = $a['tables'] * $periodMinutes;
            $a['turnover_bp'] = ReportScope::basisPoints($a['sessions'], $a['tables']);
            $a['occupancy_bp'] = min(10000, ReportScope::basisPoints($a['occupied_minutes'], $cap) ?? 0);

            return $a;
        }, array_values($byArea));

        $tablesCount = count($byTable);

        return [
            'tables_count' => $tablesCount,
            'sessions_count' => $totalSessions,
            'total_guests' => $totalGuests,
            'total_occupied_minutes' => $totalOccupied,
            'avg_duration_minutes' => $totalSessions > 0 ? intdiv($totalOccupied, $totalSessions) : null,
            'turnover_bp' => ReportScope::basisPoints($totalSessions, $tablesCount),
            'occupancy_bp' => min(10000, ReportScope::basisPoints($totalOccupied, $tablesCount * $periodMinutes) ?? 0),
            'by_table' => $byTable,
            'by_area' => $areaList,
        ];
    }

    /**
     * D13.40 — Báo cáo đánh giá khách hàng (điểm trung bình, phân bố 1–5 sao, vấn đề thường gặp).
     *
     * @return array<string, mixed>
     */
    public function reviews(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('reviews as r')
            ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
            ->whereBetween('r.created_at', [$from, $to])
            ->orderByDesc('r.id')
            ->get(['r.*', 'p.name as product_name']);

        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $byKind = [
            'product' => ['kind' => 'product', 'label' => 'Đánh giá món', 'count' => 0, 'rating_sum' => 0],
            'service' => ['kind' => 'service', 'label' => 'Đánh giá dịch vụ', 'count' => 0, 'rating_sum' => 0],
        ];
        $ratingSum = 0;
        $issues = [];

        foreach ($rows as $rev) {
            $rating = max(1, min(5, (int) $rev->rating));
            $ratingSum += $rating;
            $distribution[$rating]++;
            $kind = (string) ($rev->kind ?? 'service');
            if (! isset($byKind[$kind])) {
                $byKind[$kind] = ['kind' => $kind, 'label' => $kind, 'count' => 0, 'rating_sum' => 0];
            }
            $byKind[$kind]['count']++;
            $byKind[$kind]['rating_sum'] += $rating;

            if ($rating <= 3) {
                $topic = $kind === 'product' && $rev->product_name ? 'Món: '.$rev->product_name : 'Dịch vụ tại quán';
                $issues[$topic] = [
                    'topic' => $topic,
                    'low_rating_count' => ($issues[$topic]['low_rating_count'] ?? 0) + 1,
                    'latest_comment' => (string) ($rev->comment ?? ''),
                ];
            }
        }

        $totalCount = $rows->count();
        $avgX100 = $totalCount > 0 ? (int) bcdiv(bcmul((string) $ratingSum, '100', 0), (string) $totalCount, 0) : null;
        $avgLabel = $avgX100 !== null
            ? bcdiv((string) $avgX100, '100', 2).' / 5'
            : ReportScope::EMPTY_MESSAGE;

        $kindList = array_map(function (array $k): array {
            $avg = $k['count'] > 0 ? (int) bcdiv(bcmul((string) $k['rating_sum'], '100', 0), (string) $k['count'], 0) : null;

            return [
                'kind' => $k['kind'],
                'label' => $k['label'],
                'count' => $k['count'],
                'average_x100' => $avg,
                'average_label' => $avg !== null ? bcdiv((string) $avg, '100', 2).' / 5' : ReportScope::EMPTY_MESSAGE,
            ];
        }, array_values($byKind));

        $complaintsCount = 0;
        if (ReportScope::hasTable('contact_messages')) {
            $complaintsCount = DB::table('contact_messages')
                ->where('kind', 'complaint')
                ->whereBetween('created_at', [$from, $to])
                ->count();
        }

        $issueList = array_values($issues);
        usort($issueList, fn (array $a, array $b): int => $b['low_rating_count'] <=> $a['low_rating_count']);

        return [
            'total_count' => $totalCount,
            'approved_count' => $rows->where('status', 'approved')->count(),
            'pending_count' => $rows->where('status', 'pending')->count(),
            'hidden_count' => $rows->whereIn('status', ['hidden', 'rejected'])->count(),
            'average_rating_x100' => $avgX100,
            'average_rating_label' => $avgLabel,
            'distribution' => $distribution,
            'by_kind' => $kindList,
            'complaints_count' => $complaintsCount,
            'common_issues' => $issueList,
            'empty_message' => $totalCount === 0 ? ReportScope::EMPTY_MESSAGE : null,
        ];
    }
}
