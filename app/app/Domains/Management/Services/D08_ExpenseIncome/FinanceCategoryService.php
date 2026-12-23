<?php

namespace App\Domains\Management\Services\D08_ExpenseIncome;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quản lý danh mục khoản thu & khoản chi (D08.01..D08.02).
 * Phân tách rõ bản chất tài chính: doanh thu/chi phí hoạt động vs góp/rút vốn vs nhập kho/tài sản.
 */
final class FinanceCategoryService
{
    public const DIRECTIONS = [
        'in' => 'Khoản thu',
        'out' => 'Khoản chi',
    ];

    /**
     * Bản chất tài chính cho danh mục thu (D08.01).
     * Doanh thu bán hàng POS không được phép tạo danh mục thu tay.
     *
     * @var array<string, string>
     */
    public const IN_NATURES = [
        'other_income' => 'Thu nhập khác (tính vào lãi lỗ)',
        'capital_in' => 'Góp vốn chủ sở hữu (Chỉ tăng quỹ, không tính doanh thu)',
    ];

    /**
     * Bản chất tài chính cho danh mục chi (D08.02).
     *
     * @var array<string, string>
     */
    public const OUT_NATURES = [
        'payroll' => 'Chi phí nhân sự / Tiền lương',
        'rent' => 'Chi phí mặt bằng',
        'utilities' => 'Chi phí điện, nước, internet',
        'marketing' => 'Chi phí Marketing / Quảng cáo',
        'maintenance' => 'Chi phí bảo trì / Sửa chữa thiết bị',
        'shipping_ops' => 'Chi phí vận chuyển vận hành / Giao khách',
        'other_expense' => 'Chi phí phát sinh khác',
        'cogs_material' => 'Chi phí nguyên liệu tiêu hao (Tham chiếu kho)',
        'inventory_purchase' => 'Chi nhập hàng, trả nhà cung cấp (tăng hàng tồn kho, không tính vào chi phí)',
        'asset' => 'Mua sắm tài sản cố định (Không tính thẳng vào chi phí kỳ)',
        'debt_payment' => 'Thanh toán công nợ (Không tính chi phí lần 2)',
        'capital_out' => 'Rút vốn chủ sở hữu (Chỉ giảm quỹ, không tính chi phí)',
    ];

    /**
     * Các mã / bản chất doanh thu bán hàng bị cấm nhập tay để tránh cộng trùng nguồn POS (D08.05).
     *
     * @var list<string>
     */
    public const RESERVED_SALES_CODES = [
        'sales',
        'sales_revenue',
        'pos_sales',
        'revenue_sales',
        'doanh_thu_ban_hang',
    ];

    /**
     * Ánh xạ mã danh mục kế thừa từ Support/Finance.php và các module khác.
     *
     * @var array<string, string>
     */
    public const LEGACY_CODE_TO_NATURE = [
        'other_income' => 'other_income',
        'capital_in' => 'capital_in',
        'capital_out' => 'capital_out',
        'salary' => 'payroll',
        'payroll' => 'payroll',
        'rent' => 'rent',
        'utilities' => 'utilities',
        'marketing' => 'marketing',
        'maintenance' => 'maintenance',
        'shipping_ops' => 'shipping_ops',
        'other_expense' => 'other_expense',
        'cogs_material' => 'cogs_material',
        'supplier_debt' => 'inventory_purchase',
        'inventory_purchase' => 'inventory_purchase',
        'asset' => 'asset',
        'other_debt' => 'debt_payment',
        'debt_payment' => 'debt_payment',
    ];

