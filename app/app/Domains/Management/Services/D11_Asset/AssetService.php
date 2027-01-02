<?php

namespace App\Domains\Management\Services\D11_Asset;

use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sổ tài sản & thiết bị trên bảng `business_assets` (D11.01, D11.02, D11.06, D11.08, D11.09, D11.11).
 *
 * - Dùng chung bảng với BusinessManagementController::asset (code cũ), không lập sổ song song.
 * - Nguyên giá / giá trị còn lại chỉ Chủ quán và Kế toán được xem và nhập (quy tắc cuối của chủ dự án).
 * - Không xóa tài sản (BR-04): đổi trạng thái có lý do + audit; thanh lý qua DisposalService.
 * - Thanh toán mua tài sản ghi đúng 1 phiếu chi `asset` qua PaymentService::postFinanceVoucher (source_key duy nhất).
 */
final class AssetService
{
    /**
     * Danh mục tài sản (D11.01) và nhóm phân loại: máy móc, nội thất, thiết bị.
     *
     * @var array<string, array{label: string, group: string}>
     */
    public const CATEGORIES = [
        'espresso_machine' => ['label' => 'Máy pha cà phê', 'group' => 'machine'],
        'grinder' => ['label' => 'Máy xay cà phê', 'group' => 'machine'],
        'refrigerator' => ['label' => 'Tủ lạnh / tủ mát', 'group' => 'machine'],
        'ice_maker' => ['label' => 'Máy làm đá', 'group' => 'machine'],
        'machine_other' => ['label' => 'Máy móc khác', 'group' => 'machine'],
        'furniture' => ['label' => 'Bàn ghế / nội thất', 'group' => 'furniture'],
        'tools' => ['label' => 'Dụng cụ quầy bar', 'group' => 'equipment'],
        'pos_device' => ['label' => 'Thiết bị POS (máy bán hàng, máy in, két)', 'group' => 'equipment'],
        'equipment_other' => ['label' => 'Thiết bị khác', 'group' => 'equipment'],
    ];

    public const GROUPS = [
        'machine' => 'Máy móc',
        'furniture' => 'Nội thất',
        'equipment' => 'Thiết bị',
        'other' => 'Khác (danh mục cũ)',
    ];

    public const STATUSES = [
        'in_use' => 'Đang dùng',
        'maintenance' => 'Đang bảo trì / sửa',
        'broken' => 'Hỏng',
        'stored' => 'Lưu kho',
        'disposed' => 'Đã thanh lý',
    ];

    /**
     * Trạng thái được đổi tay (D11.11). `disposed` chỉ qua nghiệp vụ thanh lý (D11.17).
     */
    public const MANUAL_STATUSES = ['in_use', 'maintenance', 'broken', 'stored'];

    /**
     * Cách ghi nhận tiền mua tài sản (D11.08). `none`: chưa trả hoặc đã có phiếu chi ở Thu chi (D08) — không ghi lần hai.
     */
    public const PAYMENT_OPTIONS = [
        'none' => 'Không ghi phiếu chi (chưa trả / đã ghi ở Thu chi D08)',
        'cash' => 'Đã trả bằng tiền mặt',
        'bank' => 'Đã trả bằng chuyển khoản',
    ];

    public const DOC_KINDS = [
        'invoice' => 'Hóa đơn / chứng từ mua',
        'warranty' => 'Phiếu bảo hành',
        'other' => 'Tài liệu khác',
    ];

    public const PURCHASE_CATEGORY = 'asset';

    public static function canAccess(?object $user = null): bool
    {
        return RbacService::allowed('assets.manage', $user) || RbacService::allowed('finance.manage', $user);
    }

