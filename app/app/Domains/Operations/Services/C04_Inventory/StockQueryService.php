<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use App\Support\Stock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read side of C04: balances (C04.02), history (C04.15), alerts (C04.16..C04.19), kitchen flow (C04.05..C04.07, C04.23, C04.24),
 * consumption & valuation statistics (C04.26, C04.27) and export rows (C04.28). No writes except the expiry-warning setting.
 */
final class StockQueryService
{
    public const EXPIRY_DAYS_KEY = 'c04.expiry_warning_days';

    public const THRESHOLDS_KEY = 'c02.warehouse_thresholds';

    /**
     * @var array<string, string>
     */
    public const MOVEMENT_LABELS = [
        'opening' => 'Tồn đầu kỳ',
        'purchase' => 'Nhập kho',
        'consume' => 'Pha chế (bán hàng)',
        'reprepare' => 'Pha lại (remake)',
        'issue' => 'Xuất kho',
        'damaged' => 'Hàng hỏng',
        'loss' => 'Đổ vỡ / thất thoát',
        'internal' => 'Sử dụng nội bộ',
        'waste' => 'Hao hụt / hủy',
        'return' => 'Trả nhà cung cấp',
        'transfer_out' => 'Chuyển kho (xuất)',
        'transfer_in' => 'Chuyển kho (nhập)',
        'stocktake' => 'Kiểm kê',
        'adjustment' => 'Điều chỉnh',
        'reversal' => 'Bút toán đảo',
        'production_out' => 'Sản xuất (xuất NVL)',
        'production_in' => 'Sản xuất (nhập BTP)',
    ];

    /**
     * Consumption buckets for C04.26.
     *
     * @var array<string, string>
     */
    public const CONSUMPTION_BUCKETS = [
        'sales' => 'Bán hàng',
        'waste' => 'Hao hụt',
        'internal' => 'Nội bộ',
        'production' => 'Sản xuất',
    ];

    public static function movementLabel(string $type): string
    {
        return self::MOVEMENT_LABELS[$type] ?? Stock::MOVEMENT_LABELS[$type] ?? $type;
    }

    /**
     * @return Collection<int, object>
     */
    public function activeWarehouses(): Collection
    {
        return DB::table('warehouses')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
    }

