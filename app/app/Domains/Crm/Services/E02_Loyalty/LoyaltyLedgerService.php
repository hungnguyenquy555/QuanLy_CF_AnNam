<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E02 — Sổ cái điểm bất biến (BR-04, BR-06).
 *
 * Mọi biến động điểm là một dòng mới trong loyalty_transactions (source_key duy nhất), số dư customer_loyalty.points
 * luôn được cập nhật trong cùng transaction với khóa dòng, và không bao giờ âm. Không có hàm sửa/xóa giao dịch:
 * sai sót được sửa bằng giao dịch đảo.
 */
final class LoyaltyLedgerService
{
    /**
     * Nhãn tiếng Việt của từng loại giao dịch điểm.
     *
     * @var array<string, string>
     */
    public const KINDS = [
        'earn' => 'Tích điểm từ đơn',
        'refund' => 'Thu hồi khi hoàn tiền',
        'reverse' => 'Thu hồi khi hủy đơn',
        'add' => 'Cộng điểm thủ công (CRM cũ)',
        'adjust' => 'Điều chỉnh có duyệt',
        'redeem' => 'Đổi điểm',
        'release' => 'Hoàn điểm đã giữ',
        'expire' => 'Điểm hết hạn',
        'bonus_birthday' => 'Thưởng sinh nhật',
        'bonus_event' => 'Thưởng sự kiện',
    ];

    /**
     * Loại giao dịch làm thay đổi điểm tích lũy trọn đời (dùng để xét hạng theo điểm).
     */
    private const LIFETIME_KINDS = ['adjust', 'reverse', 'bonus_birthday', 'bonus_event'];

    /**
     * Ghi một giao dịch điểm. Phải được gọi bên trong DB::transaction(); khóa dòng số dư trước khi đọc.
     * Nếu source_key đã tồn tại thì trả về giao dịch cũ (không ghi lần hai).
     *
     * @return array{transaction: object, replayed: bool, balance_after: int}
     */
    public function post(int $customerId, string $kind, int $points, string $note, string $sourceKey, ?int $actorId): array
    {
        abort_unless(array_key_exists($kind, self::KINDS), 422, 'Loại giao dịch điểm không hợp lệ.');
        abort_if($points === 0, 422, 'Số điểm phải khác 0.');
        abort_if(mb_strlen($sourceKey) > 80, 422, 'Mã nguồn giao dịch điểm quá dài.');

        $account = $this->lockAccount($customerId);
        $existing = DB::table('loyalty_transactions')->where('source_key', $sourceKey)->first();
        if ($existing) {
            return ['transaction' => $existing, 'replayed' => true, 'balance_after' => (int) $account->points];
        }

        $balance = (int) $account->points;
        abort_if($balance + $points < 0, 422, 'Số dư điểm không đủ (hiện có '.$balance.' điểm).');

        $lifetime = (int) $account->lifetime_points;
        if (in_array($kind, self::LIFETIME_KINDS, true)) {
            $lifetime = max(0, $lifetime + $points);
        }

        DB::table('customer_loyalty')->where('customer_id', $customerId)->update([
            'points' => $balance + $points,
            'lifetime_points' => $lifetime,
            'updated_at' => now(),
        ]);

        $id = (int) DB::table('loyalty_transactions')->insertGetId([
            'customer_id' => $customerId,
            'kind' => $kind,
            'points' => $points,
            'note' => mb_substr($note, 0, 255),
            'source_key' => $sourceKey,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'transaction' => DB::table('loyalty_transactions')->find($id),
            'replayed' => false,
            'balance_after' => $balance + $points,
        ];
    }

    /**
     * Khóa (và tạo nếu chưa có) dòng số dư điểm của khách.
     */
    public function lockAccount(int $customerId): object
    {
        abort_unless(DB::table('customers')->where('id', $customerId)->exists(), 404, 'Không tìm thấy khách hàng.');
        DB::table('customer_loyalty')->insertOrIgnore([
            'customer_id' => $customerId,
            'points' => 0,
            'lifetime_points' => 0,
            'tier' => 'standard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('customer_loyalty')->where('customer_id', $customerId)->lockForUpdate()->first();
    }

    public function account(int $customerId): ?object
    {
        return DB::table('customer_loyalty')->where('customer_id', $customerId)->first();
    }

    public function ledgerSum(int $customerId): int
    {
        return (int) DB::table('loyalty_transactions')->where('customer_id', $customerId)->sum('points');
    }

    /**
     * E02.15 — Lịch sử giao dịch điểm: nguồn, loại, số điểm, số dư sau giao dịch (tính lũy kế từ sổ cái).
     *
     * @return Collection<int, object>
     */
    public function history(int $customerId): Collection
    {
        $running = 0;

        return DB::table('loyalty_transactions as t')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.customer_id', $customerId)
            ->orderBy('t.id')
            ->select('t.*', 'u.name as actor_name')
            ->get()
            ->map(function (object $row) use (&$running): object {
                $running += (int) $row->points;
                $row->balance_after = $running;
                $row->kind_label = self::KINDS[$row->kind] ?? $row->kind;
                $row->source_label = self::sourceLabel($row->source_key);

                return $row;
            })
            ->reverse()
            ->values();
    }

    /**
     * Khách có số dư lệch với tổng sổ cái (dữ liệu cũ bị chặn sàn 0); hiển thị để đối soát, không tự sửa.
     *
     * @return Collection<int, object>
     */
    public function mismatches(): Collection
    {
        $sums = DB::table('loyalty_transactions')->select('customer_id', DB::raw('SUM(points) as ledger_points'))->groupBy('customer_id');

        return DB::table('customer_loyalty as l')
            ->join('customers as c', 'c.id', '=', 'l.customer_id')
            ->leftJoinSub($sums, 's', 's.customer_id', '=', 'l.customer_id')
            ->whereRaw('l.points <> COALESCE(s.ledger_points, 0)')
            ->select('l.customer_id', 'c.name', 'l.points', DB::raw('COALESCE(s.ledger_points, 0) as ledger_points'))
            ->orderBy('l.customer_id')
            ->get();
    }

    public static function sourceLabel(?string $sourceKey): string
    {
        if ($sourceKey === null || $sourceKey === '') {
            return 'Thủ công (không mã nguồn)';
        }
        if (preg_match('/^order:(\d+):/', $sourceKey, $m)) {
            return 'Đơn #'.$m[1];
        }
        if (preg_match('/^refund:(\d+):/', $sourceKey, $m)) {
            return 'Lần hoàn tiền #'.$m[1];
        }
        if (preg_match('/^e02:voucher:(\d+)/', $sourceKey, $m)) {
            return 'Voucher đổi điểm #'.$m[1];
        }
        if (str_starts_with($sourceKey, 'e02:expire:')) {
            return 'Xử lý hết hạn';
        }
        if (str_starts_with($sourceKey, 'e02:adjust:')) {
            return 'Điều chỉnh thủ công';
        }
        if (preg_match('/^e02:birthday:\d+:(\d{4})$/', $sourceKey, $m)) {
            return 'Sinh nhật '.$m[1];
        }
        if (preg_match('/^e02:event:([^:]+):/', $sourceKey, $m)) {
            return 'Sự kiện '.$m[1];
        }

        return $sourceKey;
    }
}
