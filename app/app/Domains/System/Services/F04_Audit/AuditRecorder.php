<?php

namespace App\Domains\System\Services\F04_Audit;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * API ghi nhật ký có cấu trúc cho mọi module (F04.01..F04.14).
 * Chỉ ghi thêm (append-only) qua AuditService; không bao giờ cập nhật hoặc xóa bản ghi cũ.
 * Bí mật (mật khẩu, OTP, token…) bị che bởi AuditService::maskSensitive trước khi lưu.
 */
final class AuditRecorder
{
    /**
     * Trường kỹ thuật không cần lưu trong ảnh chụp trước/sau (F04.14).
     */
    private const NOISE_FIELDS = ['created_at', 'updated_at', 'remember_token', 'deleted_at'];

    /**
     * Metadata đăng nhập tối thiểu được phép lưu (F04.01).
     */
    private const LOGIN_METADATA = ['guard', 'channel', 'two_factor', 'two_factor_method', 'email', 'device'];

    private const DELETE_TYPES = ['soft', 'hard', 'deactivate', 'void'];

    /**
     * Mã yêu cầu hiện tại: dùng X-Request-Id của client nếu có, nếu không thì sinh mới và gắn vào request
     * để AuditService lưu vào cột request_id và mọi log trong cùng request có chung mã.
     */
    public function requestId(): ?string
    {
        $request = request();
        if (! $request) {
            return null;
        }
        $current = trim((string) $request->header('X-Request-Id'));
        if ($current === '' || mb_strlen($current) > 64) {
            $current = (string) Str::uuid();
            $request->headers->set('X-Request-Id', $current);
        }

        return $current;
    }

