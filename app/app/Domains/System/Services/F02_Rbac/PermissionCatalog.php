<?php

namespace App\Domains\System\Services\F02_Rbac;

/**
 * Danh mục quyền chuẩn của hệ thống, nhóm theo hạng mục SRS F02.06..F02.20.
 * Mọi mã quyền ở đây được ghi tường minh vào role_permissions khi lưu ma trận, nên ma trận đã lưu
 * luôn ghi đè mặc định của RbacService (deny mặc định cho quyền bị bỏ chọn).
 */
final class PermissionCatalog
{
    /**
     * @var array<string, array{label: string, permissions: array<string, string>}>
     */
    public const GROUPS = [
        'F02.06' => ['label' => 'Xem dữ liệu', 'permissions' => [
            'orders.view' => 'Xem đơn hàng',
            'catalog.view' => 'Xem thực đơn, danh mục',
            'inventory.view' => 'Xem tồn kho',
            'hr.view' => 'Xem hồ sơ nhân sự',
            'shifts.view' => 'Xem ca bán của mọi người',
            'audit.view' => 'Xem nhật ký hệ thống',
        ]],
        'F02.07' => ['label' => 'Tạo dữ liệu', 'permissions' => [
            'orders.create' => 'Tạo đơn, gọi thêm món',
            'orders.pay' => 'Thu tiền',
            'tables.manage' => 'Mở/chuyển/gộp bàn',
            'kitchen.operate' => 'Vận hành màn pha chế',
            'kitchen.serve' => 'Báo đã phục vụ món',
            'shifts.own' => 'Mở/đóng ca của mình',
        ]],
        'F02.08' => ['label' => 'Chỉnh sửa dữ liệu', 'permissions' => [
            'catalog.edit' => 'Sửa thực đơn, món, topping',
            'inventory.manage' => 'Quản lý kho',
            'purchasing.manage' => 'Mua hàng, nhập hàng',
            'suppliers.manage' => 'Quản lý nhà cung cấp',
            'finance.manage' => 'Thu chi, sổ quỹ',
            'debts.manage' => 'Công nợ',
            'payroll.manage' => 'Tiền lương',
            'cms.manage' => 'Nội dung website',
            'seo.manage' => 'SEO',
            'promotions.manage' => 'Khuyến mãi',
            'vouchers.manage' => 'Voucher',
            'campaigns.manage' => 'Chiến dịch marketing',
            'users.manage' => 'Quản lý tài khoản nhân viên',
            'settings.manage' => 'Cấu hình hệ thống',
        ]],
        'F02.09' => ['label' => 'Xóa dữ liệu được phép', 'permissions' => [
            'catalog.delete' => 'Xóa danh mục/món chưa phát sinh giao dịch',
        ]],
        'F02.10' => ['label' => 'Phê duyệt', 'permissions' => [
            'shifts.approve' => 'Duyệt chốt ca, chênh lệch két',
            'purchasing.approve' => 'Duyệt đơn mua hàng',
        ]],
        'F02.11' => ['label' => 'Xuất báo cáo', 'permissions' => [
            'reports.export' => 'Xuất báo cáo ra file',
        ]],
        'F02.13' => ['label' => 'Xem doanh thu', 'permissions' => [
            'reports.view' => 'Xem doanh thu toàn quán',
            'reports.own_shift' => 'Chỉ xem doanh thu ca mình',
        ]],
        'F02.14' => ['label' => 'Xem lợi nhuận', 'permissions' => [
            'reports.profit' => 'Xem lợi nhuận, chi phí',
            'inventory.cost_view' => 'Xem giá vốn',
        ]],
        'F02.15' => ['label' => 'Giảm giá', 'permissions' => [
            'orders.discount' => 'Giảm giá trong ngưỡng',
            'orders.discount_approve' => 'Duyệt giảm giá vượt ngưỡng',
        ]],
        'F02.16' => ['label' => 'Hủy đơn', 'permissions' => [
            'orders.cancel' => 'Hủy món/đơn chưa pha',
            'orders.cancel_after_prep' => 'Hủy món đã bắt đầu pha (ghi hao hụt)',
        ]],
        'F02.17' => ['label' => 'Hoàn tiền', 'permissions' => [
            'orders.refund' => 'Hoàn tiền trong hạn mức',
            'refunds.approve' => 'Duyệt hoàn tiền vượt hạn mức',
        ]],
        'F02.18' => ['label' => 'Điều chỉnh kho', 'permissions' => [
            'inventory.adjust_create' => 'Tạo phiếu điều chỉnh kho',
            'inventory.adjust_approve' => 'Duyệt phiếu điều chỉnh kho',
            'inventory.adjust_post' => 'Ghi sổ (post) phiếu kho',
        ]],
        'F02.19' => ['label' => 'Xem công thức pha chế', 'permissions' => [
            'recipes.instructions' => 'Xem hướng dẫn pha chế',
            'recipes.quantities' => 'Xem định lượng nguyên liệu',
        ]],
        'F02.20' => ['label' => 'Thông tin khách hàng', 'permissions' => [
            'crm.lookup' => 'Tra cứu khách theo SĐT tại quầy',
            'crm.view' => 'Xem hồ sơ khách hàng',
            'crm.edit' => 'Sửa hồ sơ khách hàng',
            'crm.export' => 'Xuất danh sách khách hàng',
            'crm.merge' => 'Hợp nhất hồ sơ trùng',
            'crm.privacy' => 'Xử lý yêu cầu quyền riêng tư',
        ]],
        'F02.01' => ['label' => 'Quản trị phân quyền', 'permissions' => [
            'roles.manage' => 'Quản lý vai trò và phân quyền',
        ]],
    ];

    /**
     * Quyền chỉ chủ quán được cấp hoặc thu hồi (chống leo thang đặc quyền).
     */
    public const OWNER_ONLY = ['roles.manage', 'users.manage', 'settings.manage'];

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        $all = [];
        foreach (self::GROUPS as $group) {
            $all += $group['permissions'];
        }

        return $all;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    public static function exists(string $permission): bool
    {
        return array_key_exists($permission, self::all());
    }
}
