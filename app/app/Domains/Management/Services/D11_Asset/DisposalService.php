<?php

namespace App\Domains\Management\Services\D11_Asset;

use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * D11.17: Thanh lý tài sản — ngày, giá trị còn lại (theo khấu hao D11.16), tiền thu và lý do.
 *
 * - Không xóa tài sản (BR-04): chuyển trạng thái `disposed`, giữ toàn bộ lịch sử.
 * - Tiền thu thanh lý ghi đúng 1 phiếu thu `other_income` qua PaymentService::postFinanceVoucher
 *   (source_key `d11:disposal:<id>`) trong IdempotencyService (BR-06).
 */
final class DisposalService
{
    public const VOUCHER_CATEGORY = 'other_income';

    public static function sourceKey(int $assetId): string
    {
        return 'd11:disposal:'.$assetId;
    }

    public function __construct(
        private readonly AssetService $assets,
        private readonly DepreciationService $depreciation,
    ) {}

    /**
     * @param  array{disposed_on: string, proceeds: int, method: string, reason: string}  $data
     * @return array{asset_id: int, disposed_on: string, book_value: int, proceeds: int, gain_loss: int, voucher_id: int|null, replayed: bool}
     */
    public function dispose(int $id, array $data, object $actor, string $requestKey): array
    {
        abort_unless(AssetService::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được thanh lý tài sản.');
        $disposedOn = (string) $data['disposed_on'];
        $proceeds = (int) $data['proceeds'];
        $method = (string) $data['method'];
        $reason = trim((string) $data['reason']);

        abort_if($proceeds < 0, 422, 'Tiền thu thanh lý không được âm.');
        abort_if($reason === '', 422, 'Vui lòng nhập lý do thanh lý.');
        abort_unless(in_array($method, ['cash', 'bank'], true), 422, 'Phương thức nhận tiền không hợp lệ.');
        abort_if($disposedOn > CarbonImmutable::now()->toDateString(), 422, 'Ngày thanh lý không được ở tương lai.');

        $payload = ['asset_id' => $id, 'disposed_on' => $disposedOn, 'proceeds' => $proceeds, 'method' => $method, 'reason' => $reason];
        $result = IdempotencyService::run('d11.asset.dispose', $requestKey, $payload, function () use ($id, $disposedOn, $proceeds, $method, $reason, $actor): array {
            $asset = $this->assets->lock($id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã được thanh lý trước đó.');
            abort_if($disposedOn < substr((string) $asset->acquired_on, 0, 10), 422, 'Ngày thanh lý không được trước ngày mua.');
            abort_if(
                DB::table('asset_maintenances')->where('business_asset_id', $id)->where('status', 'scheduled')->exists(),
                409,
                'Tài sản còn lịch bảo trì / sửa chữa chưa hoàn tất. Hãy hoàn thành hoặc hủy trước khi thanh lý.'
            );

            $summary = $this->depreciation->summary($asset, $disposedOn);
            $bookValue = (int) $summary['book_value'];
            $gainLoss = $proceeds - $bookValue;

            $voucherId = null;
            if ($proceeds > 0) {
                $voucherId = PaymentService::postFinanceVoucher(
                    'in',
                    self::VOUCHER_CATEGORY,
                    $proceeds,
                    $method,
                    'Thu thanh lý tài sản '.AssetService::displayCode($id).' · '.$asset->name,
                    self::sourceKey($id),
                    (int) $actor->id,
                );
                AssetService::tagVoucher($voucherId, (string) $asset->name, 'other_income');
                if ($method === 'cash') {
                    DrawerCash::forVoucher($voucherId, 'in', $proceeds, 'Thu thanh lý '.AssetService::displayCode($id), (int) $actor->id, $disposedOn);
                }
            }

            DB::table('business_assets')->where('id', $id)->update([
                'status' => 'disposed',
                'disposed_on' => $disposedOn,
                'disposal_book_value' => $bookValue,
                'disposal_proceeds' => $proceeds,
                'disposal_reason' => mb_substr($reason, 0, 255),
                'disposed_by' => (int) $actor->id,
                'updated_at' => now(),
            ]);
            AuditService::record(
                action: 'd11.asset_disposed',
                subjectType: 'business_asset',
                subjectId: $id,
                details: [
                    'from' => (string) $asset->status,
                    'to' => 'disposed',
                    'disposed_on' => $disposedOn,
                    'cost' => (int) $asset->cost,
                    'accumulated_depreciation' => (int) $summary['accumulated'],
                    'book_value' => $bookValue,
                    'proceeds' => $proceeds,
                    'gain_loss' => $gainLoss,
                    'finance_voucher_id' => $voucherId,
                ],
                before: ['status' => (string) $asset->status],
                after: ['status' => 'disposed'],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'business_asset',
                'resource_id' => $id,
                'disposed_on' => $disposedOn,
                'book_value' => $bookValue,
                'proceeds' => $proceeds,
                'gain_loss' => $gainLoss,
                'voucher_id' => $voucherId,
                'status_code' => 200,
            ];
        }, actorId: (int) $actor->id);

        return [
            'asset_id' => $id,
            'disposed_on' => (string) $result['disposed_on'],
            'book_value' => (int) $result['book_value'],
            'proceeds' => (int) $result['proceeds'],
            'gain_loss' => (int) $result['gain_loss'],
            'voucher_id' => isset($result['voucher_id']) ? (int) $result['voucher_id'] : null,
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }
}