    /**
     * Quantity (milli) of each ingredient per warehouse; ingredients without lots are attributed to the first warehouse,
     * mirroring StockLots::baseline().
     *
     * @return array<int, array<int, array{total: int, usable: int}>>
     */
    public function warehouseQuantities(): array
    {
        $today = now()->toDateString();
        $result = [];
        $rows = DB::table('stock_lots')
            ->where('quantity_milli', '>', 0)
            ->selectRaw('ingredient_id, warehouse_id, sum(quantity_milli) as total, sum(case when expires_on is null or expires_on >= ? then quantity_milli else 0 end) as usable', [$today])
            ->groupBy('ingredient_id', 'warehouse_id')
            ->get();
        foreach ($rows as $row) {
            $result[(int) $row->ingredient_id][(int) $row->warehouse_id] = ['total' => (int) $row->total, 'usable' => (int) $row->usable];
        }

        $withLots = DB::table('stock_lots')->distinct()->pluck('ingredient_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $firstWarehouse = (int) DB::table('warehouses')->orderBy('id')->value('id');
        foreach (DB::table('ingredients')->where('stock_milli', '>', 0)->get(['id', 'stock_milli']) as $ingredient) {
            if (! isset($withLots[(int) $ingredient->id]) && $firstWarehouse > 0) {
                $result[(int) $ingredient->id][$firstWarehouse] = ['total' => (int) $ingredient->stock_milli, 'usable' => (int) $ingredient->stock_milli];
            }
        }

        return $result;
    }

    /**
     * C04.02: physical, reserved, available and value per ingredient (optionally for one warehouse).
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: Collection<int, object>, totals: array{value: int, ingredients: int}}
     */
    public function balances(array $filters = []): array
    {
        $warehouseId = ! empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        $q = trim((string) ($filters['q'] ?? ''));
        $quantities = $this->warehouseQuantities();

        $rows = DB::table('ingredients')
            ->where('active', true)
            ->when($q !== '', fn ($query) => $query->where(fn ($sub) => $sub->where('name', 'like', '%'.$q.'%')->orWhere('code', 'like', '%'.$q.'%')))
            ->orderBy('name')
            ->get()
            ->map(function (object $ingredient) use ($quantities, $warehouseId): object {
                $perWarehouse = $quantities[(int) $ingredient->id] ?? [];
                $usableAll = array_sum(array_map(fn (array $row): int => $row['usable'], $perWarehouse));
                if ($warehouseId !== null) {
                    $ingredient->on_hand_milli = $perWarehouse[$warehouseId]['total'] ?? 0;
                    $ingredient->reserved_view_milli = null;
                    $ingredient->available_milli = $perWarehouse[$warehouseId]['usable'] ?? 0;
                } else {
                    $ingredient->on_hand_milli = (int) $ingredient->stock_milli;
                    $ingredient->reserved_view_milli = (int) $ingredient->reserved_milli;
                    $ingredient->available_milli = min((int) $ingredient->stock_milli, $usableAll) - (int) $ingredient->reserved_milli;
                }
                $ingredient->expired_milli = max(0, (int) $ingredient->stock_milli - $usableAll);
                $ingredient->per_warehouse = array_map(fn (array $row): int => $row['total'], $perWarehouse);
                $ingredient->value = StockLedgerService::valueOf(max(0, (int) $ingredient->on_hand_milli), (string) $ingredient->avg_cost);

                return $ingredient;
            });

        return [
            'rows' => $rows,
            'totals' => ['value' => (int) $rows->sum('value'), 'ingredients' => $rows->count()],
        ];
    }

    /**
     * C04.16..C04.19: low stock, over max, expiring soon and expired lots.
     *
     * @return array{low: Collection<int, array<string, mixed>>, over: Collection<int, array<string, mixed>>, expiring: Collection<int, object>, expired: Collection<int, object>, expiry_days: int}
     */
    public function alerts(): array
    {
        $quantities = $this->warehouseQuantities();
        $thresholds = $this->readJsonSetting(self::THRESHOLDS_KEY);
        $warehouses = DB::table('warehouses')->where('active', true)->pluck('name', 'id');
        $low = collect();
        $over = collect();

        foreach (DB::table('ingredients')->where('active', true)->orderBy('name')->get() as $ingredient) {
            $perWarehouse = $quantities[(int) $ingredient->id] ?? [];
            $usableAll = array_sum(array_map(fn (array $row): int => $row['usable'], $perWarehouse));
            $available = min((int) $ingredient->stock_milli, $usableAll) - (int) $ingredient->reserved_milli;
            $lowMilli = (int) $ingredient->low_stock_milli;
            if ($lowMilli > 0 && $available <= $lowMilli) {
                $low->push($this->alertRow($ingredient, null, 'Toàn quán', $available, $lowMilli));
            }
            if ($ingredient->max_stock_milli !== null && (int) $ingredient->max_stock_milli > 0 && (int) $ingredient->stock_milli > (int) $ingredient->max_stock_milli) {
                $over->push($this->alertRow($ingredient, null, 'Toàn quán', (int) $ingredient->stock_milli, (int) $ingredient->max_stock_milli));
            }

            foreach ($warehouses as $warehouseId => $warehouseName) {
                $setting = $thresholds[$ingredient->id.':'.$warehouseId] ?? null;
                if (! is_array($setting)) {
                    continue;
                }
                $quantity = $perWarehouse[(int) $warehouseId]['usable'] ?? 0;
                $warehouseLow = (int) ($setting['low_stock_milli'] ?? 0);
                if ($warehouseLow > 0 && $quantity <= $warehouseLow) {
                    $low->push($this->alertRow($ingredient, (int) $warehouseId, (string) $warehouseName, $quantity, $warehouseLow));
                }
                $warehouseMax = isset($setting['max_stock_milli']) ? (int) $setting['max_stock_milli'] : 0;
                $onHand = $perWarehouse[(int) $warehouseId]['total'] ?? 0;
                if ($warehouseMax > 0 && $onHand > $warehouseMax) {
                    $over->push($this->alertRow($ingredient, (int) $warehouseId, (string) $warehouseName, $onHand, $warehouseMax));
                }
            }
        }

        $days = $this->expiryDays();
        $today = now()->toDateString();
        $lots = DB::table('stock_lots as l')
            ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->where('l.quantity_milli', '>', 0)
            ->whereNotNull('l.expires_on')
            ->where('l.expires_on', '<=', now()->addDays($days)->toDateString())
            ->select('l.*', 'i.name as ingredient_name', 'i.unit', 'i.avg_cost', 'w.name as warehouse_name')
            ->orderBy('l.expires_on')
            ->get()
            ->map(function (object $lot): object {
                $lot->value = StockLedgerService::valueOf((int) $lot->quantity_milli, (string) $lot->avg_cost);

                return $lot;
            });

        return [
            'low' => $low,
            'over' => $over,
            'expiring' => $lots->filter(fn (object $lot): bool => $lot->expires_on >= $today)->values(),
            'expired' => $lots->filter(fn (object $lot): bool => $lot->expires_on < $today)->values(),
            'expiry_days' => $days,
        ];
    }

    public function expiryDays(): int
    {
        $value = DB::table('settings')->where('key', self::EXPIRY_DAYS_KEY)->value('value');

        return is_numeric($value) ? max(1, (int) $value) : 7;
    }

    /**
     * C04.18: configure the number of days before expiry that triggers a warning.
     */
    public function setExpiryDays(int $days): int
    {
        abort_if($days < 1 || $days > 365, 422, 'Số ngày cảnh báo phải từ 1 đến 365.');
        $before = $this->expiryDays();
        DB::table('settings')->updateOrInsert(['key' => self::EXPIRY_DAYS_KEY], ['value' => (string) $days, 'created_at' => now(), 'updated_at' => now()]);
        AuditService::record('inventory.expiry_days_updated', 'setting', 0, ['key' => self::EXPIRY_DAYS_KEY], ['days' => $before], ['days' => $days], branchId: RbacService::defaultBranchId());

        return $days;
    }

    /**
     * C04.15: movement history with source, actor and global on-hand balance after each movement.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function history(array $filters = [], int $limit = 300): Collection
    {
        return DB::table('stock_movements as m')
            ->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('stock_documents as d', 'd.id', '=', 'm.stock_document_id')
            ->when($filters['ingredient_id'] ?? null, fn ($query, $id) => $query->where('m.ingredient_id', (int) $id))
            ->when($filters['warehouse_id'] ?? null, fn ($query, $id) => $query->where('m.warehouse_id', (int) $id))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('m.type', $type))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('m.created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('m.created_at', '<=', $to.' 23:59:59'))
            ->select('m.*', 'i.name as ingredient_name', 'i.unit', 'u.name as user_name', 'w.name as warehouse_name', 'd.kind as document_kind')
            ->selectRaw('i.stock_milli - (select coalesce(sum(m2.change_milli), 0) from stock_movements m2 where m2.ingredient_id = m.ingredient_id and m2.id > m.id) as balance_after_milli')
            ->orderByDesc('m.id')
            ->limit($limit)
            ->get()
            ->map(function (object $movement): object {
                $movement->type_label = self::movementLabel((string) $movement->type);
                $movement->source = match (true) {
                    $movement->stock_document_id !== null => 'Phiếu kho #'.$movement->stock_document_id.($movement->document_kind ? ' ('.StockDocumentService::label((string) $movement->document_kind).')' : ''),
                    $movement->order_item_id !== null => 'Món #'.$movement->order_item_id.($movement->order_batch_id ? ' · lượt gọi #'.$movement->order_batch_id : ''),
                    default => 'Thao tác trực tiếp',
                };
                $movement->value = StockLedgerService::valueOf(abs((int) $movement->change_milli), (string) ($movement->unit_cost ?? '0'));

                return $movement;
            });
    }

    /**
     * C04.05..C04.07, C04.23, C04.24: reservations, remake consumption and cancel-after-prep waste (read-only views of the Shared flow).
     *
     * @return array{reserved: Collection<int, object>, recent: Collection<int, object>, remakes: Collection<int, object>, cancelled: Collection<int, object>}
     */
    public function kitchenFlow(): array
    {
        $base = fn () => DB::table('stock_reservations as r')
            ->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'r.order_item_id')
            ->select('r.*', 'i.name as ingredient_name', 'i.unit', 'oi.name_snapshot', 'oi.status as item_status');

        return [
            'reserved' => $base()->where('r.status', 'reserved')->orderBy('r.id')->limit(200)->get(),
            'recent' => $base()->whereIn('r.status', ['consumed', 'released'])->orderByDesc('r.updated_at')->orderByDesc('r.id')->limit(50)->get(),
            'remakes' => DB::table('stock_movements as m')
                ->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')
                ->leftJoin('order_items as oi', 'oi.id', '=', 'm.order_item_id')
                ->where('m.type', 'reprepare')
                ->select('m.*', 'i.name as ingredient_name', 'i.unit', 'oi.name_snapshot')
                ->orderByDesc('m.id')->limit(100)->get()
                ->map(function (object $row): object {
                    $row->value = StockLedgerService::valueOf(abs((int) $row->change_milli), (string) ($row->unit_cost ?? '0'));

                    return $row;
                }),
            'cancelled' => DB::table('waste_classifications as c')
                ->leftJoin('ingredients as i', 'i.id', '=', 'c.ingredient_id')
                ->leftJoin('order_items as oi', 'oi.id', '=', 'c.order_item_id')
                ->where('c.kind', 'cancelled_after_prep')
                ->select('c.*', 'i.name as ingredient_name', 'i.unit', 'oi.name_snapshot')
                ->orderByDesc('c.id')->limit(100)->get(),
        ];
    }

