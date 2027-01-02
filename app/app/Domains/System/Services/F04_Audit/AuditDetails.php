<?php

namespace App\Domains\System\Services\F04_Audit;

use App\Support\StaffRoles;
use App\Support\VnDate;

/**
 * What the activity log noted about an action, in words the owner reads: "Khách đưa: 50.000 ₫ · Tiền thối: 25.000 ₫".
 *
 * A field without a name here is still shown, under the name it is stored with, so nothing in the log goes unseen.
 */
final class AuditDetails
{
    /** @var array<string, string> */
    private const LABELS = [
        'active' => 'Đang dùng',
        'address' => 'Địa chỉ',
        'amount' => 'Số tiền',
        'attendance_qr_seconds' => 'Mã chấm công đổi sau (giây)',
        'bank_account_name' => 'Chủ tài khoản',
        'bank_account_number' => 'Số tài khoản',
        'bank_bin' => 'Mã ngân hàng',
        'bank_name' => 'Ngân hàng',
        'brand_accent' => 'Màu nhấn',
        'brand_color' => 'Màu chính',
        'brand_favicon' => 'Biểu tượng trình duyệt',
        'brand_logo' => 'Logo',
        'brand_logo_light' => 'Logo sáng cho nền đậm',
        'brand_short_name' => 'Tên ngắn',
        'break_minutes' => 'Nghỉ giữa ca',
        'capacity' => 'Số ghế',
        'cash_in' => 'Bỏ thêm vào két',
        'cash_out' => 'Chi từ két',
        'cash_refunds' => 'Hoàn tiền mặt',
        'cash_sales' => 'Thu tiền mặt',
        'change' => 'Tiền thối',
        'change_milli' => 'Số lượng thay đổi',
        'channel' => 'Kênh bán',
        'check_in_at' => 'Giờ vào',
        'check_out_at' => 'Giờ ra',
        'cod_received' => 'Tiền thu hộ',
        'code' => 'Mã',
        'counted' => 'Đếm được',
        'customer_id' => 'Khách',
        'demo' => 'Đăng nhập thử',
        'description' => 'Mô tả',
        'device' => 'Thiết bị',
        'difference' => 'Chênh lệch',
        'early_leave_minutes' => 'Về sớm',
        'email' => 'Email',
        'expected' => 'Phải có trong két',
        'file' => 'Tệp',
        'from_order_id' => 'Từ đơn',
        'gross_minutes' => 'Tổng thời gian',
        'group' => 'Nhóm',
        'image_path' => 'Ảnh',
        'ingredient_id' => 'Nguyên liệu',
        'into_order_id' => 'Vào đơn',
        'into_table_id' => 'Vào bàn',
        'ip' => 'Địa chỉ mạng',
        'items' => 'Số món',
        'kind' => 'Loại',
        'late_minutes' => 'Đi muộn',
        'lines' => 'Số dòng món',
        'member_card_id' => 'Thẻ thành viên',
        'method' => 'Cách trả',
        'movement_id' => 'Phiếu két',
        'name' => 'Tên',
        'net_minutes' => 'Thời gian làm',
        'note' => 'Ghi chú',
        'opening' => 'Tiền đầu ca',
        'opening_cash' => 'Tiền đầu ca',
        'order_batch_id' => 'Lượt gọi',
        'order_id' => 'Đơn',
        'overtime_minutes' => 'Làm thêm',
        'overtime_status' => 'Duyệt làm thêm',
        'payment_id' => 'Lần thu',
        'payments_count' => 'Số lần thu',
        'phone' => 'Điện thoại',
        'pickup_number' => 'Số chờ',
        'previous_status' => 'Trước đó',
        'price' => 'Giá',
        'product_id' => 'Món',
        'product_size_id' => 'Size',
        'products' => 'Số món',
        'published' => 'Đang hiện',
        'reason' => 'Lý do',
        'refund_id' => 'Phiếu hoàn',
        'remaining' => 'Còn lại',
        'revenue_adjustment' => 'Giảm doanh thu',
        'role' => 'Vai trò',
        'schedule_id' => 'Lịch làm',
        'session_id' => 'Lượt ngồi bàn',
        'shop_address' => 'Địa chỉ quán',
        'shop_phone' => 'Điện thoại quán',
        'sku' => 'Mã món',
        'sort_order' => 'Thứ tự',
        'source_role' => 'Chép quyền từ',
        'status' => 'Trạng thái',
        'stock_released' => 'Trả nguyên liệu về kho',
        'subtotal' => 'Tạm tính',
        'table_id' => 'Bàn',
        'table_ids' => 'Ghép với bàn',
        'tendered' => 'Khách đưa',
        'title' => 'Tiêu đề',
        'to_table_id' => 'Sang bàn',
        'tolerance_minutes' => 'Được phép muộn',
        'total' => 'Tổng tiền',
        'transfer_refunds' => 'Hoàn chuyển khoản',
        'transfer_sales' => 'Thu chuyển khoản',
        'two_factor' => 'Xác thực 2 lớp',
        'type' => 'Loại',
        'unit' => 'Đơn vị',
        'use_id' => 'Lần dùng thẻ',
        'user_id' => 'Nhân viên',
        'value' => 'Mức giảm',
        'values' => 'Lựa chọn',
        'via' => 'Làm từ',
        'work_date' => 'Ngày làm',
    ];

