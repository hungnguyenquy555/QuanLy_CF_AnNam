# Giai đoạn 1 (2026-12-23) — Đưa màn hình mới vào menu, thông báo, tăng tốc

Chủ quán duyệt ngày 2026-12-23. Nhánh `feat/domain-e`.

## Menu theo vai trò
- `app/Support/StaffMenu.php` là nơi duy nhất khai báo menu, trang mở sau khi đăng nhập (`StaffMenu::home`) và trang chi tiết đơn hợp với từng người (`StaffMenu::orderRoute`). `layouts/metis.blade.php` chỉ vẽ lại.
- Mỗi việc chỉ có một màn trong menu; với chủ quán, màn làm trong tháng 12/2026 có nhãn **Mới**. Menu chủ quán còn 42 mục (trước đó 56).
- Mục nào người dùng không mở được thì không hiện. `StaffMenuTest` mở thử từng mục của từng vai trò.
- Trang **Nhân viên** gán được thêm vai trò Quản lý, Phục vụ, Thủ kho, Kế toán, Marketing. Đổi vai trò sẽ gỡ luôn quyền của vai trò cũ trong `user_roles`.
- **Thêm màn mới:** thêm một dòng vào `StaffMenu`, đừng sửa layout.

## Màn trùng nhau (chủ quán chọn ngày 2026-12-23)
Mỗi việc chỉ còn một màn trong menu. Màn còn lại **ẩn khỏi menu, không xóa**: địa chỉ vẫn mở được, dữ liệu dùng chung, và khi mở thì menu đánh dấu màn đã chọn.

| Việc | Trong menu | Đã ẩn | Ghi chú |
|---|---|---|---|
| Sơ đồ bàn | `staff/floor` | `pos/b02` | Khóa bàn, gộp đơn, tách món sang bàn khác, lịch sử bàn chỉ có ở màn đã ẩn |
| Đơn & thu tiền | `staff/orders/{id}` | `pos/b04/orders/{id}` | Ô thẻ thành viên chỉ có ở màn trong menu |
| Thực đơn | `admin/products` | `mgmt/d02` | Sửa nhiều món một lúc và nhập xuất file chỉ có ở màn đã ẩn |
| Bàn & mã QR | `admin/tables` | `pos/b02/manage` | |
| Pha chế | `ops/c01` | `staff/kitchen` | Pha chế đăng nhập vào thẳng `ops/c01`. Đã thêm nút in phiếu. Nút lọc Tại bàn / Mang đi và Toàn màn hình chỉ có ở màn đã ẩn |
| Đặt bàn | `ops/c07` | `staff/reservations` | |
| Giao hàng | `ops/c08` | `staff/deliveries` | Màn trong menu không chọn được pha chế làm người giao |
| Ca & két | `pos/b06` | `staff/shift` | Thu ngân chi quá 1.000.000 ₫ mỗi khoản thì chủ quán hoặc quản lý phải ghi (`shift_expense_approval_limit`) |
| Tùy chọn món | `mgmt/d03` | `admin/options` | |
| Kho | `ops/c02`, `c03`, `c04` | `admin/inventory`, `admin/warehouse` | |
| Nhà cung cấp, mua hàng | `ops/c05`, `c06` | `admin/suppliers`, `admin/purchasing` | |
| Tổng quan | `admin` | `mgmt/d12` | Chủ quán chọn lại ngày 02/01/2027 vì trang này dễ nhìn hơn. Muốn xem hôm qua, 7 ngày hay cả tháng thì vào Báo cáo |
| Báo cáo | `mgmt/d13` | `admin/reports` | |
| Combo & tài chính | `mgmt/d04`, `d06`–`d11` | `admin/business` | |
| Nhân viên | `admin/users` và `mgmt/d05` | | Giữ cả hai: tài khoản và hồ sơ |
| Khách hàng | `admin/crm` và `crm/e01` | | Giữ cả hai: chiến dịch chỉ có ở `admin/crm` |