    /**
     * F04.01: Kết quả xác thực + metadata tối thiểu (IP, trình duyệt). Không lưu mật khẩu/OTP.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordLogin(?int $userId, bool $success, array $metadata = [], ?string $failureReason = null): int
    {
        $request = request();
        $details = array_intersect_key($metadata, array_flip(self::LOGIN_METADATA));
        $details['result'] = $success ? 'success' : 'failed';
        if (! $success && $failureReason !== null) {
            $details['failure_reason'] = mb_substr($failureReason, 0, 120);
        }
        if (isset($details['email'])) {
            $details['email'] = mb_substr((string) $details['email'], 0, 120);
        }
        $details['ip'] = $request?->ip();
        $details['user_agent'] = $request ? mb_substr((string) $request->userAgent(), 0, 160) : null;

        return $this->write(
            action: $success ? 'auth.login' : 'auth.login_failed',
            subjectType: 'user',
            subjectId: $userId ?? 0,
            details: $details,
            actorId: $success ? $userId : null,
            allowGuestActor: ! $success,
        );
    }

    /**
     * F04.02: Tạo tài nguyên mới — lưu resource, actor, request ID và các trường cần thiết.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $essentialFields
     */
    public function recordCreated(string $resourceType, int $resourceId, array $attributes, array $essentialFields = [], ?string $reason = null, ?int $branchId = null): int
    {
        return $this->write(
            action: $this->resourceAction($resourceType, 'created'),
            subjectType: $resourceType,
            subjectId: $resourceId,
            details: ['resource' => $resourceType],
            after: $this->essentialSnapshot($attributes, $essentialFields),
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.03 + F04.14: Sửa tài nguyên — chỉ lưu các trường thay đổi (cũ/mới đã che).
     * Trả về null khi không có trường nào thay đổi (không ghi log rỗng).
     *
     * @param  object|array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordUpdated(string $resourceType, int $resourceId, object|array $before, array $after, ?string $reason = null, ?int $branchId = null): ?int
    {
        $changes = $this->changedFields((array) $before, $after);
        if ($changes === []) {
            return null;
        }

        return $this->write(
            action: $this->resourceAction($resourceType, 'updated'),
            subjectType: $resourceType,
            subjectId: $resourceId,
            details: ['resource' => $resourceType, 'changed_fields' => array_keys($changes)],
            before: array_map(fn (array $change): mixed => $change['from'], $changes),
            after: array_map(fn (array $change): mixed => $change['to'], $changes),
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.04: Xóa tài nguyên — mã tài nguyên, kiểu xóa và lý do (bắt buộc).
     *
     * @param  array<string, mixed>|null  $snapshot
     * @param  list<string>  $essentialFields
     */
    public function recordDeleted(string $resourceType, int $resourceId, string $deleteType, string $reason, ?array $snapshot = null, array $essentialFields = [], ?int $branchId = null): int
    {
        if (! in_array($deleteType, self::DELETE_TYPES, true)) {
            throw new InvalidArgumentException('Kiểu xóa không hợp lệ.');
        }
        $this->requireReason($reason);

        return $this->write(
            action: $this->resourceAction($resourceType, 'deleted'),
            subjectType: $resourceType,
            subjectId: $resourceId,
            details: ['resource' => $resourceType, 'delete_type' => $deleteType],
            before: $snapshot !== null ? $this->essentialSnapshot($snapshot, $essentialFields) : null,
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.05: Thay đổi giá bán — giá cũ/mới (VND nguyên), phiên bản, ngày hiệu lực, người duyệt.
     */
    public function recordPriceChange(
        int $productId,
        int $oldPrice,
        int $newPrice,
        string $effectiveFrom,
        ?int $version = null,
        ?int $approvedBy = null,
        ?string $reason = null,
        string $priceType = 'base',
        ?int $sizeId = null,
        ?int $branchId = null
    ): int {
        if ($oldPrice < 0 || $newPrice < 0) {
            throw new InvalidArgumentException('Giá bán không được âm.');
        }

        return $this->write(
            action: 'price.changed',
            subjectType: 'product',
            subjectId: $productId,
            details: [
                'price_type' => $priceType,
                'size_id' => $sizeId,
                'version' => $version,
                'effective_from' => $effectiveFrom,
                'delta' => $newPrice - $oldPrice,
                'approved_by' => $approvedBy,
                'approved_by_name' => $this->userName($approvedBy),
            ],
            before: ['price' => $oldPrice],
            after: ['price' => $newPrice],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.06: Thay đổi công thức — phiên bản, nguyên liệu thay đổi (định lượng thập phân dạng chuỗi) và quyền dùng.
     *
     * @param  list<array{ingredient_id: int, name?: string, from?: string|null, to?: string|null, unit?: string}>  $ingredientChanges
     */
    public function recordRecipeChange(int $productId, int $version, array $ingredientChanges, string $authority, ?string $reason = null, ?int $approvedBy = null, ?int $branchId = null): int
    {
        $changes = array_map(fn (array $change): array => [
            'ingredient_id' => (int) $change['ingredient_id'],
            'name' => $change['name'] ?? null,
            'from' => isset($change['from']) ? (string) $change['from'] : null,
            'to' => isset($change['to']) ? (string) $change['to'] : null,
            'unit' => $change['unit'] ?? null,
        ], $ingredientChanges);

        return $this->write(
            action: 'recipe.updated',
            subjectType: 'product',
            subjectId: $productId,
            details: [
                'version' => $version,
                'authority' => $authority,
                'ingredient_changes' => $changes,
                'approved_by' => $approvedBy,
                'approved_by_name' => $this->userName($approvedBy),
            ],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.07: Giảm giá — giá trị, rule, lý do và người phê duyệt (khóa tương thích log cũ: from/to/type/value).
     */
    public function recordDiscount(int $orderId, int $previousAmount, int $discountAmount, string $type, int $value, string $reason, ?string $rule = null, ?int $approvedBy = null, ?int $branchId = null): int
    {
        if (! in_array($type, ['percent', 'amount'], true)) {
            throw new InvalidArgumentException('Kiểu giảm giá không hợp lệ.');
        }
        $this->requireReason($reason);

        return $this->write(
            action: 'order.discounted',
            subjectType: 'order',
            subjectId: $orderId,
            details: [
                'from' => $previousAmount,
                'to' => $discountAmount,
                'type' => $type,
                'value' => $value,
                'rule' => $rule,
                'approved_by' => $approvedBy,
                'approved_by_name' => $this->userName($approvedBy),
            ],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.08: Hủy món — item, trạng thái pha, lý do và hậu quả kho theo BR-03.
     */
    public function recordItemCancel(int $itemId, int $orderId, string $prepStatus, string $reason, ?int $approvedBy = null, ?int $branchId = null): int
    {
        $this->requireReason($reason);
        $beforePrep = in_array($prepStatus, ['pending', 'new', 'confirmed', 'queued'], true);

        return $this->write(
            action: 'item.cancelled',
            subjectType: 'order_item',
            subjectId: $itemId,
            details: [
                'order_id' => $orderId,
                'prep_status' => $prepStatus,
                'previous_status' => $prepStatus,
                'stock_effect' => $beforePrep ? 'release' : 'waste',
                'approved_by' => $approvedBy,
            ],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.09: Hủy đơn — trạng thái trước hủy và hậu quả tài chính (VND nguyên).
     */
    public function recordOrderCancel(int $orderId, string $previousStatus, int $paidAmount, int $refundRequired, string $reason, ?int $approvedBy = null, ?int $branchId = null): int
    {
        $this->requireReason($reason);

        return $this->write(
            action: 'order.cancelled',
            subjectType: 'order',
            subjectId: $orderId,
            details: [
                'previous_status' => $previousStatus,
                'financial_impact' => [
                    'paid_amount' => $paidAmount,
                    'refund_required' => $refundRequired,
                    'revenue_reversed' => $paidAmount > 0,
                ],
                'approved_by' => $approvedBy,
            ],
            before: ['status' => $previousStatus],
            after: ['status' => 'cancelled'],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.10: Hoàn tiền — refund, số tiền, phương thức và người duyệt.
     */
    public function recordRefund(int $orderId, int $refundId, int $amount, string $method, string $reason, ?int $approvedBy = null, ?int $branchId = null): int
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Số tiền hoàn phải lớn hơn 0.');
        }
        $this->requireReason($reason);

        return $this->write(
            action: 'order.refunded',
            subjectType: 'order',
            subjectId: $orderId,
            details: [
                'refund_id' => $refundId,
                'amount' => $amount,
                'method' => $method,
                'approved_by' => $approvedBy,
                'approved_by_name' => $this->userName($approvedBy),
            ],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.11: Điều chỉnh tồn kho — movement, lượng (DECIMAL(12,3) dạng chuỗi), lý do và người post.
     */
    public function recordStockAdjustment(int $movementId, int $ingredientId, string $quantity, string $movementType, string $reason, ?int $postedBy = null, ?int $branchId = null): int
    {
        if (! preg_match('/^-?\d{1,9}(\.\d{1,3})?$/', $quantity)) {
            throw new InvalidArgumentException('Số lượng điều chỉnh phải là số thập phân tối đa 3 chữ số lẻ.');
        }
        $this->requireReason($reason);
        $postedBy ??= Auth::guard('web')->id();

        return $this->write(
            action: 'stock.adjusted',
            subjectType: 'stock_movement',
            subjectId: $movementId,
            details: [
                'ingredient_id' => $ingredientId,
                'quantity' => $quantity,
                'movement_type' => $movementType,
                'posted_by' => $postedBy,
                'posted_by_name' => $this->userName($postedBy),
            ],
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.12: Thay đổi phân quyền — role/scope trước/sau và người cấp quyền.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordPermissionChange(string $targetType, int $targetId, array $before, array $after, ?string $reason = null, ?int $branchId = null): int
    {
        if (! in_array($targetType, ['role', 'user'], true)) {
            throw new InvalidArgumentException('Đối tượng phân quyền không hợp lệ.');
        }
        $grantedBy = Auth::guard('web')->id();
        $added = [];
        $removed = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key] ?? [];
            $new = $after[$key] ?? [];
            if (is_array($old) && is_array($new) && array_is_list($old) && array_is_list($new)) {
                $plus = array_values(array_diff($new, $old));
                $minus = array_values(array_diff($old, $new));
                if ($plus !== []) {
                    $added[$key] = $plus;
                }
                if ($minus !== []) {
                    $removed[$key] = $minus;
                }
            }
        }

        return $this->write(
            action: 'permission.changed',
            subjectType: $targetType,
            subjectId: $targetId,
            details: [
                'granted_by' => $grantedBy,
                'granted_by_name' => $this->userName($grantedBy),
                'added' => $added,
                'removed' => $removed,
            ],
            before: $before,
            after: $after,
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.13: Thay đổi thông tin tài chính — chứng từ, các trường thay đổi và lý do (bắt buộc).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordFinanceChange(string $documentType, int $documentId, ?string $documentCode, array $before, array $after, string $reason, ?int $branchId = null): ?int
    {
        $this->requireReason($reason);
        $changes = $this->changedFields($before, $after);
        if ($changes === []) {
            return null;
        }

        return $this->write(
            action: 'finance.changed',
            subjectType: $documentType,
            subjectId: $documentId,
            details: ['document_type' => $documentType, 'document_code' => $documentCode, 'changed_fields' => array_keys($changes)],
            before: array_map(fn (array $change): mixed => $change['from'], $changes),
            after: array_map(fn (array $change): mixed => $change['to'], $changes),
            reason: $reason,
            branchId: $branchId,
        );
    }

    /**
     * F04.14: Chỉ giữ trường cần thiết (danh sách cho trước hoặc trường vô hướng không kỹ thuật).
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function essentialSnapshot(array $data, array $fields = []): array
    {
        if ($fields !== []) {
            return array_intersect_key($data, array_flip($fields));
        }

        return array_filter(
            array_diff_key($data, array_flip(self::NOISE_FIELDS)),
            fn (mixed $value): bool => $value === null || is_scalar($value) || is_array($value),
        );
    }

    /**
     * So sánh trên dữ liệu gốc (trước khi che) để trường bí mật đổi giá trị vẫn được ghi nhận là "đã đổi".
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function changedFields(array $before, array $after): array
    {
        $changes = [];
        foreach (array_diff_key($after, array_flip(self::NOISE_FIELDS)) as $field => $newValue) {
            $oldValue = $before[$field] ?? null;
            if ($this->normalize($oldValue) !== $this->normalize($newValue)) {
                $changes[$field] = ['from' => $oldValue, 'to' => $newValue];
            }
        }

        return $changes;
    }

    private function normalize(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private function resourceAction(string $resourceType, string $verb): string
    {
        $type = Str::snake(trim($resourceType));
        if ($type === '' || ! preg_match('/^[a-z0-9_]+$/', $type)) {
            throw new InvalidArgumentException('Loại tài nguyên không hợp lệ.');
        }

        return $type.'.'.$verb;
    }

    private function requireReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Thao tác này bắt buộc nhập lý do.');
        }
    }

    private function userName(?int $userId): ?string
    {
        return $userId ? DB::table('users')->where('id', $userId)->value('name') : null;
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function write(
        string $action,
        string $subjectType,
        int $subjectId,
        array $details = [],
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?int $branchId = null,
        ?int $actorId = null,
        bool $allowGuestActor = false
    ): int {
        $requestId = $this->requestId();
        $details['request_id'] = $requestId;
        $actor = $actorId ?? ($allowGuestActor ? null : Auth::guard('web')->id());
        $branchId ??= $actor ? (DB::table('users')->where('id', $actor)->value('branch_id') ?: null) : null;

        if ($allowGuestActor && $actor === null) {
            // AuditService dùng người đang đăng nhập khi actorId = null; lần đăng nhập thất bại không có actor.
            return $this->writeWithoutActor($action, $subjectType, $subjectId, $details, $before, $after, $reason, $branchId);
        }

        return AuditService::record($action, $subjectType, $subjectId, $details, $before, $after, $reason, $branchId !== null ? (int) $branchId : null, $actor);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function writeWithoutActor(string $action, string $subjectType, int $subjectId, array $details, ?array $before, ?array $after, ?string $reason, mixed $branchId): int
    {
        $guard = Auth::guard('web');
        $current = $guard->user();
        if ($current === null) {
            return AuditService::record($action, $subjectType, $subjectId, $details, $before, $after, $reason, $branchId !== null ? (int) $branchId : null);
        }

        // Một phiên khác đang đăng nhập trên cùng trình duyệt: không gán lần đăng nhập sai cho người đó.
        $guard->forgetUser();
        try {
            return AuditService::record($action, $subjectType, $subjectId, $details, $before, $after, $reason, $branchId !== null ? (int) $branchId : null);
        } finally {
            $guard->setUser($current);
        }
    }
}