    /** Fields stored in whole dong. */
    private const MONEY = [
        'amount', 'cash_in', 'cash_out', 'cash_refunds', 'cash_sales', 'change', 'cod_received', 'counted', 'difference',
        'expected', 'opening', 'opening_cash', 'price', 'revenue_adjustment', 'subtotal', 'tendered', 'total',
        'transfer_refunds', 'transfer_sales',
    ];

    /** @var array<string, array<string, string>> */
    private const VALUES = [
        'channel' => ['dine_in' => 'Tại bàn', 'takeaway' => 'Mang đi', 'delivery' => 'Giao hàng', 'pos' => 'Tại quầy', 'qr' => 'Mã QR', 'web' => 'Website'],
        'method' => ['cash' => 'Tiền mặt', 'transfer' => 'Chuyển khoản', 'card' => 'Thẻ', 'wallet' => 'Ví điện tử'],
        'overtime_status' => ['none' => 'không có', 'pending' => 'chờ duyệt', 'approved' => 'đã duyệt', 'rejected' => 'không duyệt'],
        'previous_status' => ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Đã pha xong', 'served' => 'Đã giao'],
        'type' => ['percent' => 'Theo phần trăm', 'amount' => 'Theo số tiền', 'fixed' => 'Theo số tiền'],
        'via' => ['console' => 'máy chủ', 'email' => 'email', 'web' => 'trang web'],
    ];

    /**
     * @param  array<array-key, mixed>|null  $details
     */
    public static function text(string $action, ?array $details): string
    {
        $details ??= [];
        $changes = is_array($details['changes'] ?? null) ? $details['changes'] : [];
        unset($details['changes']);
        $parts = [];
        if (array_key_exists('from', $details) && array_key_exists('to', $details)) {
            $kind = match (true) {
                str_ends_with($action, 'role_changed') => 'role',
                str_ends_with($action, 'recipe.updated') => 'change_milli',
                str_ends_with($action, 'discounted') => 'amount',
                default => 'to',
            };
            $parts[] = 'Đổi: '.self::value($kind, $details['from']).' → '.self::value($kind, $details['to']);
            unset($details['from'], $details['to']);
        }
        if (($details['type'] ?? null) === 'percent' && is_numeric($details['value'] ?? null)) {
            $details['value'] .= '%';
        }

        foreach ([$details, $changes] as $fields) {
            foreach ($fields as $field => $value) {
                if ($value !== null && $value !== '' && $value !== []) {
                    $parts[] = self::label((string) $field).self::value((string) $field, $value);
                }
            }
        }

        return implode(' · ', $parts);
    }

    private static function label(string $field): string
    {
        return ctype_digit($field) ? '' : (self::LABELS[$field] ?? $field).': ';
    }

    private static function value(string $field, mixed $value): string
    {
        if (is_array($value)) {
            return self::group($field, $value);
        }
        if ($value === null || $value === '') {
            return 'trống';
        }
        if (is_bool($value)) {
            return $value ? 'có' : 'không';
        }

        return match (true) {
            isset(self::VALUES[$field][$value]) => self::VALUES[$field][$value],
            in_array($field, ['role', 'source_role'], true) => StaffRoles::label((string) $value),
            ! is_numeric($value) => VnDate::show($value),
            in_array($field, self::MONEY, true) => number_format((float) $value, 0, ',', '.').' ₫',
            str_ends_with($field, '_milli') => rtrim(rtrim(number_format((float) $value / 1000, 3, ',', '.'), '0'), ','),
            str_ends_with($field, '_minutes') => $value.' phút',
            str_ends_with($field, '_id'), str_ends_with($field, '_ids') => '#'.$value,
            default => (string) $value,
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private static function group(string $field, array $values): string
    {
        if (array_key_exists('from', $values) && array_key_exists('to', $values)) {
            return $field === 'image_path' ? 'đã đổi' : self::value($field, $values['from']).' → '.self::value($field, $values['to']);
        }
        if (array_is_list($values)) {
            return in_array($field, ['items', 'products'], true) ? (string) count($values)
                : implode(', ', array_map(fn (mixed $value): string => self::value($field, $value), $values));
        }

        return implode(', ', array_map(fn (int|string $key, mixed $value): string => self::label((string) $key).self::value((string) $key, $value), array_keys($values), $values));
    }
}