- Ai không mở được màn đã chọn thì vẫn thấy màn kia: quản lý, phục vụ dùng `pos/b02`; quản lý dùng `pos/b02/manage`; quản lý, kế toán dùng `mgmt/d02` và `mgmt/d12`; pha chế dùng `staff/deliveries`.
- Link trong các trang (Vận hành, thu tiền, công thức món, Website, thông báo đặt bàn) đã trỏ sang màn trong menu. Link tới màn cần quyền riêng thì hỏi `StaffMenu::offers()` trước khi hiện.
- **Đưa một màn trở lại menu:** sửa dòng của việc đó trong `StaffMenu::groups()` và cặp tương ứng trong `StaffMenuTest::CHOSEN_SCREENS`.

## Tốc độ (bản sao có dữ liệu một năm, chủ quán, trên máy này)
| Trang | Trước | Sau |
|---|---|---|
| `mgmt/d13` | 2.023 ms | 694 ms |
| `ops/c02` | 1.501 ms | 24 ms |
| `ops/c04/reports` | 1.304 ms | 51 ms |
| `ops/c04/movements` | 1.189 ms | 15 ms |
| `mgmt/d09` | 803 ms | 82 ms |
| `mgmt/d12` | 640 ms | 528 ms |
| `mgmt/d02` | 598 ms | 295 ms |
| `mgmt/d05/employees/{id}` | 491 ms | 312 ms |

- Chỉ mục mới: migration `2026_12_23_220000_add_growth_indexes`.
- Danh sách mã dài phải dùng `whereIntegerInRaw`; `whereIn` chậm và có giới hạn số tham số.
- `chay-web.ps1` cho PHP dùng tới 1 GB bộ nhớ, đủ xem báo cáo cả năm.

## Cách ghi trên màn hình
- Ngày: `App\Support\VnDate::show()` (31/12/2026, có giờ thì 31/12/2026 21:14). Không in ngày dạng máy.
- Tên bàn: `TableGroup::label()` ("Bàn 5" nhưng "Vỉa hè 101").
- Tên vai trò: `StaffRoles::label()`. Tên thao tác: `AuditNames`, `AuditDetails`.
- Lỗi khi nhập form có tiếng Việt ở `resources/lang/vi`.
- `<x-page-header>` không mã hóa hai lần nữa: "Matcha & Chocolate" từng hiện thành "Matcha &amp;amp; Chocolate".

## Còn thiếu, đã báo chủ quán
- Combo chỉ khai báo được, chưa bán được ở quầy, QR và web (D04 ↔ B01, A03, A05).
- Bảng phân quyền ở **Hệ thống → Xác thực & quyền** chỉ chỉnh được thu ngân và pha chế (F02).
- Quản lý chưa mở được trang đơn đầy đủ `staff/orders/{id}`; hiện dùng `pos/b04`, nơi không có ô thẻ thành viên.
- Mã voucher chỉ nhập được ở giỏ hàng trên web. Hai màn thu tiền ở quầy đều chưa có ô nhập, dù phần xử lý đã có (`voucher_code` ở `staff.orders.pay`, `b04.voucher`). Voucher đổi từ điểm (E02) vì vậy chưa dùng được tại quầy.
- Phục vụ nhận thông báo khách gọi nhưng chưa có nút "đã xong". Chỉ chủ quán và thu ngân xác nhận được lượt gọi.

## Kiểm tra
- Toàn bộ test: 563/563 xanh.
- Sau khi ẩn màn trùng: đi theo mọi link bằng cả 8 vai trò không gặp link hỏng, không trang nào dẫn tới màn đã ẩn. Đã chạy trọn một vòng trên bản sao: đặt bàn (`c07`) → sơ đồ bàn (`staff/floor`) → gọi món → pha và giao (`c01`) → thu tiền (`staff/orders`) → chốt ca (`b06`), số tiền khớp.
- Mở mọi trang bằng cả 8 vai trò trên bản sao dữ liệu: không lỗi. 62 trang trong menu của chủ quán không tràn ngang ở cỡ điện thoại 390 px.
- Chưa thử với điện thoại thật và máy in thật.

## Cập nhật 24/12/2026: gộp Bán tại quầy vào Sơ đồ bàn