    /**
     * C04.26: outgoing quantities and cost split into sales, waste, internal use and production.
     * Cancel-after-prep classifications move value from sales to waste without counting the stock twice.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, totals: array<string, array{quantity_milli: int, cost: int}>}
     */
    public function consumption(?string $from = null, ?string $to = null): array
    {
        $from ??= now()->startOfMonth()->toDateString();
        $to ??= now()->toDateString();
        $bucketOf = fn (string $type): ?string => match ($type) {
            'consume' => 'sales',
            'reprepare', 'waste', 'damaged', 'loss' => 'waste',
            'internal' => 'internal',
            'production_out' => 'production',
            default => null,
        };

        $rows = [];
        $add = function (int $ingredientId, string $bucket, int $milli, string $cost) use (&$rows): void {
            $rows[$ingredientId][$bucket]['quantity_milli'] = ($rows[$ingredientId][$bucket]['quantity_milli'] ?? 0) + $milli;
            $rows[$ingredientId][$bucket]['cost'] = bcadd($rows[$ingredientId][$bucket]['cost'] ?? '0', $cost, 6);
        };

        $movements = DB::table('stock_movements')
            ->where('change_milli', '<', 0)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->get(['ingredient_id', 'type', 'change_milli', 'unit_cost']);
        foreach ($movements as $movement) {
            $bucket = $bucketOf((string) $movement->type);
            if ($bucket === null) {
                continue;
            }
            $milli = abs((int) $movement->change_milli);
            $add((int) $movement->ingredient_id, $bucket, $milli, bcmul(bcdiv((string) $milli, '1000', 3), (string) ($movement->unit_cost ?? '0'), 6));
        }

        $classified = DB::table('waste_classifications')
            ->where('kind', 'cancelled_after_prep')
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->get(['ingredient_id', 'quantity_milli', 'cost_amount']);
        foreach ($classified as $row) {
            if ($row->ingredient_id === null) {
                continue;
            }
            $add((int) $row->ingredient_id, 'sales', -(int) $row->quantity_milli, '-'.(int) $row->cost_amount);
            $add((int) $row->ingredient_id, 'waste', (int) $row->quantity_milli, (string) (int) $row->cost_amount);
        }

        $ingredients = DB::table('ingredients')->whereIn('id', array_keys($rows))->get()->keyBy('id');
        $totals = [];
        $result = collect($rows)->map(function (array $buckets, int $ingredientId) use ($ingredients, &$totals): array {
            $line = ['ingredient_id' => $ingredientId, 'name' => $ingredients[$ingredientId]->name ?? '#'.$ingredientId, 'unit' => $ingredients[$ingredientId]->unit ?? ''];
            foreach (array_keys(self::CONSUMPTION_BUCKETS) as $bucket) {
                $quantity = (int) ($buckets[$bucket]['quantity_milli'] ?? 0);
                $cost = StockLedgerService::roundVnd($buckets[$bucket]['cost'] ?? '0');
                $line[$bucket] = ['quantity_milli' => $quantity, 'cost' => $cost];
                $totals[$bucket]['quantity_milli'] = ($totals[$bucket]['quantity_milli'] ?? 0) + $quantity;
                $totals[$bucket]['cost'] = ($totals[$bucket]['cost'] ?? 0) + $cost;
            }

            return $line;
        })->sortBy('name')->values();

        return ['rows' => $result, 'totals' => $totals, 'from' => $from, 'to' => $to];
    }

