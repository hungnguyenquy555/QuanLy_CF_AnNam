<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    /**
     * Readable names for the most common audit actions; anything else shows its raw code.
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
        'stock.purchased' => 'Nhập hàng',
        'stock.waste' => 'Ghi hao hụt',
        'stock.stocktake' => 'Kiểm kê',
        'report.exported' => 'Xuất báo cáo',
    ];

    /**
     * Searchable, newest-first list of everything staff did.
     */
    public function index(Request $request): View
    {
        $this->role(['owner']);
        $filters = $request->validate([
            'user_id' => 'nullable|integer',
            'action' => 'nullable|string|max:80',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $logs = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->when($filters['user_id'] ?? null, fn ($query, $userId) => $query->where('a.user_id', $userId))
            ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('a.action', 'like', str_replace(['%', '_'], ['\%', '\_'], $action).'%'))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('a.created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('a.created_at', '<=', $to.' 23:59:59'))
            ->select('a.*', 'u.name as user_name', 'u.role as user_role')
            ->orderByDesc('a.id')->paginate(50)->withQueryString();
        $users = DB::table('users')->orderBy('name')->get(['id', 'name']);
        $actionGroups = DB::table('audit_logs')->distinct()->orderBy('action')->pluck('action')
            ->map(fn (string $action) => explode('.', $action)[0])->unique()->values();

        return view('admin.audit-logs', compact('logs', 'users', 'actionGroups', 'filters'));
    }
}