- **Bán tại quầy** (`/pos/b01`) làm cùng việc với **Sơ đồ bàn** và **Đơn mang đi**, nên đã bỏ khỏi menu của chủ quán và thu ngân. Quản lý và phục vụ vẫn thấy, vì hai vai này không mở được trang gọi món cũ. Địa chỉ `/pos/b01` vẫn mở được.
- **Giao hàng** được giữ: đây là màn theo dõi món đã rời quán. **Tạo đơn giao hàng** nay dùng chung trang gọi món (nhiều món, size, topping, phí giao) thay cho mẫu cũ chỉ nhận một món.
- **Bản thực hành** từng bước: `chay-thuc-hanh.bat`, xem `docs/thuc-hanh/HUONG-DAN.md`.

### 24/12/2026: dữ liệu mẫu và bản thử

- Bản thử có dữ liệu mẫu nằm ở `docs/ban-thu/`, mở bằng `chay-ban-thu.bat` (http://localhost:8123/login). Cách dùng: `docs/ban-thu/HUONG-DAN.md`.
- Đã mở toàn bộ 123 màn hình trong menu của chủ quán, thu ngân và pha chế trên bản thử, không màn nào lỗi. 565 bài test đạt.
- Khi đối chiếu: màn `/admin/reports` hiện lợi nhuận gộp thấp hơn `/mgmt/d12` và `/mgmt/d13` một chút, vì trừ luôn nguyên liệu của đơn đang pha và hao hụt. Đơn hoàn tất thì phần đang pha hết lệch.
- 53 món lặp trong thực đơn quán thật đã ẩn, xem `docs/reports/D02.md`.

### 24/12/2026 09:46: nạp dữ liệu mẫu vào web thật (chủ quán yêu cầu)

- **Đã thêm vào quán thật:** 275 đơn đã thu tiền (05/12 đến 09:25 ngày 24/12), 10 đơn mua hàng, 5 phiếu chi, 20 ca, 101 lượt chấm công, bảng lương nháp tháng 12, 5 nhân viên mẫu. Tháng 12 trên web thật: 326 đơn, doanh thu thuần 30.827.100 ₫, đúng bằng `BaoCao_BanHang_Thang12_SoLieuMau.pdf`.
- **Không nạp** 7 đơn đang làm dở (có 2 đơn giao), 2 lượt đặt bàn, 2 thư khách: nhân viên sẽ tưởng là khách thật. Các mục này chỉ có ở bản thử.
- **Nhận ra dữ liệu mẫu:** tên nhân viên có chữ "mẫu" (tài khoản khóa, không đăng nhập được); đơn, đơn mua, ca và phiếu chi có ghi chú "dữ liệu mẫu". Mã các dòng đã thêm nằm ở bảng `settings`, khóa `du_lieu_mau.20261224`; nhật ký có dòng `system.sample_data_loaded`.
- **29/12/2026, chủ quán duyệt gỡ phần nhân sự mẫu:** 101 lượt chấm công, 103 lịch làm, bảng lương nháp tháng 12 (7 dòng) và 5 mức lương mẫu; đơn hàng, tiền và kho giữ nguyên vì 8 đơn #408–#415 là đơn thật. Nhật ký có dòng `sample_data.hr_removed`, bản sao lưu trước khi gỡ: `giu-lai/an-nam-20261229-205707-868374.zip.enc`. Không khôi phục bản 24/12 nữa.
- **Dữ liệu cũ của quán không bị sửa**, trừ số tồn kho và giá vốn nguyên liệu (cộng thêm phần nhập, xuất mẫu). Ca #15 (mở từ 16/12) đã chốt lúc 21:41 ngày 29/12/2026.
- **KHÔNG khôi phục web thật về bản sao lưu 24/12:** mọi đơn thật (từ #408), tiền thu, ca két và giờ công từ 24/12 trở đi sẽ mất. Bản đó chỉ giữ để tra cứu.
- **Khi đối chiếu tháng 12, nhớ tách phần mẫu của đợt 05/12–24/12:** web thật vẫn còn 275 đơn mẫu (#133–#407, đã thu 25.317.000 ₫), 10 đơn mua hàng và 5 phiếu chi mẫu; tồn kho, công nợ nhà cung cấp và sổ quỹ cũng đang gồm các số này.