    /**
     * C04.27: stock value at moving weighted average cost, reconciled with the movement ledger.
     *
     * @return array{rows: Collection<int, object>, total: int, method: string, mismatches: int}
     */
    public function valuation(): array
    {
        $ledger = DB::table('stock_movements')->selectRaw('ingredient_id, sum(change_milli) as total')->groupBy('ingredient_id')->pluck('total', 'ingredient_id');
        $lots = DB::table('stock_lots')->selectRaw('ingredient_id, sum(quantity_milli) as total')->groupBy('ingredient_id')->pluck('total', 'ingredient_id');
        $rows = DB::table('ingredients')
            ->where(fn ($query) => $query->where('active', true)->orWhere('stock_milli', '!=', 0))
            ->orderBy('name')
            ->get()
            ->map(function (object $ingredient) use ($ledger, $lots): object {
                $ingredient->value = StockLedgerService::valueOf(max(0, (int) $ingredient->stock_milli), (string) $ingredient->avg_cost);
                $ingredient->ledger_milli = (int) ($ledger[$ingredient->id] ?? 0);
                $ingredient->lots_milli = isset($lots[$ingredient->id]) ? (int) $lots[$ingredient->id] : null;
                $ingredient->ledger_matches = $ingredient->ledger_milli === (int) $ingredient->stock_milli;

                return $ingredient;
            });

        return [
            'rows' => $rows,
            'total' => (int) $rows->sum('value'),
            'method' => 'Bình quân gia quyền di động',
            'mismatches' => $rows->where('ledger_matches', false)->count(),
        ];
    }

