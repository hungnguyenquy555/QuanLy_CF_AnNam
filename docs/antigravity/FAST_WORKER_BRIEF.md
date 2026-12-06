# Brief chung cho Fast-Worker (bắt buộc đọc trước khi code)

## Công cụ
- KHÔNG gọi `run_command`. Chief chạy `php artisan test` và sửa lỗi sau khi bạn xong.
- Vì không chạy được test, hãy đọc kỹ code thật trước khi dùng: `app/app/Domains/Shared/*.php`, `docs/erd-contract.md`, và một module mẫu đã xanh (ví dụ `app/app/Domains/Management/Controllers/D01_CategoryController.php`, `app/tests/Feature/D01/CategoryManagementTest.php`, `docs/routes-proposals/D01.php`).
- PHP CLI không có GD: KHÔNG dùng `UploadedFile::fake()->image()`. Dùng `UploadedFile::fake()->createWithContent('a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))`.

## Kiến trúc
- Controller: `App\Domains\<Website|Pos|Operations|Management|System>\Controllers\<MÃ>_<Tên>Controller` kế thừa `App\Domains\Shared\DomainController`.
- Service: `App\Domains\<...>\Services\<MÃ>_<Tên>\*.php`.
- Dùng dịch vụ Shared: `MoneyService`, `InventoryService`, `PaymentService`, `IdempotencyService`, `AuditService`, `RbacService`, `DocumentSequenceService`, `OutboxService`. Không tự viết lại logic tiền/kho/audit/idempotency.
- Route đặt trong `docs/routes-proposals/<MÃ>.php`:
  - Phân hệ B, C, D: file đã được bọc sẵn `['web','auth:web',EnsureOwnerTwoFactor]`; chỉ cần `Route::prefix('pos/b0x')->name('b0x.')->group(...)` (tương ứng `ops/c0x`, `mgmt/d0x`).
  - Phân hệ A, E, F: KHÔNG được bọc sẵn; tự bọc `Route::middleware(['web'])` cho route công khai và `Route::middleware(['web','auth:web',\App\Http\Middleware\EnsureOwnerTwoFactor::class])` cho route nội bộ. Prefix `web/a0x`, `sys/e0x`, `sys/f0x`.
  - Tuyệt đối không trùng URI hoặc tên route đã có trong `app/routes/web.php`.
- View: `@extends('layouts.metis')` + `@section('title', ...)` + `@section('content')` cho màn nhân viên; `@extends('layouts.site')` cho website khách. Tiếng Việt. Layout metis cần biến `$shop` — đã được share toàn cục, không cần truyền.
- Trong test, khi `assertSee` chuỗi chứa `&`, `<`, `>` hoặc dấu nháy, truyền tham số thứ hai `false` hoặc tránh các ký tự đó.
- Request web (không JSON) bị lỗi 409/422 sẽ được chuyển thành redirect `back()->withErrors(...)`; muốn kiểm mã 409/422 trong test thì dùng `postJson`/`getJson`.

## Nghiệp vụ bắt buộc
- Tiền VND là `int` (BIGINT). Cấm float/double. Giá tính ở server.
- Kho: milli-units qua `InventoryService`; confirm→reserve, bắt đầu pha→consume đúng 1 lần, hủy trước pha→release, hủy sau pha→`classifyCancelledAfterPrep` (không cộng lại tồn).
- Không xóa cứng đơn đã xác nhận, phiếu kho đã post, ca đã chốt, audit log, điểm loyalty. Điều chỉnh bằng chứng từ bù/đảo.
- Thao tác ghi tiền/kho/đơn: `IdempotencyService::run(...)` hoặc kiểm `request_key` trong `DB::transaction()`.
- Quyền kiểm ở server; vai trò không đủ quyền → 403. Ghi `AuditService::record(...)` cho thao tác quan trọng.
- Không dữ liệu giả; trống thì hiện "Chưa có dữ liệu".

## Khi xong
- Feature test trong `app/tests/Feature/<MÃ>/`: mỗi nhóm chức năng ≥ 1 test, có test 403 và test idempotency nếu module ghi tiền/kho/đơn. Dùng `RefreshDatabase`, `User::factory()->create(['role' => ...])`.
- Viết `docs/reports/<MÃ>.md` theo `docs/antigravity/MAU_BAO_CAO.md`.
- Trả lời ngắn: danh sách file đã tạo.
