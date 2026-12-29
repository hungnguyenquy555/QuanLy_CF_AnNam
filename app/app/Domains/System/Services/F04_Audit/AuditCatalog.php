<?php

namespace App\Domains\System\Services\F04_Audit;

use Illuminate\Database\Query\Builder;

/**
 * Danh mục nhóm thao tác, mức độ và nhãn tiếng Việt của nhật ký hoạt động (F04).
 * Mẫu dùng cú pháp LIKE của SQL (`%` = chuỗi bất kỳ); mẫu không có `%` so khớp chính xác.
 */
final class AuditCatalog
{
    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_LOW = 'low';

    /**
     * @var array<string, string>
     */
    public const SEVERITY_LABELS = [
        self::SEVERITY_HIGH => 'Cao',
        self::SEVERITY_MEDIUM => 'Trung bình',
        self::SEVERITY_LOW => 'Thấp',
    ];

    /**
     * @var array<string, array{label: string, patterns: list<string>, severity: string}>
     */
    public const CATEGORIES = [
        'login' => ['label' => 'Đăng nhập / xác thực', 'patterns' => ['auth.%', 'f01.%', 'user.password%', 'user.two_factor%'], 'severity' => self::SEVERITY_LOW],
        'create' => ['label' => 'Tạo dữ liệu', 'patterns' => ['%created%'], 'severity' => self::SEVERITY_LOW],
        'update' => ['label' => 'Sửa dữ liệu', 'patterns' => ['%updated'], 'severity' => self::SEVERITY_LOW],
        'delete' => ['label' => 'Xóa dữ liệu', 'patterns' => ['%deleted', '%removed'], 'severity' => self::SEVERITY_HIGH],
        'price' => ['label' => 'Thay đổi giá bán', 'patterns' => ['price.%', '%.price_changed', '%.channel_prices.%', '%.pricing_updated'], 'severity' => self::SEVERITY_HIGH],
        'recipe' => ['label' => 'Thay đổi công thức', 'patterns' => ['recipe.%', '%topping_recipe.%'], 'severity' => self::SEVERITY_MEDIUM],
        'discount' => ['label' => 'Giảm giá', 'patterns' => ['order.discounted', 'order.voucher_applied', 'e04.voucher.held', 'e04.voucher.recalculated', 'discount.%', 'e03.promotion.applied', 'e02.member_card.applied'], 'severity' => self::SEVERITY_MEDIUM],
        'item_cancel' => ['label' => 'Hủy món', 'patterns' => ['item.cancelled'], 'severity' => self::SEVERITY_MEDIUM],
        'order_cancel' => ['label' => 'Hủy đơn', 'patterns' => ['order.cancelled', 'order.web_cancelled'], 'severity' => self::SEVERITY_MEDIUM],
        'refund' => ['label' => 'Hoàn tiền', 'patterns' => ['%refund%'], 'severity' => self::SEVERITY_HIGH],
        'stock' => ['label' => 'Điều chỉnh tồn kho', 'patterns' => ['stock.%', 'stocktake.%', 'inventory.%'], 'severity' => self::SEVERITY_MEDIUM],
        'permission' => ['label' => 'Thay đổi phân quyền', 'patterns' => ['permission.%', 'rbac.%', 'role.%', 'user.role_changed', '%roles_assigned', '%permissions_updated'], 'severity' => self::SEVERITY_HIGH],
        'finance' => ['label' => 'Thông tin tài chính', 'patterns' => ['finance.%', 'cashbook.%', 'expense.%', 'income.%', 'debt.%', 'salary.%', 'fund.%', 'd07.%', 'd08.%', 'd09.%', 'd10.%', 'shift.cash_in', 'shift.cash_out'], 'severity' => self::SEVERITY_HIGH],
        'shift' => ['label' => 'Ca bán, két tiền', 'patterns' => ['shift.%'], 'severity' => self::SEVERITY_LOW],
        'staff' => ['label' => 'Nhân viên, lịch làm, chấm công', 'patterns' => ['user.%', 'd05.%', 'd06.%'], 'severity' => self::SEVERITY_LOW],
        'audit' => ['label' => 'Xuất / tra cứu nhật ký', 'patterns' => ['audit.%'], 'severity' => self::SEVERITY_HIGH],
    ];

