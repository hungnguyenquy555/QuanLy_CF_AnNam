<?php

namespace App\Domains\Operations\Services\C08_Delivery;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C08.02, C08.03, C08.04 — Khu vực giao hàng, kiểm tra địa chỉ/vùng phục vụ và tính phí giao hàng bằng số nguyên VND.
 */
final class DeliveryZoneService
{
    private const RULE_PREFIX = 'c08.zone_rules.';

    /**
     * Danh sách tất cả khu vực giao hàng kèm quy tắc phụ phí và ngưỡng miễn phí.
     *
     * @return Collection<int, object>
     */
    public function listZones(bool $onlyActive = false): Collection
    {
        $zones = DB::table('delivery_zones')
            ->when($onlyActive, fn ($q) => $q->where('active', true))
            ->orderByDesc('active')
            ->orderBy('name')
            ->get();

        $rulesMap = $this->loadRulesMap($zones->pluck('id')->all());

        return $zones->map(fn (object $zone): object => $this->hydrateZone($zone, $rulesMap[(int) $zone->id] ?? []));
    }

    public function findZoneOrFail(int $zoneId): object
    {
        $zone = DB::table('delivery_zones')->find($zoneId);
        abort_unless($zone !== null, 404, 'Không tìm thấy khu vực giao hàng.');

        $rules = $this->loadRulesMap([$zoneId])[$zoneId] ?? [];

        return $this->hydrateZone($zone, $rules);
    }

