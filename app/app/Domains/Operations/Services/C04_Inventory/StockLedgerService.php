<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\InventoryService;
use App\Support\Stock;
use App\Support\StockLots;
use Illuminate\Support\Facades\DB;

/**
 * Low-level, append-only stock ledger for module C04 (BR-03, BR-04).
 * Every quantity change goes through increase()/decrease()/transfer(): balances are never edited directly,
 * each change writes a new stock_movements row, available = on_hand - reserved is never driven negative,
 * and cost uses the moving weighted average computed with bcmath (no float).
 * Callers must already be inside DB::transaction().
 */
final class StockLedgerService
{
    /**
     * Round a decimal VND string half-up to an integer amount.
     */
    public static function roundVnd(string $amount): int
    {
        $negative = bccomp($amount, '0', 6) < 0;
        $absolute = $negative ? bcmul($amount, '-1', 6) : $amount;
        $rounded = bcdiv(bcadd($absolute, '0.5', 6), '1', 0);

        return (int) ($negative ? '-'.$rounded : $rounded);
    }

    /**
     * Value (VND) of a milli-unit quantity at a per-base-unit cost.
     */
    public static function valueOf(int $milli, string $unitCost): int
    {
        return self::roundVnd(bcmul(bcdiv((string) $milli, '1000', 3), $unitCost, 6));
    }

    /**
     * Total cost (VND) of a quantity entered in a given unit at a unit price.
     */
    public static function lineTotal(string $quantity, int $unitPrice): int
    {
        return self::roundVnd(bcmul($quantity, (string) $unitPrice, 6));
    }

    public function lockIngredient(int $ingredientId): object
    {
        $ingredient = DB::table('ingredients')->where('id', $ingredientId)->lockForUpdate()->first();
        abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

        return $ingredient;
    }

    public function activeWarehouse(int $warehouseId): object
    {
        $warehouse = DB::table('warehouses')->where('id', $warehouseId)->first();
        abort_unless($warehouse, 404, 'Không tìm thấy kho.');
        abort_unless((bool) $warehouse->active, 409, 'Kho "'.$warehouse->name.'" đang ngừng hoạt động.');

        return $warehouse;
    }