    /**
     * Thao tác lẻ có mức độ riêng, ưu tiên hơn mức độ của nhóm.
     *
     * @var array<string, string>
     */
    private const ACTION_SEVERITY = [
        'auth.login_blocked' => self::SEVERITY_HIGH,
        'auth.login_failed' => self::SEVERITY_MEDIUM,
        'auth.two_factor_failed' => self::SEVERITY_MEDIUM,
    ];

    public static function label(string $action): string
    {
        return AuditNames::action($action);
    }

    /**
     * Nhóm đầu tiên khớp với mã thao tác (hoặc null nếu không thuộc nhóm nào).
     */
    public static function categoryOf(string $action): ?string
    {
        foreach (self::CATEGORIES as $code => $category) {
            foreach ($category['patterns'] as $pattern) {
                if (self::matches($pattern, $action)) {
                    return $code;
                }
            }
        }

        return null;
    }

    public static function severityOf(string $action): string
    {
        if (isset(self::ACTION_SEVERITY[$action])) {
            return self::ACTION_SEVERITY[$action];
        }
        foreach ([self::SEVERITY_HIGH, self::SEVERITY_MEDIUM] as $severity) {
            foreach (self::patternsForSeverity($severity) as $pattern) {
                if (self::matches($pattern, $action)) {
                    return $severity;
                }
            }
        }

        return self::SEVERITY_LOW;
    }

    /**
     * @return list<string>
     */
    public static function patternsForSeverity(string $severity): array
    {
        $patterns = [];
        foreach (self::CATEGORIES as $category) {
            if ($category['severity'] === $severity) {
                array_push($patterns, ...$category['patterns']);
            }
        }
        foreach (self::ACTION_SEVERITY as $action => $actionSeverity) {
            if ($actionSeverity === $severity) {
                $patterns[] = $action;
            }
        }

        return $patterns;
    }

    /**
     * Thêm điều kiện "cột khớp một trong các mẫu" vào truy vấn.
     *
     * @param  list<string>  $patterns
     */
    public static function whereMatchesAny(Builder $query, string $column, array $patterns): void
    {
        $query->where(function (Builder $inner) use ($column, $patterns): void {
            foreach ($patterns as $pattern) {
                if (str_contains($pattern, '%')) {
                    $inner->orWhere($column, 'like', $pattern);
                } else {
                    $inner->orWhere($column, $pattern);
                }
            }
        });
    }

    /**
     * Lọc theo mức độ, cùng quy tắc với severityOf().
     */
    public static function applySeverityFilter(Builder $query, string $column, string $severity): void
    {
        $high = self::patternsForSeverity(self::SEVERITY_HIGH);
        $medium = self::patternsForSeverity(self::SEVERITY_MEDIUM);

        if ($severity === self::SEVERITY_HIGH) {
            self::whereMatchesAny($query, $column, $high);

            return;
        }
        if ($severity === self::SEVERITY_MEDIUM) {
            self::whereMatchesAny($query, $column, $medium);
            $query->whereNot(fn (Builder $inner) => self::whereMatchesAny($inner, $column, self::withoutExplicit($high, self::SEVERITY_MEDIUM)));

            return;
        }
        $query->whereNot(fn (Builder $inner) => self::whereMatchesAny($inner, $column, array_merge($high, $medium)));
    }

    /**
     * Bỏ các mã thao tác được gán riêng mức độ $keep khỏi danh sách mẫu cấp cao hơn.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private static function withoutExplicit(array $patterns, string $keep): array
    {
        $explicit = array_keys(array_filter(self::ACTION_SEVERITY, fn (string $severity): bool => $severity === $keep));

        return array_values(array_diff($patterns, $explicit));
    }

    private static function matches(string $pattern, string $action): bool
    {
        if (! str_contains($pattern, '%')) {
            return strcasecmp($pattern, $action) === 0;
        }
        $regex = '/^'.str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')).'$/i';

        return (bool) preg_match($regex, $action);
    }
}