    /**
     * Chỉ Chủ quán và Kế toán được xem nguyên giá, chi phí, khấu hao và thực hiện nghiệp vụ tiền.
     */
    public static function canSeeCost(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['accountant'], $user);
    }

    public static function displayCode(int $id): string
    {
        return 'TS-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public static function purchaseSourceKey(int $assetId): string
    {
        return 'd11:asset_purchase:'.$assetId;
    }

    public static function categoryLabel(string $category): string
    {
        return self::CATEGORIES[$category]['label'] ?? $category;
    }

    public static function groupOf(string $category): string
    {
        return self::CATEGORIES[$category]['group'] ?? 'other';
    }

    /**
     * Số ngày báo trước khi hết bảo hành (D11.10).
     */
    public const WARRANTY_NOTICE_DAYS = 30;

    /**
     * Thông tin nhận diện, vị trí và bảo hành: cột => số ký tự tối đa (0 = ngày).
     */
    private const DETAIL_COLUMNS = [
        'model' => 80,
        'serial_number' => 80,
        'location' => 120,
        'device_code' => 60,
        'pos_station' => 60,
        'document_ref' => 60,
        'in_service_on' => 0,
        'warranty_until' => 0,
        'warranty_terms' => 255,
    ];

    public function __construct(
        private readonly DepreciationService $depreciation,
    ) {}

    /**
     * Các ô chi tiết có trong dữ liệu gửi lên; ô không gửi thì giữ nguyên giá trị cũ.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int|string|null>
     */
    private static function details(array $data, object $actor): array
    {
        $details = [];
        foreach (self::DETAIL_COLUMNS as $column => $length) {
            if (array_key_exists($column, $data)) {
                $value = trim((string) $data[$column]);
                $details[$column] = $value === '' ? null : ($length > 0 ? mb_substr($value, 0, $length) : $value);
            }
        }
        if (array_key_exists('useful_life_months', $data)) {
            abort_unless(self::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được đặt thời gian khấu hao.');
            $details['useful_life_months'] = $data['useful_life_months'] === null || $data['useful_life_months'] === '' ? null : (int) $data['useful_life_months'];
        }
        if (array_key_exists('related_cost', $data)) {
            abort_unless(self::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được nhập chi phí liên quan.');
            $details['related_cost'] = $data['related_cost'] === null || $data['related_cost'] === '' ? 0 : (int) $data['related_cost'];
        }
        if (array_key_exists('warranty_supplier_id', $data)) {
            $supplierId = $data['warranty_supplier_id'] === null || $data['warranty_supplier_id'] === '' ? null : (int) $data['warranty_supplier_id'];
            if ($supplierId !== null) {
                abort_unless(DB::table('suppliers')->where('id', $supplierId)->exists(), 422, 'Nhà cung cấp bảo hành không tồn tại.');
            }
            $details['warranty_supplier_id'] = $supplierId;
        }
        if (array_key_exists('maintenance_interval_days', $data)) {
            if ($data['maintenance_interval_days'] === null || $data['maintenance_interval_days'] === '') {
                $details['maintenance_interval_days'] = null;
            } else {
                $days = (int) $data['maintenance_interval_days'];
                abort_if($days < 1 || $days > 3650, 422, 'Chu kỳ bảo trì phải từ 1 đến 3.650 ngày.');
                $details['maintenance_interval_days'] = $days;
            }
        }
        if (array_key_exists('specs', $data)) {
            $details['specs'] = self::normalizeSpecs($data['specs']);
        }

        return $details;
    }

    /**
     * Chuẩn hóa thông số kỹ thuật / phụ kiện sang JSON hợp lệ (hỗ trợ cả JSON hoặc danh sách theo dòng).
     */
    private static function normalizeSpecs(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_array($raw)) {
            return $raw === [] ? null : json_encode($raw, JSON_UNESCAPED_UNICODE);
        }
        $text = trim((string) $raw);
        if ($text === '') {
            return null;
        }
        abort_if(mb_strlen($text) > 2000, 422, 'Thông số kỹ thuật tối đa 2.000 ký tự.');

        $decoded = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded === [] ? null : json_encode($decoded, JSON_UNESCAPED_UNICODE);
        }

        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', $text) ?: []),
            fn (string $line): bool => $line !== ''
        ));

        return $lines === [] ? null : json_encode($lines, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{value: array<mixed>|null, lines: list<string>, text: string}
     */
    private static function parseSpecs(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return ['value' => null, 'lines' => [], 'text' => ''];
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            $text = trim((string) $raw);

            return ['value' => null, 'lines' => $text === '' ? [] : [$text], 'text' => $text];
        }
        $lines = [];
        foreach ($decoded as $key => $value) {
            $formatted = is_scalar($value) ? trim((string) $value) : json_encode($value, JSON_UNESCAPED_UNICODE);
            if ($formatted === '' || $formatted === false) {
                continue;
            }
            $lines[] = is_int($key) ? $formatted : $key.': '.$formatted;
        }

        return ['value' => $decoded, 'lines' => $lines, 'text' => implode("\n", $lines)];
    }

    /**
     * D11.10: Tài sản đang dùng có bảo hành hết trong số ngày báo trước, gần hết nhất đứng đầu.
     *
     * @param  Collection<int, object>  $assets
     * @return Collection<int, object>
     */
    public static function endingWarranties(Collection $assets): Collection
    {
        return $assets
            ->filter(fn (object $asset): bool => $asset->status !== 'disposed' && $asset->warranty_days_left !== null
                && $asset->warranty_days_left >= 0 && $asset->warranty_days_left <= self::WARRANTY_NOTICE_DAYS)
            ->sortBy('warranty_days_left')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function list(array $filters, bool $withCost, ?string $today = null): Collection
    {
        $group = (string) ($filters['group'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $category = (string) ($filters['category'] ?? '');
        $q = trim((string) ($filters['q'] ?? ''));

        $rows = DB::table('business_assets')
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($category !== '', fn ($query) => $query->where('category', $category))
            ->when($group !== '', function ($query) use ($group): void {
                $codes = array_keys(array_filter(self::CATEGORIES, fn (array $c): bool => $c['group'] === $group));
                $group === 'other'
                    ? $query->whereNotIn('category', array_keys(self::CATEGORIES))
                    : $query->whereIn('category', $codes);
            })
            ->when($q !== '', function ($query) use ($q): void {
                $query->where(function ($inner) use ($q): void {
                    foreach (['name', 'note', 'model', 'serial_number', 'device_code', 'pos_station', 'document_ref', 'location'] as $column) {
                        $inner->orWhere($column, 'like', '%'.$q.'%');
                    }
                    if (preg_match('/^(?:TS-)?0*(\d+)$/i', $q, $m)) {
                        $inner->orWhere('id', (int) $m[1]);
                    }
                });
            })
            ->orderByRaw("case when status = 'disposed' then 1 else 0 end")
            ->orderBy('name')
            ->get();

        $assetIds = $rows->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $nextMaintenance = $assetIds === []
            ? collect()
            : DB::table('asset_maintenances')
                ->where('status', 'scheduled')
                ->whereIntegerInRaw('business_asset_id', $assetIds)
                ->groupBy('business_asset_id')
                ->selectRaw('business_asset_id, MIN(scheduled_on) as next_on, COUNT(*) as open_count')
                ->get()
                ->keyBy('business_asset_id');

        $supplierIds = $rows->pluck('warranty_supplier_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $suppliersById = $supplierIds === []
            ? collect()
            : DB::table('suppliers')->whereIntegerInRaw('id', $supplierIds)->get(['id', 'code', 'name'])->keyBy('id');

        return $rows->map(function (object $row) use ($withCost, $today, $nextMaintenance, $suppliersById): object {
            $open = $nextMaintenance->get($row->id);
            $row->next_maintenance_on = $open->next_on ?? null;
            $row->open_maintenance_count = (int) ($open->open_count ?? 0);

            return $this->hydrate($row, $withCost, $today, $suppliersById);
        });
    }

    public function find(int $id, bool $withCost, ?string $today = null): object
    {
        $row = DB::table('business_assets')->where('id', $id)->first();
        abort_unless($row !== null, 404, 'Không tìm thấy tài sản.');

        $suppliersById = $row->warranty_supplier_id !== null
            ? DB::table('suppliers')->where('id', (int) $row->warranty_supplier_id)->get(['id', 'code', 'name'])->keyBy('id')
            : collect();

        return $this->hydrate($row, $withCost, $today, $suppliersById);
    }

    /**
     * Tổng hợp theo nhóm / trạng thái và (nếu được xem giá trị) tổng nguyên giá, khấu hao lũy kế, giá trị còn lại.
     *
     * @param  Collection<int, object>  $assets
     * @return array<string, mixed>
     */
    public function summary(Collection $assets, bool $withCost): array
    {
        $active = $assets->where('status', '!=', 'disposed');
        $summary = [
            'total' => $assets->count(),
            'active' => $active->count(),
            'by_status' => [],
            'by_group' => [],
        ];
        foreach (self::STATUSES as $code => $label) {
            $summary['by_status'][$code] = $assets->where('status', $code)->count();
        }
        foreach (self::GROUPS as $code => $label) {
            $summary['by_group'][$code] = $active->where('group', $code)->sum('quantity');
        }
        if ($withCost) {
            $summary['cost_total'] = (int) $active->sum('cost');
            $summary['accumulated_total'] = (int) $active->sum(fn (object $a): int => (int) $a->depreciation['accumulated']);
            $summary['book_value_total'] = (int) $active->sum(fn (object $a): int => (int) $a->depreciation['book_value']);
        }

        return $summary;
    }

    /**
     * D11.02 / D11.08 / D11.09: Thêm tài sản; tùy chọn ghi phiếu chi mua tài sản đúng 1 lần.
     *
     * @param  array<string, mixed>  $data
     * @return array{asset: object, replayed: bool}
     */
    public function create(array $data, object $actor, string $requestKey): array
    {
        $withCost = self::canSeeCost($actor);
        $cost = (int) ($data['cost'] ?? 0);
        $residual = (int) ($data['residual_value'] ?? 0);
        $payment = (string) ($data['payment'] ?? 'none');
        $status = (string) ($data['status'] ?? 'in_use');

        abort_if(! $withCost && ($cost > 0 || $residual > 0 || $payment !== 'none'), 403, 'Chỉ Chủ quán hoặc Kế toán được nhập nguyên giá và ghi chi mua tài sản.');
        abort_if(! $withCost && array_key_exists('related_cost', $data) && $data['related_cost'] !== null && $data['related_cost'] !== '', 403, 'Chỉ Chủ quán hoặc Kế toán được nhập chi phí liên quan.');
        abort_unless(array_key_exists((string) $data['category'], self::CATEGORIES), 422, 'Danh mục tài sản không hợp lệ.');
        abort_unless(in_array($status, self::MANUAL_STATUSES, true), 422, 'Trạng thái ban đầu không hợp lệ.');
        abort_unless(array_key_exists($payment, self::PAYMENT_OPTIONS), 422, 'Cách ghi nhận thanh toán không hợp lệ.');
        abort_if($residual > $cost, 422, 'Giá trị thu hồi ước tính không được lớn hơn nguyên giá.');
        abort_if($payment !== 'none' && $cost <= 0, 422, 'Nguyên giá phải lớn hơn 0 khi ghi phiếu chi mua tài sản.');

        $payload = [
            'name' => trim((string) $data['name']),
            'category' => (string) $data['category'],
            'acquired_on' => (string) $data['acquired_on'],
            'quantity' => (int) $data['quantity'],
            'cost' => $cost,
            'residual_value' => $residual,
            'status' => $status,
            'note' => trim((string) ($data['note'] ?? '')),
            'payment' => $payment,
            'details' => self::details($data, $actor),
        ];

        $result = IdempotencyService::run('d11.asset.create', $requestKey, $payload, function () use ($payload, $actor): array {
            $now = now();
            $id = (int) DB::table('business_assets')->insertGetId($payload['details'] + [
                'name' => mb_substr($payload['name'], 0, 120),
                'category' => $payload['category'],
                'acquired_on' => $payload['acquired_on'],
                'quantity' => $payload['quantity'],
                'cost' => $payload['cost'],
                'residual_value' => $payload['residual_value'],
                'related_cost' => 0,
                'status' => $payload['status'],
                'note' => $payload['note'] !== '' ? mb_substr($payload['note'], 0, 255) : null,
                'branch_id' => RbacService::defaultBranchId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('business_assets')->where('id', $id)->update(['code' => self::displayCode($id)]);

            $voucherId = null;
            if ($payload['payment'] !== 'none') {
                $voucherId = $this->postPurchaseVoucher($id, $payload['name'], $payload['cost'], $payload['payment'], (int) $actor->id, (string) $payload['acquired_on']);
            }

            AuditService::record(
                action: 'd11.asset_created',
                subjectType: 'business_asset',
                subjectId: $id,
                details: ['code' => self::displayCode($id), 'name' => $payload['name'], 'category' => $payload['category'], 'quantity' => $payload['quantity'], 'cost' => $payload['cost'], 'finance_voucher_id' => $voucherId],
                after: [
                    'status' => $payload['status'],
                    'cost' => $payload['cost'],
                    'residual_value' => $payload['residual_value'],
                    'related_cost' => (int) ($payload['details']['related_cost'] ?? 0),
                ],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return ['resource_type' => 'business_asset', 'resource_id' => $id, 'status_code' => 201];
        }, actorId: (int) $actor->id);

        return [
            'asset' => $this->find((int) $result['resource_id'], $withCost),
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }

    /**
     * D11.03..D11.06, D11.09: Cập nhật thông tin nhận diện (không gồm giá trị tiền). Tài sản đã thanh lý không được sửa.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, object $actor): object
    {
        abort_unless(array_key_exists((string) $data['category'], self::CATEGORIES), 422, 'Danh mục tài sản không hợp lệ.');

        DB::transaction(function () use ($id, $data, $actor): void {
            $asset = $this->lock($id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý, không được sửa thông tin.');

            $after = [
                'name' => mb_substr(trim((string) $data['name']), 0, 120),
                'category' => (string) $data['category'],
                'acquired_on' => (string) $data['acquired_on'],
                'quantity' => (int) $data['quantity'],
                'note' => trim((string) ($data['note'] ?? '')) !== '' ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            ] + self::details($data, $actor);
            $changes = AuditService::diff($asset, $after);
            if ($changes === []) {
                return;
            }

            DB::table('business_assets')->where('id', $id)->update($after + ['updated_at' => now()]);
            AuditService::record(
                action: 'd11.asset_updated',
                subjectType: 'business_asset',
                subjectId: $id,
                details: ['changes' => $changes],
                before: array_intersect_key((array) $asset, $after),
                after: $after,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        });

        return $this->find($id, self::canSeeCost($actor));
    }

    /**
     * D11.08: Điều chỉnh nguyên giá / giá trị thu hồi khi chưa có phiếu chi mua tài sản (sau đó chỉ điều chỉnh bằng chứng từ đảo ở D08).
     */
    public function updateValue(int $id, int $cost, int $residual, string $reason, object $actor): object
    {
        abort_unless(self::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được điều chỉnh giá trị tài sản.');
        abort_if($residual > $cost, 422, 'Giá trị thu hồi ước tính không được lớn hơn nguyên giá.');

        DB::transaction(function () use ($id, $cost, $residual, $reason, $actor): void {
            $asset = $this->lock($id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý, không được điều chỉnh giá trị.');
            abort_if(
                DB::table('finance_vouchers')->where('source_key', self::purchaseSourceKey($id))->exists(),
                409,
                'Đã ghi phiếu chi mua tài sản. Muốn sửa giá trị, hãy đảo phiếu chi ở Thu chi (D08) trước.'
            );

            $before = ['cost' => (int) $asset->cost, 'residual_value' => (int) $asset->residual_value];
            $after = ['cost' => $cost, 'residual_value' => $residual];
            DB::table('business_assets')->where('id', $id)->update($after + ['updated_at' => now()]);

            AuditService::record(
                action: 'd11.asset_value_changed',
                subjectType: 'business_asset',
                subjectId: $id,
                details: ['changes' => AuditService::diff($before, $after)],
                before: $before,
                after: $after,
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        });

        return $this->find($id, true);
    }

    /**
     * D11.08: Ghi phiếu chi mua tài sản cho tài sản đã nhập nhưng chưa ghi chi (đúng 1 lần / tài sản).
     *
     * @return array{asset: object, voucher_id: int, replayed: bool}
     */
    public function recordPurchasePayment(int $id, string $method, object $actor, string $requestKey): array
    {
        abort_unless(self::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được ghi chi mua tài sản.');
        abort_unless(in_array($method, ['cash', 'bank'], true), 422, 'Phương thức thanh toán không hợp lệ.');

        $result = IdempotencyService::run('d11.asset.purchase_payment', $requestKey, ['asset_id' => $id, 'method' => $method], function () use ($id, $method, $actor): array {
            $asset = $this->lock($id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý.');
            abort_if((int) $asset->cost <= 0, 409, 'Tài sản chưa có nguyên giá để ghi phiếu chi.');
            abort_if(
                DB::table('finance_vouchers')->where('source_key', self::purchaseSourceKey($id))->exists(),
                409,
                'Tài sản này đã có phiếu chi mua, không ghi lần hai.'
            );

            $voucherId = $this->postPurchaseVoucher($id, (string) $asset->name, (int) $asset->cost, $method, (int) $actor->id);
            AuditService::record(
                action: 'd11.asset_purchase_paid',
                subjectType: 'business_asset',
                subjectId: $id,
                details: ['finance_voucher_id' => $voucherId, 'amount' => (int) $asset->cost, 'fund' => $method],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return ['resource_type' => 'finance_voucher', 'resource_id' => $voucherId, 'status_code' => 201];
        }, actorId: (int) $actor->id);

        return [
            'asset' => $this->find($id, true),
            'voucher_id' => (int) $result['resource_id'],
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }

    /**
     * D11.11: Đổi tình trạng sử dụng (đang dùng, bảo trì, hỏng, lưu kho) có lý do + audit.
     */
    public function changeStatus(int $id, string $status, string $reason, object $actor): object
    {
        abort_unless(in_array($status, self::MANUAL_STATUSES, true), 422, 'Trạng thái không hợp lệ. Thanh lý tài sản dùng chức năng Thanh lý.');

        DB::transaction(function () use ($id, $status, $reason, $actor): void {
            $asset = $this->lock($id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý, không đổi trạng thái được.');
            abort_if($asset->status === $status, 409, 'Tài sản đang ở trạng thái này.');

            $this->setStatus($id, (string) $asset->status, $status, $reason, (int) $actor->id);
        });

        return $this->find($id, self::canSeeCost($actor));
    }

    /**
     * Ghi trạng thái mới + audit (dùng chung cho đổi tay, sửa chữa, thanh lý). Gọi trong transaction đã khóa tài sản.
     */
    public function setStatus(int $id, string $from, string $to, string $reason, int $actorId, string $action = 'd11.asset_status_changed'): void
    {
        DB::table('business_assets')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
        AuditService::record(
            action: $action,
            subjectType: 'business_asset',
            subjectId: $id,
            details: ['from' => $from, 'to' => $to],
            before: ['status' => $from],
            after: ['status' => $to],
            reason: $reason,
            branchId: RbacService::defaultBranchId(),
            actorId: $actorId,
        );
    }

    /**
     * D11.08 / D11.10: Đính kèm tệp chứng từ thật (hóa đơn mua, phiếu bảo hành) vào tài sản.
     */
    public function attachDocument(int $id, UploadedFile $file, string $kind, string $title, object $actor): int
    {
        abort_unless(array_key_exists($kind, self::DOC_KINDS), 422, 'Loại chứng từ không hợp lệ.');
        abort_if($kind === 'invoice' && ! self::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được đính kèm hóa đơn mua tài sản.');
        $asset = DB::table('business_assets')->where('id', $id)->first();
        abort_unless($asset !== null, 404, 'Không tìm thấy tài sản.');

        $path = $file->store('d11-attachments/assets/'.$id, 'local');
        abort_unless(is_string($path) && $path !== '', 422, 'Không thể lưu tệp chứng từ lên máy chủ.');
        $title = trim($title) !== '' ? trim($title) : ($file->getClientOriginalName() ?: self::DOC_KINDS[$kind]);

        try {
            return DB::transaction(function () use ($id, $kind, $title, $path, $file, $actor): int {
                $docId = (int) DB::table('document_records')->insertGetId([
                    'kind' => $kind,
                    'title' => mb_substr($title, 0, 160),
                    'file_path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'status' => 'reviewed',
                    'structured_data' => json_encode(['module' => 'd11', 'asset_id' => $id, 'original_name' => $file->getClientOriginalName(), 'size' => $file->getSize()], JSON_UNESCAPED_UNICODE),
                    'uploaded_by' => (int) $actor->id,
                    'reviewed_by' => (int) $actor->id,
                    'reviewed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    action: 'd11.asset_document_attached',
                    subjectType: 'business_asset',
                    subjectId: $id,
                    details: ['document_id' => $docId, 'kind' => $kind, 'title' => $title],
                    branchId: RbacService::defaultBranchId(),
                    actorId: (int) $actor->id,
                );

                return $docId;
            }, 3);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    /**
     * @return Collection<int, object>
     */
    public function documents(int $id, bool $withCost): Collection
    {
        return DB::table('document_records as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')
            ->select('d.id', 'd.kind', 'd.title', 'd.mime_type', 'd.created_at', 'u.name as uploader_name')
            ->where('d.file_path', 'like', 'd11-attachments/assets/'.$id.'/%')
            ->when(! $withCost, fn ($query) => $query->where('d.kind', '!=', 'invoice'))
            ->orderByDesc('d.id')
            ->get()
            ->map(function (object $doc): object {
                $doc->kind_label = self::DOC_KINDS[$doc->kind] ?? $doc->kind;

                return $doc;
            });
    }

    public function findDocument(int $assetId, int $docId, bool $withCost): object
    {
        $doc = DB::table('document_records')
            ->where('id', $docId)
            ->where('file_path', 'like', 'd11-attachments/assets/'.$assetId.'/%')
            ->first();
        abort_unless($doc !== null, 404, 'Không tìm thấy chứng từ của tài sản.');
        abort_if($doc->kind === 'invoice' && ! $withCost, 403, 'Chỉ Chủ quán hoặc Kế toán được xem hóa đơn mua tài sản.');

        return $doc;
    }

    /**
     * Phiếu thu/chi D08 gắn với tài sản (mua, sửa chữa, thanh lý) — chỉ người được xem giá trị.
     *
     * @return Collection<int, object>
     */
    public function vouchers(int $id): Collection
    {
        $maintenances = DB::table('asset_maintenances')->where('business_asset_id', $id)->get(['id', 'finance_voucher_id']);
        $maintenanceKeys = $maintenances->map(fn (object $m): string => MaintenanceService::costSourceKey((int) $m->id))->all();
        $linkedIds = $maintenances->pluck('finance_voucher_id')->filter()->map(fn ($vid): int => (int) $vid)->unique()->values()->all();
        $keys = array_merge([self::purchaseSourceKey($id), DisposalService::sourceKey($id)], $maintenanceKeys);

        return DB::table('finance_vouchers')
            ->where(function ($query) use ($keys, $linkedIds): void {
                $query->whereIn('source_key', $keys);
                if ($linkedIds !== []) {
                    $query->orWhereIntegerInRaw('id', $linkedIds);
                }
            })
            ->orderBy('id')
            ->get(['id', 'voucher_code', 'direction', 'category_code', 'amount', 'fund', 'description', 'source_key', 'status', 'created_at']);
    }

    /**
     * Lịch sử tài sản: tạo, sửa, đổi trạng thái, bảo trì/sửa chữa, chứng từ, thanh lý (từ nhật ký audit chỉ đọc).
     *
     * @return list<array{at: string, action: string, label: string, reason: string|null, actor: string|null}>
     */
    public function history(int $id, bool $withCost): array
    {
        $labels = [
            'asset.created' => 'Thêm tài sản (màn cũ)',
            'd11.asset_created' => 'Thêm tài sản',
            'd11.asset_updated' => 'Cập nhật thông tin',
            'd11.asset_value_changed' => 'Điều chỉnh giá trị',
            'd11.asset_purchase_paid' => 'Ghi phiếu chi mua tài sản',
            'd11.asset_status_changed' => 'Đổi tình trạng',
            'd11.asset_document_attached' => 'Đính kèm chứng từ',
            'd11.asset_disposed' => 'Thanh lý tài sản',
        ];
        $moneyActions = ['d11.asset_value_changed', 'd11.asset_purchase_paid'];

        return DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.subject_type', 'business_asset')
            ->where('a.subject_id', $id)
            ->orderBy('a.id')
            ->get(['a.action', 'a.details', 'a.reason', 'a.created_at', 'u.name as actor_name'])
            ->reject(fn (object $log): bool => ! $withCost && in_array($log->action, $moneyActions, true))
            ->map(function (object $log) use ($labels): array {
                $details = json_decode((string) $log->details, true) ?: [];
                $label = $labels[$log->action] ?? $log->action;
                if ($log->action === 'd11.asset_status_changed' && isset($details['from'], $details['to'])) {
                    $label .= ': '.(self::STATUSES[$details['from']] ?? $details['from']).' → '.(self::STATUSES[$details['to']] ?? $details['to']);
                }

                return [
                    'at' => (string) $log->created_at,
                    'action' => (string) $log->action,
                    'label' => $label,
                    'reason' => $log->reason,
                    'actor' => $log->actor_name,
                ];
            })
            ->values()
            ->all();
    }

    public function lock(int $id): object
    {
        $asset = DB::table('business_assets')->where('id', $id)->lockForUpdate()->first();
        abort_unless($asset !== null, 404, 'Không tìm thấy tài sản.');

        return $asset;
    }

    private function postPurchaseVoucher(int $assetId, string $name, int $cost, string $fund, int $actorId, ?string $paidOn = null): int
    {
        $voucherId = PaymentService::postFinanceVoucher(
            'out',
            self::PURCHASE_CATEGORY,
            $cost,
            $fund,
            'Mua tài sản '.self::displayCode($assetId).' · '.$name,
            self::purchaseSourceKey($assetId),
            $actorId,
        );
        self::tagVoucher($voucherId, $name, 'asset');
        if ($fund === 'cash') {
            DrawerCash::forVoucher($voucherId, 'out', $cost, 'Mua tài sản '.self::displayCode($assetId), $actorId, $paidOn);
        }

        return $voucherId;
    }

    /**
     * Bổ sung metadata D08 (thiết bị, bản chất, ngày, cơ sở) cho phiếu do D11 ghi để tra cứu ở Thu chi.
     */
    public static function tagVoucher(int $voucherId, string $equipmentName, string $nature): void
    {
        $today = CarbonImmutable::now()->toDateString();
        DB::table('finance_vouchers')->where('id', $voucherId)->whereNull('nature')->update([
            'nature' => $nature,
            'equipment_name' => mb_substr($equipmentName, 0, 120),
            'occurred_at' => $today,
            'paid_at' => $today,
            'branch_id' => RbacService::defaultBranchId(),
        ]);
    }

    private function hydrate(object $row, bool $withCost, ?string $today = null, ?Collection $suppliersById = null): object
    {
        $row->id = (int) $row->id;
        $row->quantity = (int) $row->quantity;
        $row->code = self::displayCode($row->id);
        $row->category_label = self::categoryLabel((string) $row->category);
        $row->group = self::groupOf((string) $row->category);
        $row->group_label = self::GROUPS[$row->group];
        $row->status_label = self::STATUSES[$row->status] ?? (string) $row->status;
        $row->acquired_on = substr((string) $row->acquired_on, 0, 10);
        foreach (['in_service_on', 'warranty_until'] as $column) {
            $row->{$column} = $row->{$column} === null ? null : substr((string) $row->{$column}, 0, 10);
        }
        $row->warranty_days_left = $row->warranty_until === null ? null
            : (int) CarbonImmutable::parse($today ?? CarbonImmutable::now()->toDateString())->diffInDays(CarbonImmutable::parse($row->warranty_until), false);
        $row->warranty_supplier_id = $row->warranty_supplier_id !== null ? (int) $row->warranty_supplier_id : null;
        $supplier = $row->warranty_supplier_id !== null && $suppliersById !== null
            ? $suppliersById->get($row->warranty_supplier_id)
            : null;
        $row->warranty_supplier_name = $supplier ? ($supplier->code.' · '.$supplier->name) : null;
        $row->maintenance_interval_days = $row->maintenance_interval_days !== null ? (int) $row->maintenance_interval_days : null;
        $parsedSpecs = self::parseSpecs($row->specs ?? null);
        $row->specs = $parsedSpecs['value'];
        $row->specs_lines = $parsedSpecs['lines'];
        $row->specs_text = $parsedSpecs['text'];

        if ($withCost) {
            $row->cost = (int) $row->cost;
            $row->residual_value = (int) $row->residual_value;
            $row->related_cost = (int) ($row->related_cost ?? 0);
            $row->depreciation = $this->depreciation->summary($row, $today);
            $row->purchase_voucher_id = DB::table('finance_vouchers')->where('source_key', self::purchaseSourceKey($row->id))->value('id');
        } else {
            unset($row->cost, $row->residual_value, $row->related_cost, $row->useful_life_months);
        }

        return $row;
    }
}