    /**
     * Physical quantity of an ingredient in one warehouse (sum of lots); usable excludes expired lots.
     */
    public function warehouseQuantity(int $ingredientId, int $warehouseId, bool $usableOnly = false): int
    {
        return (int) DB::table('stock_lots')
            ->where('ingredient_id', $ingredientId)
            ->where('warehouse_id', $warehouseId)
            ->when($usableOnly, fn ($query) => $query->where(fn ($expiry) => $expiry
                ->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString())))
            ->sum('quantity_milli');
    }

    /**
     * Add stock with a known total cost and update the moving weighted average cost.
     *
     * @param  array<string, mixed>  $links
     * @return array{movement_id: int, lot_id: int|null, avg_cost: string, unit_cost: string}
     */
    public function increase(object $ingredient, int $warehouseId, int $quantityMilli, int $totalCost, string $type, string $reason, array $links = []): array
    {
        abort_if($quantityMilli <= 0, 422, 'Số lượng phải lớn hơn 0.');
        abort_if($totalCost < 0, 422, 'Giá trị không được âm.');

        $currentStock = bcdiv((string) max(0, (int) $ingredient->stock_milli), '1000', 3);
        $added = bcdiv((string) $quantityMilli, '1000', 3);
        $currentValue = bcmul($currentStock, (string) $ingredient->avg_cost, 8);
        $newAverage = bcdiv(bcadd($currentValue, (string) $totalCost, 8), bcadd($currentStock, $added, 3), 4);
        $newStock = (int) $ingredient->stock_milli + $quantityMilli;

        DB::table('ingredients')->where('id', $ingredient->id)->update([
            'stock_milli' => $newStock,
            'stock_decimal' => InventoryService::milliToDecimal($newStock),
            'avg_cost' => $newAverage,
            'updated_at' => now(),
        ]);

        $unitCost = bcdiv((string) $totalCost, $added, 4);
        Stock::movement((int) $ingredient->id, $type, $quantityMilli, $reason, $unitCost, $links + ['warehouse_id' => $warehouseId]);

        $lotId = isset($links['restore_lot_id'])
            ? (int) $links['restore_lot_id']
            : DB::table('stock_lots')->where('ingredient_id', $ingredient->id)->where('warehouse_id', $warehouseId)->orderByDesc('id')->value('id');

        return [
            'movement_id' => $this->lastMovementId((int) $ingredient->id),
            'lot_id' => $lotId !== null ? (int) $lotId : null,
            'avg_cost' => $newAverage,
            'unit_cost' => $unitCost,
        ];
    }

    /**
     * Remove stock at the current average cost, FEFO across lots of one warehouse.
     *
     * @param  array<string, mixed>  $links
     * @return array{movement_id: int, cost: int, unit_cost: string, lots: list<array<string, mixed>>}
     */
    public function decrease(
        object $ingredient,
        int $warehouseId,
        int $quantityMilli,
        string $type,
        string $reason,
        array $links = [],
        bool $respectReserved = true,
        ?int $lotId = null,
        bool $allowExpired = false
    ): array {
        abort_if($quantityMilli <= 0, 422, 'Số lượng phải lớn hơn 0.');
        $onHand = (int) $ingredient->stock_milli;
        abort_if($onHand - $quantityMilli < 0, 409, sprintf(
            'Không đủ %s: tồn %s %s, cần %s %s.',
            $ingredient->name, Stock::format($onHand), $ingredient->unit, Stock::format($quantityMilli), $ingredient->unit,
        ));
        if ($respectReserved) {
            $available = $onHand - (int) $ingredient->reserved_milli;
            abort_if($available < $quantityMilli, 409, sprintf(
                'Không đủ tồn khả dụng %s: khả dụng %s %s (đang giữ cho món đã xác nhận %s %s), cần %s %s.',
                $ingredient->name, Stock::format($available), $ingredient->unit,
                Stock::format((int) $ingredient->reserved_milli), $ingredient->unit,
                Stock::format($quantityMilli), $ingredient->unit,
            ));
        }

        StockLots::baseline($ingredient);
        $taken = StockLots::take((int) $ingredient->id, $quantityMilli, $allowExpired ? $type : 'consume', [
            'warehouse_id' => $warehouseId,
            'stock_lot_id' => $lotId,
        ]);

        $newStock = $onHand - $quantityMilli;
        DB::table('ingredients')->where('id', $ingredient->id)->update([
            'stock_milli' => $newStock,
            'stock_decimal' => InventoryService::milliToDecimal($newStock),
            'updated_at' => now(),
        ]);

        $unitCost = (string) $ingredient->avg_cost;
        Stock::movement((int) $ingredient->id, $type, -$quantityMilli, $reason, $unitCost, $links + [
            'warehouse_id' => $warehouseId,
            'skip_lots' => true,
        ]);

        return [
            'movement_id' => $this->lastMovementId((int) $ingredient->id),
            'cost' => self::valueOf($quantityMilli, $unitCost),
            'unit_cost' => $unitCost,
            'lots' => $taken,
        ];
    }

    /**
     * Move stock between two warehouses: linked transfer_out / transfer_in movements, same quantity and value.
     *
     * @param  array<string, mixed>  $links
     * @return array{cost: int, lots: list<array<string, mixed>>}
     */
    public function transfer(object $ingredient, int $fromWarehouseId, int $toWarehouseId, int $quantityMilli, string $reason, array $links = [], ?int $lotId = null): array
    {
        abort_if($fromWarehouseId === $toWarehouseId, 422, 'Kho nhận phải khác kho xuất.');
        abort_if($quantityMilli <= 0, 422, 'Số lượng phải lớn hơn 0.');

        StockLots::baseline($ingredient);
        $taken = StockLots::take((int) $ingredient->id, $quantityMilli, 'consume', [
            'warehouse_id' => $fromWarehouseId,
            'stock_lot_id' => $lotId,
        ]);
        foreach ($taken as $lot) {
            StockLots::add((int) $ingredient->id, (int) $lot['quantity_milli'], [
                'warehouse_id' => $toWarehouseId,
                'stock_document_id' => $links['stock_document_id'] ?? null,
                'lot_code' => $lot['lot_code'],
                'expires_on' => $lot['expires_on'],
            ]);
        }

        $unitCost = (string) $ingredient->avg_cost;
        Stock::movement((int) $ingredient->id, 'transfer_out', -$quantityMilli, $reason, $unitCost, $links + [
            'warehouse_id' => $fromWarehouseId, 'skip_lots' => true,
        ]);
        Stock::movement((int) $ingredient->id, 'transfer_in', $quantityMilli, $reason, $unitCost, $links + [
            'warehouse_id' => $toWarehouseId, 'skip_lots' => true,
        ]);

        return ['cost' => self::valueOf($quantityMilli, $unitCost), 'lots' => $taken];
    }

    /**
     * Remove a specific posted receipt lot (reversal of a receipt / positive adjustment), taking its value out of the average.
     *
     * @param  array<string, mixed>  $links
     */
    public function removeReceivedLot(object $ingredient, int $lotId, int $quantityMilli, int $totalCost, string $reason, array $links = []): int
    {
        $lot = DB::table('stock_lots')->where('id', $lotId)->where('ingredient_id', $ingredient->id)->lockForUpdate()->first();
        abort_unless($lot && (int) $lot->quantity_milli >= $quantityMilli, 409, 'Lô đã được sử dụng, chuyển hoặc xuất. Không thể đảo phiếu; hãy lập phiếu điều chỉnh.');
        abort_if((int) $ingredient->stock_milli - $quantityMilli < (int) $ingredient->reserved_milli, 409, 'Đảo phiếu sẽ làm tồn khả dụng âm vì nguyên liệu đang được giữ cho món đã xác nhận.');

        $stockValue = bcmul(bcdiv((string) $ingredient->stock_milli, '1000', 3), (string) $ingredient->avg_cost, 8);
        $remainingValue = bcsub($stockValue, (string) $totalCost, 8);
        abort_if(bccomp($remainingValue, '0', 4) < 0, 409, 'Giá trị tồn đã thay đổi, không thể đảo. Cần lập điều chỉnh riêng.');
        $newStock = (int) $ingredient->stock_milli - $quantityMilli;
        $newAverage = $newStock > 0 ? bcdiv($remainingValue, bcdiv((string) $newStock, '1000', 3), 4) : '0';

        StockLots::take((int) $ingredient->id, $quantityMilli, 'reversal', ['stock_lot_id' => $lotId]);
        DB::table('ingredients')->where('id', $ingredient->id)->update([
            'stock_milli' => $newStock,
            'stock_decimal' => InventoryService::milliToDecimal($newStock),
            'avg_cost' => $newAverage,
            'updated_at' => now(),
        ]);
        $unitCost = bcdiv((string) $totalCost, bcdiv((string) $quantityMilli, '1000', 3), 4);
        Stock::movement((int) $ingredient->id, 'reversal', -$quantityMilli, $reason, $unitCost, $links + [
            'warehouse_id' => (int) $lot->warehouse_id, 'skip_lots' => true,
        ]);

        return $this->lastMovementId((int) $ingredient->id);
    }

    private function lastMovementId(int $ingredientId): int
    {
        return (int) DB::table('stock_movements')->where('ingredient_id', $ingredientId)->max('id');
    }
}