    /**
     * C08.03 — Thêm mới hoặc cập nhật khu vực giao hàng.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveZone(array $data, ?int $zoneId = null): object
    {
        return DB::transaction(function () use ($data, $zoneId): object {
            $name = trim((string) $data['name']);
            $description = trim((string) $data['description']);
            $fee = (int) $data['fee'];
            abort_if($fee < 0, 422, 'Phí giao hàng không được âm.');

            $duplicate = DB::table('delivery_zones')
                ->where('name', $name)
                ->when($zoneId !== null, fn ($q) => $q->where('id', '!=', $zoneId))
                ->exists();
            abort_if($duplicate, 422, 'Tên khu vực giao hàng đã tồn tại.');

            $before = null;
            if ($zoneId !== null) {
                $before = DB::table('delivery_zones')->where('id', $zoneId)->lockForUpdate()->first();
                abort_unless($before !== null, 404, 'Không tìm thấy khu vực giao hàng.');

                DB::table('delivery_zones')->where('id', $zoneId)->update([
                    'name' => $name,
                    'description' => $description,
                    'fee' => $fee,
                    'active' => array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $before->active,
                    'updated_at' => now(),
                ]);
                $id = $zoneId;
            } else {
                $id = (int) DB::table('delivery_zones')->insertGetId([
                    'name' => $name,
                    'description' => $description,
                    'fee' => $fee,
                    'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $existingRules = $this->loadRulesMap([$id])[$id] ?? [];
            $mergedRules = array_merge($existingRules, [
                'max_distance_km' => isset($data['max_distance_km']) && $data['max_distance_km'] !== ''
                    ? (string) $data['max_distance_km']
                    : ($existingRules['max_distance_km'] ?? null),
                'boundary_notes' => array_key_exists('boundary_notes', $data)
                    ? trim((string) $data['boundary_notes'])
                    : ($existingRules['boundary_notes'] ?? ''),
                'surcharge_amount' => array_key_exists('surcharge_amount', $data)
                    ? max(0, (int) $data['surcharge_amount'])
                    : (int) ($existingRules['surcharge_amount'] ?? 0),
                'surcharge_label' => array_key_exists('surcharge_label', $data)
                    ? trim((string) $data['surcharge_label'])
                    : (string) ($existingRules['surcharge_label'] ?? ''),
                'free_shipping_threshold' => array_key_exists('free_shipping_threshold', $data)
                    ? max(0, (int) $data['free_shipping_threshold'])
                    : (int) ($existingRules['free_shipping_threshold'] ?? 0),
            ]);
            $this->persistRules($id, $mergedRules);

            $after = DB::table('delivery_zones')->find($id);
            AuditService::record(
                $before ? 'c08.zone.updated' : 'c08.zone.created',
                'delivery_zone',
                $id,
                ['name' => $name, 'fee' => $fee],
                $before ? ['name' => $before->name, 'fee' => (int) $before->fee, 'active' => (bool) $before->active] : null,
                ['name' => $after->name, 'fee' => (int) $after->fee, 'active' => (bool) $after->active, 'rules' => $mergedRules]
            );

            return $this->hydrateZone($after, $mergedRules);
        }, 3);
    }

    /**
     * C08.03 — Bật hoặc tắt khu vực giao hàng.
     */
    public function toggleZone(int $zoneId, ?bool $active = null): object
    {
        return DB::transaction(function () use ($zoneId, $active): object {
            $zone = DB::table('delivery_zones')->where('id', $zoneId)->lockForUpdate()->first();
            abort_unless($zone !== null, 404, 'Không tìm thấy khu vực giao hàng.');

            $nextActive = $active ?? ! (bool) $zone->active;
            DB::table('delivery_zones')->where('id', $zoneId)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'c08.zone.toggled',
                'delivery_zone',
                $zoneId,
                ['active' => $nextActive],
                ['active' => (bool) $zone->active],
                ['active' => $nextActive]
            );

            return $this->findZoneOrFail($zoneId);
        }, 3);
    }

    /**
     * C08.04 — Thiết lập quy tắc phí giao hàng (phí cơ bản, phụ phí, ngưỡng miễn phí).
     *
     * @param  array<string, mixed>  $rules
     */
    public function saveFeeRules(int $zoneId, array $rules): object
    {
        return DB::transaction(function () use ($zoneId, $rules): object {
            $zone = DB::table('delivery_zones')->where('id', $zoneId)->lockForUpdate()->first();
            abort_unless($zone !== null, 404, 'Không tìm thấy khu vực giao hàng.');

            $baseFee = array_key_exists('fee', $rules) && $rules['fee'] !== null
                ? (int) $rules['fee']
                : (int) $zone->fee;
            $surcharge = max(0, (int) ($rules['surcharge_amount'] ?? 0));
            $freeThreshold = max(0, (int) ($rules['free_shipping_threshold'] ?? 0));
            $surchargeLabel = trim((string) ($rules['surcharge_label'] ?? ''));

            abort_if($baseFee < 0 || $surcharge < 0 || $freeThreshold < 0, 422, 'Giá trị phí không được âm.');

            DB::table('delivery_zones')->where('id', $zoneId)->update([
                'fee' => $baseFee,
                'updated_at' => now(),
            ]);

            $existing = $this->loadRulesMap([$zoneId])[$zoneId] ?? [];
            $nextRules = array_merge($existing, [
                'surcharge_amount' => $surcharge,
                'surcharge_label' => $surchargeLabel,
                'free_shipping_threshold' => $freeThreshold,
                'max_distance_km' => array_key_exists('max_distance_km', $rules)
                    ? ($rules['max_distance_km'] !== '' && $rules['max_distance_km'] !== null ? (string) $rules['max_distance_km'] : null)
                    : ($existing['max_distance_km'] ?? null),
            ]);
            $this->persistRules($zoneId, $nextRules);

            AuditService::record(
                'c08.zone_fee.updated',
                'delivery_zone',
                $zoneId,
                ['fee' => $baseFee, 'surcharge_amount' => $surcharge, 'free_shipping_threshold' => $freeThreshold],
                ['fee' => (int) $zone->fee, 'rules' => $existing],
                ['fee' => $baseFee, 'rules' => $nextRules]
            );

            return $this->findZoneOrFail($zoneId);
        }, 3);
    }

    /**
     * C08.04 — Tính phí giao hàng bằng số nguyên VND trên server.
     *
     * @return array{zone_id: int, zone_name: string, base_fee: int, surcharge: int, surcharge_label: string, free_shipping_threshold: int, free_applied: bool, total_fee: int}
     */
    public function calculateFee(int $zoneId, int $orderSubtotal, bool $applySurcharge = false): array
    {
        $zone = $this->findZoneOrFail($zoneId);
        abort_unless((bool) $zone->active, 409, 'Khu vực giao hàng hiện đang tạm ngừng phục vụ.');

        $baseFee = (int) $zone->fee;
        $surcharge = $applySurcharge ? (int) $zone->surcharge_amount : 0;
        $threshold = (int) $zone->free_shipping_threshold;
        $freeApplied = $threshold > 0 && $orderSubtotal >= $threshold;
        $totalFee = $freeApplied ? 0 : ($baseFee + $surcharge);

        return [
            'zone_id' => (int) $zone->id,
            'zone_name' => (string) $zone->name,
            'base_fee' => $baseFee,
            'surcharge' => $surcharge,
            'surcharge_label' => (string) ($zone->surcharge_label ?? ''),
            'free_shipping_threshold' => $threshold,
            'free_applied' => $freeApplied,
            'total_fee' => $totalFee,
        ];
    }

    /**
     * C08.02 — Kiểm tra địa chỉ, SĐT và phạm vi khu vực giao hàng.
     *
     * @param  array<string, mixed>  $input
     * @return array{serviceable: bool, reason: ?string, zone: ?object, fee_breakdown: ?array<string, mixed>, normalized_phone: string}
     */
    public function verifyAddress(array $input): array
    {
        $zoneId = (int) ($input['delivery_zone_id'] ?? 0);
        $phone = trim((string) ($input['phone'] ?? ''));
        $address = trim((string) ($input['address'] ?? ''));
        $distanceKm = isset($input['distance_km']) && $input['distance_km'] !== '' ? trim((string) $input['distance_km']) : null;
        $orderSubtotal = max(0, (int) ($input['order_subtotal'] ?? 0));
        $applySurcharge = (bool) ($input['apply_surcharge'] ?? false);

        $digitsOnly = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digitsOnly === '' || strlen($digitsOnly) < 8 || strlen($digitsOnly) > 15 || ! preg_match('/^\+?[0-9 .\-]{8,20}$/', $phone)) {
            return [
                'serviceable' => false,
                'reason' => 'Số điện thoại người nhận không hợp lệ (cần 8–15 chữ số).',
                'zone' => null,
                'fee_breakdown' => null,
                'normalized_phone' => $phone,
            ];
        }

        if (mb_strlen($address) < 5) {
            return [
                'serviceable' => false,
                'reason' => 'Địa chỉ giao hàng quá ngắn, vui lòng nhập chi tiết hơn.',
                'zone' => null,
                'fee_breakdown' => null,
                'normalized_phone' => $phone,
            ];
        }

        $zoneRow = DB::table('delivery_zones')->find($zoneId);
        if (! $zoneRow) {
            return [
                'serviceable' => false,
                'reason' => 'Khu vực giao hàng không tồn tại.',
                'zone' => null,
                'fee_breakdown' => null,
                'normalized_phone' => $phone,
            ];
        }

        $rules = $this->loadRulesMap([$zoneId])[$zoneId] ?? [];
        $zone = $this->hydrateZone($zoneRow, $rules);

        if (! (bool) $zone->active) {
            return [
                'serviceable' => false,
                'reason' => 'Khu vực "'.$zone->name.'" hiện đang tạm ngừng giao hàng.',
                'zone' => $zone,
                'fee_breakdown' => null,
                'normalized_phone' => $phone,
            ];
        }

        if ($distanceKm !== null && $zone->max_distance_km !== null && is_numeric($distanceKm) && is_numeric($zone->max_distance_km)) {
            if (bccomp($distanceKm, (string) $zone->max_distance_km, 2) > 0) {
                return [
                    'serviceable' => false,
                    'reason' => 'Khoảng cách '.$distanceKm.' km vượt giới hạn '.$zone->max_distance_km.' km của vùng "'.$zone->name.'".',
                    'zone' => $zone,
                    'fee_breakdown' => null,
                    'normalized_phone' => $phone,
                ];
            }
        }

        $feeBreakdown = $this->calculateFee($zoneId, $orderSubtotal, $applySurcharge);

        return [
            'serviceable' => true,
            'reason' => null,
            'zone' => $zone,
            'fee_breakdown' => $feeBreakdown,
            'normalized_phone' => $phone,
        ];
    }

    /**
     * @param  list<int>  $zoneIds
     * @return array<int, array<string, mixed>>
     */
    private function loadRulesMap(array $zoneIds): array
    {
        if ($zoneIds === []) {
            return [];
        }

        $keys = array_map(fn (int $id): string => self::RULE_PREFIX.$id, $zoneIds);
        $rows = DB::table('settings')->whereIn('key', $keys)->pluck('value', 'key');
        $map = [];
        foreach ($zoneIds as $id) {
            $raw = $rows[self::RULE_PREFIX.$id] ?? null;
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $map[$id] = is_array($decoded) ? $decoded : [];
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function persistRules(int $zoneId, array $rules): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => self::RULE_PREFIX.$zoneId],
            [
                'value' => json_encode($rules, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function hydrateZone(object $zone, array $rules): object
    {
        return (object) [
            'id' => (int) $zone->id,
            'name' => (string) $zone->name,
            'description' => (string) ($zone->description ?? ''),
            'fee' => (int) $zone->fee,
            'active' => (bool) $zone->active,
            'max_distance_km' => $rules['max_distance_km'] ?? null,
            'boundary_notes' => (string) ($rules['boundary_notes'] ?? ''),
            'surcharge_amount' => (int) ($rules['surcharge_amount'] ?? 0),
            'surcharge_label' => (string) ($rules['surcharge_label'] ?? ''),
            'free_shipping_threshold' => (int) ($rules['free_shipping_threshold'] ?? 0),
            'created_at' => $zone->created_at ?? null,
            'updated_at' => $zone->updated_at ?? null,
        ];
    }
}
