<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * E01.20 — Phát hiện hồ sơ trùng, xem trước và hợp nhất vào hồ sơ chính.
 *
 * BR-04: không xóa hồ sơ phụ; hồ sơ phụ được đánh dấu `merged_into_id` và giữ nguyên mã. Mọi đơn, điểm, địa chỉ,
 * đặt bàn, đánh giá, ghi chú… được chuyển sang hồ sơ chính trong MỘT transaction có khóa chống trùng lặp (BR-06).
 */
final class CustomerMergeService
{
    /**
     * Bảng chỉ cần đổi customer_id (không có ràng buộc duy nhất theo khách).
     *
     * @var array<string, string>
     */
    private const SIMPLE_TABLES = [
        'orders' => 'customer_id',
        'loyalty_transactions' => 'customer_id',
        'customer_addresses' => 'customer_id',
        'reservations' => 'customer_id',
        'reviews' => 'customer_id',
        'voucher_redemptions' => 'customer_id',
        'crm_interactions' => 'customer_id',
        'carts' => 'customer_id',
        'support_tickets' => 'customer_id',
        'privacy_requests' => 'customer_id',
        'business_debts' => 'customer_id',
        'marketing_vouchers' => 'assigned_customer_id',
    ];

    /**
     * Bảng có khóa duy nhất (customer_id + cột khác): chỉ chuyển dòng chưa có ở hồ sơ chính, dòng trùng giữ lại ở hồ sơ phụ.
     *
     * @var array<string, string>
     */
    private const PAIRED_TABLES = [
        'customer_favorites' => 'product_id',
        'crm_segment_members' => 'segment_id',
        'marketing_campaign_recipients' => 'campaign_id',
    ];

    /** Bảng xử lý riêng, không chuyển tự động. */
    private const SPECIAL_TABLES = ['customer_loyalty', 'customers'];

    public const TABLE_LABELS = [
        'orders' => 'Đơn hàng',
        'loyalty_transactions' => 'Giao dịch điểm',
        'customer_addresses' => 'Địa chỉ giao hàng',
        'reservations' => 'Đặt bàn',
        'reviews' => 'Đánh giá',
        'voucher_redemptions' => 'Lượt dùng voucher',
        'crm_interactions' => 'Ghi chú / tương tác',
        'carts' => 'Giỏ hàng',
        'support_tickets' => 'Yêu cầu hỗ trợ',
        'privacy_requests' => 'Yêu cầu quyền riêng tư',
        'business_debts' => 'Công nợ',
        'marketing_vouchers' => 'Voucher được gán',
        'customer_favorites' => 'Món yêu thích đã lưu',
        'crm_segment_members' => 'Nhóm khách',
        'marketing_campaign_recipients' => 'Người nhận chiến dịch',
    ];

    public function __construct(private readonly CustomerDirectoryService $directory) {}

