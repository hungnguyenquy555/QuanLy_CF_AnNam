<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class StockLots
{
    public static function baseline(object $ingredient, ?int $quantity = null): void
    {
        if (! DB::table('stock_lots')->where('ingredient_id', $ingredient->id)->exists() && ($quantity ?? $ingredient->stock_milli) > 0) {
            self::add($ingredient->id, (int) ($quantity ?? $ingredient->stock_milli), ['lot_code' => 'TON-DAU-'.$ingredient->id]);
        }
    }

    public static function add(int $ingredient, int $quantity, array $context = []): int
    {
        if ($context['restore_lot_id'] ?? null) {
            $lot = DB::table('stock_lots')->where('id', $context['restore_lot_id'])->where('ingredient_id', $ingredient)->lockForUpdate()->first();
            abort_unless($lot, 409, 'Không tìm thấy lô gốc để khôi phục.');
            DB::table('stock_lots')->where('id', $lot->id)->increment('quantity_milli', $quantity, ['updated_at' => now()]);

            return (int) $lot->id;
        }

        return DB::table('stock_lots')->insertGetId([
            'ingredient_id' => $ingredient, 'quantity_milli' => $quantity,
            'warehouse_id' => $context['warehouse_id'] ?? DB::table('warehouses')->orderBy('id')->value('id'),
            'stock_document_id' => $context['stock_document_id'] ?? null,
            'code' => $context['lot_code'] ?? 'LO-'.bin2hex(random_bytes(5)),
            'expires_on' => $context['expires_on'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function usable(object $ingredient): int
    {
        self::baseline($ingredient);

        return (int) DB::table('stock_lots')->where('ingredient_id', $ingredient->id)
            ->whereIn('warehouse_id', DB::table('warehouses')->where('active', true)->select('id'))
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString()))->sum('quantity_milli');
    }

    /**
     * usable() for many ingredients at once, read only: ingredients without any lot are left out of the result.
     *
     * @param  list<int>  $ingredientIds
     * @return array<int, int>
     */
    public static function usableByIngredient(array $ingredientIds): array
    {
        $withLots = DB::table('stock_lots')->whereIntegerInRaw('ingredient_id', $ingredientIds)->distinct()->pluck('ingredient_id');
        $usable = DB::table('stock_lots')->whereIntegerInRaw('ingredient_id', $ingredientIds)
            ->whereIn('warehouse_id', DB::table('warehouses')->where('active', true)->select('id'))
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString()))
            ->selectRaw('ingredient_id, sum(quantity_milli) as total')->groupBy('ingredient_id')->pluck('total', 'ingredient_id');

        return $withLots->mapWithKeys(fn ($id): array => [(int) $id => (int) ($usable[$id] ?? 0)])->all();
    }

    public static function take(int $ingredient, int $quantity, string $type, array $context = []): array
    {
        $lots = DB::table('stock_lots')->where('ingredient_id', $ingredient)->where('quantity_milli', '>', 0)
            ->when($context['warehouse_id'] ?? null, fn ($query, $warehouse) => $query->where('warehouse_id', $warehouse))
            ->when($context['stock_lot_id'] ?? null, fn ($query, $lot) => $query->where('id', $lot))
            ->when($type === 'consume', fn ($query) => $query
                ->whereIn('warehouse_id', DB::table('warehouses')->where('active', true)->select('id'))
                ->where(fn ($expiry) => $expiry->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString())))
            ->orderByRaw('expires_on is null')->orderBy('expires_on')->orderBy('id')->lockForUpdate()->get();
        abort_if((int) $lots->sum('quantity_milli') < $quantity, 409, 'Không đủ tồn hợp lệ trong kho/lô đã chọn. Kiểm tra hạn sử dụng.');
        $taken = [];
        foreach ($lots as $lot) {
            $used = min($quantity, (int) $lot->quantity_milli);
            $taken[] = ['restore_lot_id' => $lot->id, 'warehouse_id' => $lot->warehouse_id, 'lot_code' => $lot->code, 'expires_on' => $lot->expires_on, 'quantity_milli' => $used];
            DB::table('stock_lots')->where('id', $lot->id)->decrement('quantity_milli', $used, ['updated_at' => now()]);
            $quantity -= $used;
            if ($quantity === 0) {
                break;
            }
        }

        return $taken;
    }

    public static function record(int $ingredientId, int $change, string $type, array $context = []): void
    {
        if ($context['skip_lots'] ?? false) {
            return;
        }
        $ingredient = DB::table('ingredients')->find($ingredientId);
        self::baseline($ingredient, max(0, (int) $ingredient->stock_milli - $change));
        if ($change > 0) {
            self::add($ingredientId, $change, $context);
        } elseif ($change < 0) {
            $taken = self::take($ingredientId, -$change, $type, $context);
            if ($context['stock_document_line_id'] ?? null) {
                DB::table('stock_document_lines')->where('id', $context['stock_document_line_id'])->update(['lot_snapshot' => json_encode($taken)]);
            }
        }
    }
}