    /**
     * Danh mục chuẩn hỗ trợ khởi tạo nhanh khi quán mới vận hành.
     *
     * @var list<array{code: string, name: string, direction: string, nature: string}>
     */
    public const DEFAULT_CATEGORIES = [
        ['code' => 'OTHER_INCOME', 'name' => 'Thu nhập khác', 'direction' => 'in', 'nature' => 'other_income'],
        ['code' => 'CAPITAL_IN', 'name' => 'Chủ quán góp vốn', 'direction' => 'in', 'nature' => 'capital_in'],
        ['code' => 'SALARY', 'name' => 'Chi lương & phụ cấp nhân viên', 'direction' => 'out', 'nature' => 'payroll'],
        ['code' => 'RENT', 'name' => 'Chi phí thuê mặt bằng', 'direction' => 'out', 'nature' => 'rent'],
        ['code' => 'UTILITIES', 'name' => 'Chi phí điện, nước, internet', 'direction' => 'out', 'nature' => 'utilities'],
        ['code' => 'MARKETING', 'name' => 'Chi phí Marketing & Quảng cáo', 'direction' => 'out', 'nature' => 'marketing'],
        ['code' => 'MAINTENANCE', 'name' => 'Chi phí bảo trì & sửa chữa', 'direction' => 'out', 'nature' => 'maintenance'],
        ['code' => 'SHIPPING_OPS', 'name' => 'Chi phí vận chuyển', 'direction' => 'out', 'nature' => 'shipping_ops'],
        ['code' => 'INVENTORY_PURCHASE', 'name' => 'Chi nhập hàng / Trả NCC', 'direction' => 'out', 'nature' => 'inventory_purchase'],
        ['code' => 'ASSET_PURCHASE', 'name' => 'Mua sắm tài sản & thiết bị', 'direction' => 'out', 'nature' => 'asset'],
        ['code' => 'OTHER_EXPENSE', 'name' => 'Chi phí phát sinh khác', 'direction' => 'out', 'nature' => 'other_expense'],
        ['code' => 'CAPITAL_OUT', 'name' => 'Chủ quán rút vốn', 'direction' => 'out', 'nature' => 'capital_out'],
    ];

    /**
     * @return array<string, string>
     */
    public function natureLabels(?string $direction = null): array
    {
        if ($direction === 'in') {
            return self::IN_NATURES;
        }
        if ($direction === 'out') {
            return self::OUT_NATURES;
        }

        return self::IN_NATURES + self::OUT_NATURES;
    }

    public function isNatureValidForDirection(string $direction, string $nature): bool
    {
        return match ($direction) {
            'in' => array_key_exists($nature, self::IN_NATURES),
            'out' => array_key_exists($nature, self::OUT_NATURES),
            default => false,
        };
    }

    public function isReservedSalesCategory(string $code, ?string $nature = null): bool
    {
        $cleanCode = strtolower(trim($code));
        $cleanNature = $nature !== null ? strtolower(trim($nature)) : null;

        if (in_array($cleanCode, self::RESERVED_SALES_CODES, true)) {
            return true;
        }

        return $cleanNature !== null && in_array($cleanNature, self::RESERVED_SALES_CODES, true);
    }

    public function resolveNature(string $categoryCode, ?string $direction = null): string
    {
        $row = DB::table('finance_categories')
            ->whereRaw('LOWER(code) = ?', [strtolower(trim($categoryCode))])
            ->first(['nature', 'direction']);

        if ($row && ! empty($row->nature)) {
            return (string) $row->nature;
        }

        $lower = strtolower(trim($categoryCode));
        if (isset(self::LEGACY_CODE_TO_NATURE[$lower])) {
            return self::LEGACY_CODE_TO_NATURE[$lower];
        }

        return $direction === 'in' ? 'other_income' : 'other_expense';
    }

    public function isOperatingExpenseNature(string $nature): bool
    {
        return in_array($nature, [
            'payroll',
            'rent',
            'utilities',
            'marketing',
            'maintenance',
            'shipping_ops',
            'other_expense',
        ], true);
    }

