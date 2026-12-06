<?php

use App\Domains\Management\Controllers\D06_AttendanceController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D06 — Quản lý lịch làm việc và chấm công (D06.01..D06.23).
// Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].

Route::prefix('mgmt/d06')->name('d06.')->group(function (): void {
    // Màn hình lịch làm việc & chấm công nhanh
    Route::get('/', [D06_AttendanceController::class, 'index'])->name('index');

    // Quản lý mẫu ca làm việc (tách biệt với cash_shifts)
    Route::get('/shifts', [D06_AttendanceController::class, 'shifts'])->name('shifts');
    Route::post('/shifts', [D06_AttendanceController::class, 'storeShift'])->name('shifts.store');
    Route::match(['post', 'put', 'patch'], '/shifts/{id}', [D06_AttendanceController::class, 'updateShift'])->whereNumber('id')->name('shifts.update');
    Route::post('/shifts/{id}/toggle', [D06_AttendanceController::class, 'toggleShift'])->whereNumber('id')->name('shifts.toggle');

    // Phân ca, sao chép lịch, xuất bản nháp, tự đăng ký ca
    Route::post('/schedules', [D06_AttendanceController::class, 'assignSchedule'])->name('schedules.assign');
    Route::post('/schedules/copy', [D06_AttendanceController::class, 'copySchedule'])->name('schedules.copy');
    Route::post('/schedules/publish', [D06_AttendanceController::class, 'publishSchedules'])->name('schedules.publish');
    Route::post('/schedules/register', [D06_AttendanceController::class, 'registerShift'])->name('schedules.register');
    Route::post('/schedules/{id}/approve', [D06_AttendanceController::class, 'approveSchedule'])->whereNumber('id')->name('schedules.approve');
    Route::post('/schedules/{id}/cancel', [D06_AttendanceController::class, 'cancelSchedule'])->whereNumber('id')->name('schedules.cancel');
    Route::post('/schedules/{id}/absent', [D06_AttendanceController::class, 'markScheduleAbsent'])->whereNumber('id')->name('schedules.absent');

    // Yêu cầu đổi ca, nghỉ phép, điều chỉnh chấm công
    Route::get('/requests', [D06_AttendanceController::class, 'requests'])->name('requests');
    Route::post('/swaps', [D06_AttendanceController::class, 'requestSwap'])->name('swaps.store');
    Route::post('/swaps/{id}/review', [D06_AttendanceController::class, 'reviewSwap'])->whereNumber('id')->name('swaps.review');
    Route::post('/leaves', [D06_AttendanceController::class, 'requestLeave'])->name('leaves.store');
    Route::post('/leaves/{id}/review', [D06_AttendanceController::class, 'reviewLeave'])->whereNumber('id')->name('leaves.review');

    // Chấm công vào/ra, tăng ca, vắng mặt, điều chỉnh
    Route::post('/attendance/check-in', [D06_AttendanceController::class, 'checkIn'])->name('attendance.check-in');
    Route::post('/attendance/check-out', [D06_AttendanceController::class, 'checkOut'])->name('attendance.check-out');
    Route::post('/attendance/mark-absent', [D06_AttendanceController::class, 'markAbsentByDate'])->name('attendance.mark-absent');
    Route::post('/attendance/adjustments', [D06_AttendanceController::class, 'requestAdjustment'])->name('attendance.adjustments.store');
    Route::post('/attendance/adjustments/{id}/review', [D06_AttendanceController::class, 'reviewAdjustment'])->whereNumber('id')->name('attendance.adjustments.review');
    Route::post('/attendance/{id}/overtime/confirm', [D06_AttendanceController::class, 'confirmOvertime'])->whereNumber('id')->name('attendance.overtime.confirm');

    // Tổng hợp giờ công & xuất CSV bảng chấm công
    Route::get('/summary', [D06_AttendanceController::class, 'summary'])->name('summary');
    Route::get('/summary/export', [D06_AttendanceController::class, 'exportSummary'])->name('summary.export');
});