    /**
     * C04.28: CSV rows for balances, lots or movements; cost columns only when allowed.
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, header: list<string>, rows: list<list<string|int>>}
     */
    public function exportRows(string $type, array $filters, bool $withCost): array
    {
        $format = fn (int $milli): string => Stock::format($milli);

        return match ($type) {
            'balances' => [
                'filename' => 'ton-kho-'.now()->format('Ymd-His').'.csv',
                'header' => array_merge(['Mã', 'Nguyên liệu', 'ĐVT', 'Tồn vật lý', 'Đang giữ', 'Khả dụng'], $withCost ? ['Giá vốn BQ', 'Giá trị (VND)'] : []),
                'rows' => $this->balances($filters)['rows']->map(fn (object $row): array => array_merge([
                    (string) $row->code, $row->name, $row->unit, $format((int) $row->on_hand_milli),
                    $row->reserved_view_milli === null ? '' : $format((int) $row->reserved_view_milli), $format((int) $row->available_milli),
                ], $withCost ? [(string) $row->avg_cost, (int) $row->value] : []))->all(),
            ],
            'lots' => [
                'filename' => 'lo-hang-'.now()->format('Ymd-His').'.csv',
                'header' => array_merge(['Mã lô', 'Nguyên liệu', 'Kho', 'Hạn dùng', 'Số lượng', 'ĐVT'], $withCost ? ['Giá trị (VND)'] : []),
                'rows' => DB::table('stock_lots as l')
                    ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
                    ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
                    ->where('l.quantity_milli', '>', 0)
                    ->when($filters['warehouse_id'] ?? null, fn ($query, $id) => $query->where('l.warehouse_id', (int) $id))
                    ->select('l.*', 'i.name as ingredient_name', 'i.unit', 'i.avg_cost', 'w.name as warehouse_name')
                    ->orderBy('i.name')->orderBy('l.expires_on')->get()
                    ->map(fn (object $lot): array => array_merge([
                        $lot->code, $lot->ingredient_name, $lot->warehouse_name, (string) ($lot->expires_on ?? ''), $format((int) $lot->quantity_milli), $lot->unit,
                    ], $withCost ? [StockLedgerService::valueOf((int) $lot->quantity_milli, (string) $lot->avg_cost)] : []))->all(),
            ],
            'movements' => [
                'filename' => 'lich-su-kho-'.now()->format('Ymd-His').'.csv',
                'header' => array_merge(['Thời gian', 'Nguyên liệu', 'Loại', 'Thay đổi', 'ĐVT', 'Số dư sau', 'Kho', 'Nguồn', 'Người thực hiện', 'Lý do'], $withCost ? ['Giá trị (VND)'] : []),
                'rows' => $this->history($filters, 5000)->map(fn (object $row): array => array_merge([
                    (string) $row->created_at, $row->ingredient_name, $row->type_label, ((int) $row->change_milli > 0 ? '+' : '-').$format(abs((int) $row->change_milli)),
                    $row->unit, $format((int) $row->balance_after_milli), (string) ($row->warehouse_name ?? ''), $row->source, (string) ($row->user_name ?? ''), (string) $row->reason,
                ], $withCost ? [(int) $row->value] : []))->all(),
            ],
            default => abort(404, 'Loại báo cáo không hợp lệ.'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function alertRow(object $ingredient, ?int $warehouseId, string $scope, int $quantity, int $threshold): array
    {
        return [
            'ingredient_id' => (int) $ingredient->id,
            'name' => $ingredient->name,
            'unit' => $ingredient->unit,
            'warehouse_id' => $warehouseId,
            'scope' => $scope,
            'quantity_milli' => $quantity,
            'threshold_milli' => $threshold,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonSetting(string $key): array
    {
        $raw = DB::table('settings')->where('key', $key)->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
