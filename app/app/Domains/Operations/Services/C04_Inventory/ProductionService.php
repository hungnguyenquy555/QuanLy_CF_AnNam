<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C04.25 — semi-finished production: issue the inputs and receive the output in one transaction,
 * the output value equals the cost of the inputs consumed (value allocation).
 * Uses the formula saved by C02 (setting c02.semi_finished_recipes).
 */
final class ProductionService
{
    public const RECIPES_KEY = 'c02.semi_finished_recipes';

    public function __construct(private readonly StockLedgerService $ledger) {}

    /**
     * Semi-finished ingredients that have a saved formula.
     *
     * @return Collection<int, object>
     */
    public function producible(): Collection
    {
        $recipes = $this->recipes();

        return DB::table('ingredients')
            ->where('active', true)
            ->where('is_semi_finished', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (object $ingredient): bool => isset($recipes[(string) $ingredient->id]))
            ->map(function (object $ingredient) use ($recipes): object {
                $ingredient->recipe = $recipes[(string) $ingredient->id];

                return $ingredient;
            })
            ->values();
    }

    /**
     * @param  array{ingredient_id: int|string, warehouse_id: int|string, quantity: string, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function produce(array $data, string $requestKey, int $actorId): array
    {
        $payload = [
            'ingredient_id' => (int) $data['ingredient_id'],
            'warehouse_id' => (int) $data['warehouse_id'],
            'quantity' => (string) $data['quantity'],
        ];

        return IdempotencyService::run('c04.production', $requestKey, $payload, function () use ($data, $requestKey, $actorId): array {
            $outputId = (int) $data['ingredient_id'];
            $recipe = $this->recipes()[(string) $outputId] ?? null;
            abort_unless(is_array($recipe) && ! empty($recipe['components']), 422, 'Bán thành phẩm chưa có công thức sản xuất (khai báo tại C02).');
            $output = DB::table('ingredients')->find($outputId);
            abort_unless($output && (bool) $output->is_semi_finished && (bool) $output->active, 422, 'Nguyên liệu không phải bán thành phẩm đang sử dụng.');
            $warehouse = $this->ledger->activeWarehouse((int) $data['warehouse_id']);
            $outputMilli = InventoryService::decimalToMilli((string) $data['quantity']);
            abort_if($outputMilli <= 0, 422, 'Số lượng sản xuất phải lớn hơn 0.');
            $yieldMilli = max(1, (int) $recipe['yield_milli']);

            $label = 'Sản xuất '.$output->name.(! empty($data['note']) ? ': '.$data['note'] : '');
            $documentId = DB::table('stock_documents')->insertGetId([
                'kind' => 'production',
                'status' => 'posted',
                'warehouse_id' => $warehouse->id,
                'user_id' => $actorId,
                'request_key' => $this->uuidOrNew($requestKey),
                'reason' => mb_substr($label, 0, 200),
                'posted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $components = collect($recipe['components'])->sortBy('ingredient_id')->values();
            $totalCost = 0;
            foreach ($components as $component) {
                $required = (int) bcdiv(
                    bcadd(bcmul((string) $component['quantity_milli'], (string) $outputMilli, 0), (string) intdiv($yieldMilli, 2), 0),
                    (string) $yieldMilli,
                    0
                );
                if ($required <= 0) {
                    continue;
                }
                $ingredient = $this->ledger->lockIngredient((int) $component['ingredient_id']);
                $result = $this->ledger->decrease($ingredient, (int) $warehouse->id, $required, 'production_out', $label, ['stock_document_id' => $documentId]);
                $totalCost += $result['cost'];
                DB::table('stock_document_lines')->insert([
                    'stock_document_id' => $documentId,
                    'ingredient_id' => $ingredient->id,
                    'quantity_milli' => $required,
                    'total_cost' => $result['cost'],
                    'lot_snapshot' => json_encode($result['lots'], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $outputIngredient = $this->ledger->lockIngredient($outputId);
            $lotCode = 'SX-'.$documentId;
            $expiresOn = $outputIngredient->shelf_life_days ? now()->addDays((int) $outputIngredient->shelf_life_days)->toDateString() : null;
            $received = $this->ledger->increase($outputIngredient, (int) $warehouse->id, $outputMilli, $totalCost, 'production_in', $label, [
                'stock_document_id' => $documentId,
                'lot_code' => $lotCode,
                'expires_on' => $expiresOn,
            ]);
            DB::table('stock_document_lines')->insert([
                'stock_document_id' => $documentId,
                'ingredient_id' => $outputId,
                'stock_lot_id' => $received['lot_id'],
                'quantity_milli' => $outputMilli,
                'total_cost' => $totalCost,
                'lot_code' => $lotCode,
                'expires_on' => $expiresOn,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record('stock.production_posted', 'stock_document', $documentId, [
                'output_ingredient_id' => $outputId,
                'output_milli' => $outputMilli,
                'total_cost' => $totalCost,
                'components' => $components->count(),
            ]);

            return [
                'resource_type' => 'stock_document',
                'resource_id' => $documentId,
                'document_id' => $documentId,
                'output_milli' => $outputMilli,
                'total_cost' => $totalCost,
                'message' => 'Đã sản xuất '.InventoryService::format($outputMilli).' '.$output->unit.' '.$output->name.'.',
            ];
        }, $actorId);
    }

    /**
     * @return array<string, mixed>
     */
    private function recipes(): array
    {
        $raw = DB::table('settings')->where('key', self::RECIPES_KEY)->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function uuidOrNew(string $key): string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) === 1
            && ! DB::table('stock_documents')->where('request_key', $key)->exists()
            ? $key
            : (string) Str::uuid();
    }
}
