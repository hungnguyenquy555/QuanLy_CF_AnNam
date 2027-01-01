<?php

namespace App\Domains\Pos\Services\B06_CashShift;

use App\Domains\Management\Services\D08_ExpenseIncome\VoucherService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phiếu chi đi kèm khoản chi lấy tiền trong két (B06.07 → D08.06).
 *
 * Nhân viên chỉ ghi một lần ở két: máy lập một phiếu chi tiền mặt đã ghi sổ và gắn mã phiếu vào cuối lý do "(CT: mã)".
 * Sổ quỹ (D09) thấy mã này nên chỉ trừ theo phiếu, còn lãi lỗ (D08, D12, D13) tính được khoản chi. Khoản chi trả cho một
 * phiếu đã lập sẵn thì gắn mã của phiếu đó, không lập thêm.
 */
class DrawerExpenseSlip
{
    /**
     * Bản chất danh mục được chi từ két, theo thứ tự trên form. Nguyên liệu đứng đầu: lãi lỗ đã trừ lúc pha nên phải tách
     * khỏi chi phí khác. Lương, công nợ, tài sản và rút vốn có trang riêng nên không chọn ở đây.
     */
    private const NATURES = ['inventory_purchase', 'utilities', 'maintenance', 'shipping_ops', 'marketing', 'rent', 'other_expense'];

    private const SOURCE = 'b06:expense:';

    private const REASON_LENGTH = 200;

    private const CODE_PATTERN = '/\s*\(CT: ([^)]+)\)\s*$/u';

    public function __construct(private readonly VoucherService $vouchers) {}

    /**
     * Danh mục chi đang dùng mà thu ngân được chọn.
     *
     * @return Collection<int, object{code: string, name: string, nature: string}>
     */
    public function categories(): Collection
    {
        $order = array_flip(self::NATURES);

        return DB::table('finance_categories')->where('direction', 'out')->where('active', true)->whereIn('nature', self::NATURES)
            ->orderBy('name')->get(['code', 'name', 'nature'])
            ->sortBy(fn (object $category): int => $order[$category->nature])->values();
    }

    /**
     * Gắn phiếu cho khoản chi vừa ghi ở két, trả về mã phiếu. Gọi trong transaction của khoản chi.
     *
     * @param  array{amount: int, reason: string, category?: string|null, voucher_ref?: string|null}  $data
     */
    public function attach(int $movementId, object $shift, array $data, int $actorId): string
    {
        $reference = trim((string) ($data['voucher_ref'] ?? ''));
        $code = $this->existingCode($reference, (int) $data['amount'])
            ?? $this->issue($movementId, $shift, $data, $reference, $actorId);

        $reason = (string) DB::table('cash_movements')->where('id', $movementId)->value('reason');
        DB::table('cash_movements')->where('id', $movementId)->update(['reason' => self::withCode($reason, $code)]);

        return $code;
    }

    /**
     * Đảo phiếu của khoản chi bị hủy, trả về mã để gắn vào dòng trả tiền lại két; null nếu khoản chi không có phiếu.
     * Phiếu lập sẵn ở nơi khác vẫn giữ nguyên: dùng lại mã cũ để Sổ quỹ bỏ qua cả hai dòng ở két.
     */
    public function reverse(object $movement, string $reason, int $actorId): ?string
    {
        $slip = DB::table('finance_vouchers')->where('source_key', self::SOURCE.$movement->id)->first(['id', 'occurred_at']);
        if ($slip === null) {
            return self::codeIn((string) $movement->reason);
        }

        return (string) $this->vouchers->reverseForModule((int) $slip->id, [
            'mode' => 'reverse',
            'reason' => 'Hủy khoản chi ở két: '.$reason,
            'occurred_at' => substr((string) $slip->occurred_at, 0, 10),
        ], (object) ['id' => $actorId])->voucher_code;
    }

    /**
     * Tên danh mục của phiếu máy tự lập, theo mã khoản chi ở két.
     *
     * @param  list<int>  $movementIds
     * @return Collection<int, string>
     */
    public function categoryNames(array $movementIds): Collection
    {
        return DB::table('finance_vouchers as v')
            ->join('finance_categories as c', 'c.code', '=', 'v.category_code')
            ->whereIn('v.source_key', array_map(fn (int $id): string => self::SOURCE.$id, $movementIds))
            ->pluck('c.name', 'v.source_key')
            ->mapWithKeys(fn (string $name, string $source): array => [(int) substr($source, strlen(self::SOURCE)) => $name]);
    }

