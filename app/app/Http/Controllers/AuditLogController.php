<?php

namespace App\Http\Controllers;

use App\Domains\System\Services\F04_Audit\AuditCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    /**
     * Names of the actions recorded by the older screens. AuditNames adds the others.
     *
     * @var array<string, string>
     */
    public const ACTION_LABELS = [
        'auth.login' => 'Đăng nhập',
        'auth.logout' => 'Đăng xuất',
        'auth.login_failed' => 'Đăng nhập sai',
        'auth.login_blocked' => 'Đăng nhập tài khoản bị khóa',
        'auth.two_factor_failed' => 'Nhập sai mã 2 lớp',
        'auth.recovery_code_used' => 'Dùng mã khôi phục',
        'user.two_factor_enabled' => 'Bật xác thực 2 lớp',
        'user.two_factor_disabled' => 'Tắt xác thực 2 lớp',
        'user.password_changed' => 'Đổi mật khẩu',
        'order.paid' => 'Thu tiền',
        'batch.created_at_counter' => 'Gọi món tại quầy',
        'item.preparing' => 'Bắt đầu pha',
        'item.ready' => 'Pha xong',
        'item.served' => 'Giao món',
        'table.closed_empty' => 'Giải phóng bàn',
        'user.created' => 'Tạo nhân viên',
        'user.locked' => 'Khóa tài khoản',
        'user.unlocked' => 'Mở khóa tài khoản',
        'user.role_changed' => 'Đổi vai trò',
        'user.password_reset' => 'Cấp lại mật khẩu',
        'shift.cash_in' => 'Nộp tiền vào két',
        'shift.cash_out' => 'Chi từ két',
        'recipe.updated' => 'Sửa công thức',
        'order.discounted' => 'Giảm giá đơn',
        'order.refunded' => 'Hoàn tiền',
        'order.takeaway_created' => 'Tạo đơn mang đi',
        'item.cancelled' => 'Hủy món',
        'batch.confirmed' => 'Xác nhận lượt gọi',
        'batch.rejected' => 'Từ chối lượt gọi',
        'shift.opened' => 'Mở ca',
        'shift.closed' => 'Chốt ca',
        'table.transferred' => 'Chuyển bàn',
        'table.merged' => 'Gộp bàn',
        'product.updated' => 'Sửa món',
        'product_size.updated' => 'Sửa size',
        'product_topping.updated' => 'Sửa topping',
        'settings.updated' => 'Sửa cấu hình quán',
        'settings.brand_updated' => 'Đổi logo, màu của quán',
        'system.installed' => 'Cài phần mềm cho quán',
        'stock.purchased' => 'Nhập hàng',
        'stock.waste' => 'Ghi hao hụt',
        'stock.stocktake' => 'Kiểm kê',
        'report.exported' => 'Xuất báo cáo',
        'order.web_created' => 'Khách đặt món trên website',
        'order.web_cancelled' => 'Khách hủy đơn trên website',
        'reservation.requested' => 'Khách đặt bàn',
        'reservation.changed' => 'Khách đổi lịch đặt bàn',
        'reservation.details_changed' => 'Khách sửa thông tin đặt bàn',
        'reservation.cancelled' => 'Hủy đặt bàn',
        'reservation.confirmed' => 'Xác nhận đặt bàn',
        'reservation.rejected' => 'Từ chối đặt bàn',
        'reservation.arrived' => 'Khách đặt bàn đã đến',
        'reservation.no_show' => 'Khách đặt bàn không đến',
        'customer.consent' => 'Khách đổi lựa chọn nhận tin',
        'customer.deleted' => 'Khách xóa tài khoản',
        'website.content_updated' => 'Sửa nội dung website',
        'website.photo_added' => 'Thêm ảnh website',
        'website.photo_moved' => 'Đổi chỗ ảnh website',
        'website.photo_updated' => 'Sửa ảnh website',
        'website.photo_removed' => 'Xóa ảnh website',
        'website.post_created' => 'Đăng bài trên website',
        'website.post_updated' => 'Sửa bài trên website',
        'website.post_deleted' => 'Xóa bài trên website',
        'review.approved' => 'Duyệt đánh giá',
        'review.hidden' => 'Ẩn đánh giá',
        'contact.handled' => 'Xử lý tin nhắn liên hệ',
    ];

    /**
     * Searchable, newest-first list of everything staff did.
     */
    public function index(Request $request): View
    {
        $this->role(['owner']);
        $this->permission('audit.view');
        $filters = $request->validate([
            'user_id' => 'nullable|integer',
            'group' => ['nullable', Rule::in(array_keys(AuditCatalog::CATEGORIES))],
            'action' => 'nullable|string|max:80',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $logs = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->when($filters['user_id'] ?? null, fn ($query, $userId) => $query->where('a.user_id', $userId))
            ->when($filters['group'] ?? null, fn ($query, $group) => AuditCatalog::whereMatchesAny($query, 'a.action', AuditCatalog::CATEGORIES[$group]['patterns']))
            ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('a.action', 'like', str_replace(['%', '_'], ['\%', '\_'], $action).'%'))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('a.created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('a.created_at', '<=', $to.' 23:59:59'))
            ->select('a.*', 'u.name as user_name', 'u.role as user_role')
            ->orderByDesc('a.id')->paginate(50)->withQueryString();
        $users = DB::table('users')->orderBy('name')->get(['id', 'name']);
        $groups = array_column(AuditCatalog::CATEGORIES, 'label');
        $groups = array_combine(array_keys(AuditCatalog::CATEGORIES), $groups);

        return view('admin.audit-logs', compact('logs', 'users', 'groups', 'filters'));
    }
}