    public function isCapitalNature(string $nature): bool
    {
        return in_array($nature, ['capital_in', 'capital_out'], true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     categories: Collection<int, object>,
     *     stats: array{total: int, in: int, out: int, active: int},
     *     filters: array{q: string, direction: string, status: string}
     * }
     */
    public function list(array $filters = []): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $direction = (string) ($filters['direction'] ?? '');
        $status = (string) ($filters['status'] ?? '');

        $voucherCounts = DB::table('finance_vouchers')
            ->selectRaw('category_code, COUNT(*) as total')
            ->groupBy('category_code')
            ->pluck('total', 'category_code');

        $all = DB::table('finance_categories')
            ->orderBy('direction')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(function (object $row) use ($voucherCounts): object {
                $row->active = (bool) $row->active;
                $row->direction_label = self::DIRECTIONS[$row->direction] ?? $row->direction;
                $row->nature_label = $this->natureLabels()[$row->nature] ?? $row->nature;
                $row->voucher_count = (int) ($voucherCounts[$row->code] ?? 0);

                return $row;
            });

        $stats = [
            'total' => $all->count(),
            'in' => $all->where('direction', 'in')->count(),
            'out' => $all->where('direction', 'out')->count(),
            'active' => $all->where('active', true)->count(),
        ];

        $filtered = $all->filter(function (object $cat) use ($q, $direction, $status): bool {
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $haystack = mb_strtolower($cat->code.' '.$cat->name.' '.($cat->nature_label ?? ''));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }
            if ($direction !== '' && $cat->direction !== $direction) {
                return false;
            }
            if ($status === 'active' && ! $cat->active) {
                return false;
            }
            if ($status === 'inactive' && $cat->active) {
                return false;
            }

            return true;
        })->values();

