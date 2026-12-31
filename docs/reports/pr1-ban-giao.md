# PR 1 — Bán được cho quán khác: thương hiệu, cài mới, bản demo sạch, gói giao

Nhánh `feat/pr1-white-label`, làm ngày 31/12/2026 từ `main` `89b4617`. Không migration mới, không thêm thư viện, không đổi quy tắc tiền, kho, nhật ký.

## Đã có

| Việc | Ở đâu |
|---|---|
| Đổi tên, tên ngắn, logo, biểu tượng, hai màu trong Cài đặt; mọi khung trang đổi theo | `Support/Brand.php`, `BrandController`, `partials/brand-head.blade.php`, `admin/partials/brand-card.blade.php`, `public/brand.css` |
| Tên phần mềm, bản, số hỗ trợ của bên bán (cuối trang Cài đặt) | `config/product.php` |
| Cài quán mới: hỏi vài câu, tạo khóa, dữ liệu trống, tài khoản chủ quán | `cafe:install`; `chay-web.bat` tự gọi khi chưa có `app/.env` |
| Quán giả "Cà phê Mẫu" cho khách xem | `cafe:make-clean-demo`, `cafe:open-demo`, `mo-ban-demo.bat` |
| Đóng gói bản giao theo danh sách được phép | `cafe:package`, `Support/HandoverPackage.php` |
| Bản sao lưu mới tên `sao-luu-*`; bản `an-nam-*` cũ vẫn mở được | `Support/BackupVault.php` |
| Hướng dẫn cho người bán | `docs/ban-giao.md` |

## Kiểm tra (31/12/2026, lúc 18:53)

- 682 bài thử: 668 đạt, 13 bỏ qua (máy tắt `gd`), 1 hỏng.
- Bài hỏng: `D11DepreciationDisposalTest::test_disposal_records_book_value...`. Nhánh này không sửa bài thử đó hay phần tài sản. Bài thử lùi 30 tháng từ ngày 31/12, ra 01/07/2024 (tháng 6 không có ngày 31) nên đếm dư một tháng; chạy với đồng hồ ngày 30/12 thì đạt. Phần mềm tính đúng. Cách sửa: `subMonthsNoOverflow`.
- **Cập nhật 31/12/2026 (chốt sạch PR 1):**
  - Đã đổi 3 chỗ `subMonths(...)` sang `subMonthsNoOverflow(...)` trong `tests/Feature/D11/D11DepreciationDisposalTest.php`.
  - Đã thêm kiểm tra `databaseReady()` trong `app/Support/ShopMailbox.php` để không ghi cảnh báo lặp `Shop mailbox unavailable` khi chưa có tệp SQLite (CLI/bản mới chưa cài); kiểm chứng bằng `php artisan --version` số dòng cảnh báo giữ nguyên `19`.
  - Chạy lại nhóm test trọng tâm (`D11DepreciationDisposalTest`, `ConfigureCafeMailTest`, `TwoFactorEmailOnlyTest`, `F05/`, `F09/`) với `.php-ini` có `gd`: **33/33 đạt** (7.098 assertions, `20.9s`).
- Gói thật (30,6 MB) giải nén ra thư mục mới, cài bằng cửa sổ thật, tên quán và mật khẩu có dấu. Đăng nhập thật: sai mật khẩu bị từ chối, đúng thì vào và bị yêu cầu bật mã 2 lớp. Soát từng tệp: không có `.env`, dữ liệu, bản sao lưu, `docs/`, ảnh `provided-*`.
- Mở 175 địa chỉ bằng quyền chủ quán ở quán mới cài và ở quán mẫu: không trang nào lỗi, không còn chữ "An Nam".
- Quán mẫu 60 ngày: 28 món, 6 nhân viên, 40 khách, 862 đơn. Dựng mất 50 giây bằng `scripts/mo-ban-demo.ps1` (bỏ phần tự mở trình duyệt); đã thử đổi logo và màu trên đó.

## Lỗi tìm thấy lúc thử và đã sửa

- Ảnh gửi lên quán mẫu rơi vào kho ảnh của thư mục cài đặt, vì PHP không đưa `LARAVEL_STORAGE_PATH` tới Laravel khi chạy web. Có bài thử qua web thật.
- `/storage::$INDEX_ALLOCATION/...` đọc được ảnh của quán thật qua quán mẫu. Có bài thử với 14 cách viết địa chỉ.
- Cửa sổ Windows làm hỏng chữ có dấu khi cài ("Quán M?c Th?"). Lệnh cài nay đọc qua PowerShell.

## Bài thử cũ đã chỉnh

`CafeFlowTest` (địa chỉ tài khoản mẫu mới), `BackupRestoreTest` (tên tệp mới, 2 chỗ), `E02PaidMemberCardTest` (đặt tên quán "An Nam Café" trước khi thử). Không đổi điều kiện nào.

Tệp tạo bảng cũ `2026_12_06_000001_...` đổi đúng một chữ: tên chi nhánh đầu tiên của quán cài mới là "Cơ sở chính". Quán đang chạy không bị ảnh hưởng.

## Trước khi đưa vào quán An Nam

1. Lưu `shop_name = An Nam Café` vào bảng `settings` và xóa bộ nhớ đệm **trước**: tên này đang nằm trong mã nguồn, thiếu bước này thì web hiện tên chung.
2. Gộp nhánh, mở lại web một lần. Giỏ hàng khách đang mở dở lúc đó mất một lần.

## Chưa làm

- `composer.json` còn ghi giấy phép MIT; `PRODUCT_NAME`, số hỗ trợ chờ chủ dự án.
- Biểu đồ giữ màu riêng, không đổi theo màu quán.
- Gói còn kèm thư viện chỉ dùng khi viết mã (máy này không có `composer` để bỏ).
- Đối chiếu chuyển khoản, chống robot, HTTPS: PR 2 đã xong 2026-12-31 (`docs/reports/pr2-bao-mat-chuyen-khoan.md`). Trợ lý cuối ngày (F10 + Gemini API tùy chọn): PR 3 đã xong 2026-12-31 (`docs/reports/F10.md`).