    /**
     * Nhóm hồ sơ có cùng số điện thoại (đã chuẩn hóa) hoặc cùng tên + ngày sinh.
     *
     * @return list<array{reason: string, customers: list<object>}>
     */
    public function duplicates(): array
    {
        $customers = DB::table('customers')->whereNull('merged_into_id')->orderBy('id')->get();
        $groups = [];
        foreach ($customers as $customer) {
            $phone = CustomerContact::normalizePhone($customer->phone);
            if ($phone !== null) {
                $groups['phone:'.$phone][] = $customer;
            }
            if (! empty($customer->birthday)) {
                $groups['namebirth:'.mb_strtolower(trim((string) $customer->name)).'|'.$customer->birthday][] = $customer;
            }
        }
        $result = [];
        $seen = [];
        foreach ($groups as $key => $members) {
            if (count($members) < 2) {
                continue;
            }
            $signature = implode(',', array_map(fn (object $c): int => (int) $c->id, $members));
            if (isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $result[] = [
                'reason' => str_starts_with($key, 'phone:') ? 'Trùng số điện thoại' : 'Trùng họ tên và ngày sinh',
                'customers' => $members,
            ];
        }

        return $result;
    }

    /**
     * Xem trước: những gì sẽ được chuyển từ hồ sơ phụ sang hồ sơ chính.
     *
     * @return array<string, mixed>
     */
    public function preview(int $primaryId, int $secondaryId): array
    {
        [$primary, $secondary] = $this->pair($primaryId, $secondaryId);
        $counts = [];
        foreach ($this->movableTables() as $table => $column) {
            $count = DB::table($table)->where($column, $secondaryId)->count();
            if ($count > 0) {
                $counts[$table] = ['label' => self::TABLE_LABELS[$table] ?? $table, 'count' => $count];
            }
        }
        $primaryLoyalty = DB::table('customer_loyalty')->where('customer_id', $primaryId)->first();
        $secondaryLoyalty = DB::table('customer_loyalty')->where('customer_id', $secondaryId)->first();

        return [
            'primary' => $primary,
            'secondary' => $secondary,
            'moves' => $counts,
            'points' => [
                'primary' => (int) ($primaryLoyalty->points ?? 0),
                'secondary' => (int) ($secondaryLoyalty->points ?? 0),
                'after' => (int) ($primaryLoyalty->points ?? 0) + (int) ($secondaryLoyalty->points ?? 0),
                'lifetime_after' => (int) ($primaryLoyalty->lifetime_points ?? 0) + (int) ($secondaryLoyalty->lifetime_points ?? 0),
            ],
            'fills' => array_keys($this->fills($primary, $secondary)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function merge(int $primaryId, int $secondaryId, string $reason, string $requestKey): array
    {
        $payload = ['primary_id' => $primaryId, 'secondary_id' => $secondaryId, 'reason' => $reason];

        return IdempotencyService::run('e01.customer.merge', $requestKey, $payload, function () use ($primaryId, $secondaryId, $reason): array {
            $primary = DB::table('customers')->where('id', $primaryId)->lockForUpdate()->first();
            $secondary = DB::table('customers')->where('id', $secondaryId)->lockForUpdate()->first();
            $this->assertMergeable($primary, $secondary, $primaryId, $secondaryId);

            $moved = [];
            foreach (self::SIMPLE_TABLES as $table => $column) {
                if ($this->hasColumn($table, $column)) {
                    $moved[$table] = DB::table($table)->where($column, $secondaryId)->update([$column => $primaryId]);
                }
            }
            foreach (self::PAIRED_TABLES as $table => $pairColumn) {
                if (! $this->hasColumn($table, 'customer_id')) {
                    continue;
                }
                $taken = DB::table($table)->where('customer_id', $primaryId)->pluck($pairColumn)->all();
                $moved[$table] = DB::table($table)->where('customer_id', $secondaryId)
                    ->when($taken !== [], fn ($q) => $q->whereNotIn($pairColumn, $taken))
                    ->update(['customer_id' => $primaryId]);
            }
            $skipped = [];
            foreach ($this->extraTables() as $table) {
                try {
                    $moved[$table] = DB::transaction(fn (): int => DB::table($table)->where('customer_id', $secondaryId)->update(['customer_id' => $primaryId]));
                } catch (Throwable) {
                    $skipped[] = $table;
                }
            }

            $points = $this->mergeLoyalty($primaryId, $secondaryId);
            $fills = $this->fills($primary, $secondary);
            if ($fills !== []) {
                DB::table('customers')->where('id', $primaryId)->update($fills + ['updated_at' => now()]);
            }
            DB::table('customers')->where('id', $secondaryId)->update([
                'merged_into_id' => $primaryId,
                // Hồ sơ phụ không còn là kênh liên lạc; đồng ý quảng cáo chỉ giữ theo hồ sơ chính (E01.21).
                'marketing_email' => false,
                'marketing_sms' => false,
                'updated_at' => now(),
            ]);

            $moved = array_filter($moved);
            $details = [
                'primary_id' => $primaryId, 'primary_code' => $primary->code,
                'secondary_id' => $secondaryId, 'secondary_code' => $secondary->code,
                'moved' => $moved, 'skipped_tables' => $skipped, 'points' => $points, 'filled_fields' => array_keys($fills),
            ];
            AuditService::record('e01.customer.merged', 'customer', $primaryId, $details, null, null, $reason);
            AuditService::record('e01.customer.merged_into', 'customer', $secondaryId, $details, ['merged_into_id' => null], ['merged_into_id' => $primaryId], $reason);

            return ['resource_type' => 'customer', 'resource_id' => $primaryId, 'moved' => $moved, 'points' => $points, 'skipped_tables' => $skipped];
        });
    }

    /**
     * Cộng số dư điểm của hồ sơ phụ vào hồ sơ chính. Sổ cái `loyalty_transactions` đã được chuyển nguyên vẹn,
     * nên tổng giao dịch của hồ sơ chính khớp số dư mới. Hạng giữ theo hồ sơ có điểm tích lũy cao hơn (E02 tính lại nếu cần).
     *
     * @return array{points: int, lifetime_points: int, tier: ?string}
     */
    private function mergeLoyalty(int $primaryId, int $secondaryId): array
    {
        $primary = DB::table('customer_loyalty')->where('customer_id', $primaryId)->lockForUpdate()->first();
        $secondary = DB::table('customer_loyalty')->where('customer_id', $secondaryId)->lockForUpdate()->first();
        if (! $secondary) {
            return ['points' => (int) ($primary->points ?? 0), 'lifetime_points' => (int) ($primary->lifetime_points ?? 0), 'tier' => $primary->tier ?? null];
        }
        $points = (int) ($primary->points ?? 0) + (int) $secondary->points;
        $lifetime = (int) ($primary->lifetime_points ?? 0) + (int) $secondary->lifetime_points;
        $tier = $primary && (int) $primary->lifetime_points >= (int) $secondary->lifetime_points ? $primary->tier : $secondary->tier;
        if ($primary) {
            DB::table('customer_loyalty')->where('customer_id', $primaryId)->update([
                'points' => $points, 'lifetime_points' => $lifetime, 'tier' => $tier, 'updated_at' => now(),
            ]);
        } else {
            DB::table('customer_loyalty')->insert([
                'customer_id' => $primaryId, 'points' => $points, 'lifetime_points' => $lifetime, 'tier' => $tier,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('customer_loyalty')->where('customer_id', $secondaryId)->update(['points' => 0, 'lifetime_points' => 0, 'updated_at' => now()]);

        return ['points' => $points, 'lifetime_points' => $lifetime, 'tier' => $tier];
    }

    /**
     * Trường trống ở hồ sơ chính được bổ sung từ hồ sơ phụ; nhãn được gộp.
     *
     * @return array<string, mixed>
     */
    private function fills(object $primary, object $secondary): array
    {
        $fills = [];
        foreach (['phone', 'birthday'] as $field) {
            if (empty($primary->$field) && ! empty($secondary->$field)) {
                $fills[$field] = $secondary->$field;
            }
        }
        $tags = array_values(array_unique(array_merge($this->directory->decodeTags($primary->tags), $this->directory->decodeTags($secondary->tags))));
        if (count($tags) !== count($this->directory->decodeTags($primary->tags))) {
            $fills['tags'] = json_encode(array_slice($tags, 0, CustomerProfileService::MAX_TAGS), JSON_UNESCAPED_UNICODE);
        }

        return $fills;
    }

    /**
     * @return array{0: object, 1: object}
     */
    private function pair(int $primaryId, int $secondaryId): array
    {
        $primary = DB::table('customers')->find($primaryId);
        $secondary = DB::table('customers')->find($secondaryId);
        $this->assertMergeable($primary, $secondary, $primaryId, $secondaryId);

        return [$primary, $secondary];
    }

    private function assertMergeable(?object $primary, ?object $secondary, int $primaryId, int $secondaryId): void
    {
        abort_if($primaryId === $secondaryId, 422, 'Hồ sơ chính và hồ sơ phụ phải khác nhau.');
        abort_unless($primary && $secondary, 404, 'Không tìm thấy hồ sơ khách hàng cần hợp nhất.');
        abort_if($primary->merged_into_id !== null, 409, 'Hồ sơ chính đã được hợp nhất vào hồ sơ khác.');
        abort_if($secondary->merged_into_id !== null, 409, 'Hồ sơ phụ đã được hợp nhất trước đó.');
    }

    /**
     * @return array<string, string>
     */
    private function movableTables(): array
    {
        $tables = [];
        foreach (self::SIMPLE_TABLES as $table => $column) {
            if ($this->hasColumn($table, $column)) {
                $tables[$table] = $column;
            }
        }
        foreach (array_keys(self::PAIRED_TABLES) as $table) {
            if ($this->hasColumn($table, 'customer_id')) {
                $tables[$table] = 'customer_id';
            }
        }
        foreach ($this->extraTables() as $table) {
            $tables[$table] = 'customer_id';
        }

        return $tables;
    }

    /**
     * Bảng mới (do module khác thêm sau) có cột customer_id cũng được chuyển, để không mất giao dịch.
     *
     * @return list<string>
     */
    private function extraTables(): array
    {
        $known = array_merge(array_keys(self::SIMPLE_TABLES), array_keys(self::PAIRED_TABLES), self::SPECIAL_TABLES);
        $extra = [];
        $currentSchema = DB::connection()->getDatabaseName();
        foreach (Schema::getTables() as $table) {
            $schema = $table['schema'] ?? null;
            if ($schema !== null && $schema !== 'main' && $schema !== $currentSchema) {
                continue;
            }
            $name = (string) $table['name'];
            if (! in_array($name, $known, true) && Schema::hasColumn($name, 'customer_id')) {
                $extra[] = $name;
            }
        }

        return $extra;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }
}