        return [
            'categories' => $filtered,
            'stats' => $stats,
            'filters' => [
                'q' => $q,
                'direction' => $direction,
                'status' => $status,
            ],
        ];
    }

    public function findOrFail(int $id): object
    {
        $row = DB::table('finance_categories')->where('id', $id)->first();
        abort_unless($row !== null, 404, 'Không tìm thấy danh mục thu chi.');

        $row->active = (bool) $row->active;
        $row->direction_label = self::DIRECTIONS[$row->direction] ?? $row->direction;
        $row->nature_label = $this->natureLabels()[$row->nature] ?? $row->nature;

        return $row;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $actorId, ?string $idempotencyKey = null): object
    {
        $code = strtoupper(trim((string) $data['code']));
        $name = trim((string) $data['name']);
        $direction = (string) $data['direction'];
        $nature = (string) $data['nature'];
        $active = array_key_exists('active', $data) ? (bool) $data['active'] : true;

        abort_if(
            $this->isReservedSalesCategory($code, $nature),
            422,
            'Doanh thu bán hàng được tổng hợp tự động từ POS, không được tạo danh mục thu tay để tránh cộng trùng.'
        );
        abort_unless(
            $this->isNatureValidForDirection($direction, $nature),
            422,
            'Bản chất tài chính không khớp với loại danh mục thu/chi đã chọn.'
        );

        $payload = [
            'code' => $code,
            'name' => $name,
            'direction' => $direction,
            'nature' => $nature,
            'active' => $active,
        ];

        $execute = function () use ($payload, $actorId): array {
            abort_if(
                DB::table('finance_categories')->whereRaw('LOWER(code) = ?', [strtolower($payload['code'])])->exists(),
                422,
                'Mã danh mục thu chi đã tồn tại.'
            );

            $id = (int) DB::table('finance_categories')->insertGetId([
                'code' => $payload['code'],
                'name' => $payload['name'],
                'direction' => $payload['direction'],
                'nature' => $payload['nature'],
                'active' => $payload['active'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.category_created',
                subjectType: 'finance_category',
                subjectId: $id,
                details: $payload,
                after: ['id' => $id] + $payload,
                branchId: RbacService::defaultBranchId(),
                actorId: $actorId,
            );

            return [
                'resource_type' => 'finance_category',
                'resource_id' => $id,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd08.category.create',
                key: $idempotencyKey,
                payload: $payload,
                callback: $execute,
                actorId: $actorId,
            );

            return $this->findOrFail((int) $res['resource_id']);
        }

        $res = DB::transaction($execute, 3);

        return $this->findOrFail((int) $res['resource_id']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, int $actorId): object
    {
        return DB::transaction(function () use ($id, $data, $actorId): object {
            $existing = DB::table('finance_categories')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy danh mục thu chi.');

            $name = trim((string) $data['name']);
            $direction = array_key_exists('direction', $data) ? (string) $data['direction'] : (string) $existing->direction;
            $nature = array_key_exists('nature', $data) ? (string) $data['nature'] : (string) $existing->nature;
            $active = array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $existing->active;

            abort_if(
                $this->isReservedSalesCategory((string) $existing->code, $nature),
                422,
                'Không thể chuyển bản chất danh mục sang doanh thu bán hàng POS.'
            );
            abort_unless(
                $this->isNatureValidForDirection($direction, $nature),
                422,
                'Bản chất tài chính không khớp với loại danh mục thu/chi.'
            );

            $usedInVouchers = DB::table('finance_vouchers')->where('category_code', $existing->code)->exists();
            if ($usedInVouchers && ($direction !== (string) $existing->direction || $nature !== (string) $existing->nature)) {
                abort(409, 'Danh mục đã phát sinh phiếu thu chi, không thể thay đổi hướng hoặc bản chất tài chính.');
            }

            $after = [
                'name' => $name,
                'direction' => $direction,
                'nature' => $nature,
                'active' => $active ? 1 : 0,
            ];

            $beforeScalar = [
                'name' => (string) $existing->name,
                'direction' => (string) $existing->direction,
                'nature' => (string) $existing->nature,
                'active' => (bool) $existing->active ? 1 : 0,
            ];

            DB::table('finance_categories')->where('id', $id)->update([
                'name' => $name,
                'direction' => $direction,
                'nature' => $nature,
                'active' => $active,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.category_updated',
                subjectType: 'finance_category',
                subjectId: $id,
                details: ['changes' => AuditService::diff($beforeScalar, $after)],
                before: $beforeScalar,
                after: $after,
                branchId: RbacService::defaultBranchId(),
                actorId: $actorId,
            );

            return $this->findOrFail($id);
        }, 3);
    }

    public function toggleActive(int $id, int $actorId, ?bool $active = null): object
    {
        return DB::transaction(function () use ($id, $actorId, $active): object {
            $existing = DB::table('finance_categories')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy danh mục thu chi.');

            $nextActive = $active ?? ! (bool) $existing->active;
            DB::table('finance_categories')->where('id', $id)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.category_toggled',
                subjectType: 'finance_category',
                subjectId: $id,
                details: ['code' => $existing->code, 'from' => (bool) $existing->active, 'to' => $nextActive],
                branchId: RbacService::defaultBranchId(),
                actorId: $actorId,
            );

            return $this->findOrFail($id);
        }, 3);
    }

    public function seedDefaults(int $actorId): int
    {
        return DB::transaction(function () use ($actorId): int {
            $created = 0;
            foreach (self::DEFAULT_CATEGORIES as $item) {
                $exists = DB::table('finance_categories')->where('code', $item['code'])->exists();
                if ($exists) {
                    continue;
                }
                DB::table('finance_categories')->insert([
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'direction' => $item['direction'],
                    'nature' => $item['nature'],
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }

            if ($created > 0) {
                AuditService::record(
                    action: 'd08.categories_seeded',
                    subjectType: 'finance_category',
                    subjectId: 0,
                    details: ['created_count' => $created],
                    branchId: RbacService::defaultBranchId(),
                    actorId: $actorId,
                );
            }

            return $created;
        }, 3);
    }
}