    /**
     * Phiếu này là khoản chi ở két của ca chưa chốt, nên phải hủy tại két để tiền dự kiến trong két cũng đổi theo.
     */
    public static function belongsToOpenShift(string $slipSourceKey): bool
    {
        return str_starts_with($slipSourceKey, self::SOURCE) && DB::table('cash_movements as m')
            ->join('cash_shifts as s', 's.id', '=', 'm.cash_shift_id')
            ->where('m.id', (int) substr($slipSourceKey, strlen(self::SOURCE)))->where('s.status', 'open')->exists();
    }

    public static function codeIn(string $reason): ?string
    {
        return preg_match(self::CODE_PATTERN, $reason, $match) === 1 ? trim($match[1]) : null;
    }

    public static function withoutCode(string $reason): string
    {
        return (string) preg_replace(self::CODE_PATTERN, '', $reason);
    }

    /**
     * Mã phiếu luôn còn nguyên ở cuối, lý do dài thì cắt phần lý do.
     */
    public static function withCode(string $reason, ?string $code): string
    {
        $tail = $code === null ? '' : ' (CT: '.$code.')';

        return rtrim(mb_substr($reason, 0, self::REASON_LENGTH - mb_strlen($tail))).$tail;
    }

    /**
     * Mã của phiếu chi đã lập trước ở Thu chi, Bảng lương, Công nợ… mà khoản chi này trả tiền; null nếu số chứng từ gõ vào
     * chỉ là số trên giấy tờ.
     */
    private function existingCode(string $reference, int $amount): ?string
    {
        $slip = $reference === '' ? null : DB::table('finance_vouchers')->where('direction', 'out')
            ->where(fn (Builder $query) => $query->where('voucher_code', $reference)
                ->when(preg_match('/^PC-(\d{5,})$/', $reference, $match) === 1, fn (Builder $inner) => $inner
                    ->orWhere(fn (Builder $auto) => $auto->whereNull('voucher_code')->where('id', (int) $match[1]))))
            ->first(['id', 'voucher_code', 'status', 'fund', 'amount']);
        if ($slip === null) {
            return null;
        }

        abort_if($slip->status === 'rejected', 422, 'Phiếu '.$reference.' đã bị từ chối, không chi được.');
        abort_if($slip->fund !== 'cash', 422, 'Phiếu '.$reference.' ghi chi từ ngân hàng, không lấy tiền trong két.');
        $paid = (int) DB::table('cash_movements')->where('reason', 'like', '%(CT: '.$reference.')')
            ->selectRaw("sum(case when type = 'out' then amount else -amount end) as net")->value('net');
        abort_if($amount > (int) $slip->amount - $paid, 422, 'Phiếu '.$reference.' ghi '.MoneyService::formatVnd((int) $slip->amount)
            .($paid > 0 ? ', két đã chi '.MoneyService::formatVnd($paid) : '').'. Số tiền vừa nhập lớn hơn phần còn lại.');
        if ($slip->voucher_code === null) {
            // Phiếu máy tự lập chưa lưu mã: lưu đúng mã đang hiện trên màn hình để Sổ quỹ nhận ra và chỉ tính một lần.
            DB::table('finance_vouchers')->where('id', $slip->id)->update(['voucher_code' => $reference]);
        }

        return $reference;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function issue(int $movementId, object $shift, array $data, string $reference, int $actorId): string
    {
        $categories = $this->categories();
        $category = $categories->firstWhere('code', $data['category'] ?? null)
            ?? $categories->firstWhere('nature', 'other_expense')
            ?? (object) ['code' => 'other_expense', 'nature' => 'other_expense'];
        $branchId = (int) ($shift->branch_id ?: RbacService::defaultBranchId());
        $today = now()->toDateString();

        $code = DocumentSequenceService::next('PC', $branchId, now()->format('Ymd'), 5);
        $slipId = PaymentService::postFinanceVoucher('out', (string) $category->code, (int) $data['amount'], 'cash',
            trim((string) $data['reason']).' · chi từ két, ca #'.$shift->id, self::SOURCE.$movementId, $actorId);
        DB::table('finance_vouchers')->where('id', $slipId)->update([
            'voucher_code' => $code,
            'nature' => $category->nature,
            'occurred_at' => $today,
            'paid_at' => $today,
            'invoice_no' => $reference !== '' ? $reference : null,
            'branch_id' => $branchId,
        ]);

        return $code;
    }
}
