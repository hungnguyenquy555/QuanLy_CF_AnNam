# Giai đoạn 1 (2026-12-23) — Đưa màn hình mới vào menu, thông báo, tăng tốc

Chủ quán duyệt ngày 2026-12-23. Nhánh `feat/domain-e`.

## Menu theo vai trò
- `app/Support/StaffMenu.php` là nơi duy nhất khai báo menu, trang mở sau khi đăng nhập (`StaffMenu::home`) và trang chi tiết đơn hợp với từng người (`StaffMenu::orderRoute`). `layouts/metis.blade.php` chỉ vẽ lại.
- Chủ quán thấy cả màn cũ lẫn màn mới; màn mới có nhãn **Mới**. Nhân viên chỉ thấy một màn cho mỗi việc.
- Mục nào người dùng không mở được thì không hiện. `StaffMenuTest` mở thử từng mục của từng vai trò.
- Trang **Nhân viên** gán được thêm vai trò Quản lý, Phục vụ, Thủ kho, Kế toán, Marketing. Đổi vai trò sẽ gỡ luôn quyền của vai trò cũ trong `user_roles`.
- **Thêm màn mới:** thêm một dòng vào `StaffMenu`, đừng sửa layout.

## Màn trùng nhau (chờ chủ quán chọn, chưa bỏ màn nào)
| Việc | Màn cũ | Màn mới | Đề xuất |
|---|---|---|---|
| Sơ đồ bàn | `staff/floor` | `pos/b02` | Giữ cũ: có chuyển bàn, ghép, bỏ ghép. Mới có thêm khóa bàn, gộp đơn, tách đơn, lịch sử bàn |
| Đơn & thu tiền | `staff/orders/{id}` | `pos/b04` | Giữ cũ: có ô nhập thẻ thành viên, màn mới chưa có |
| Thực đơn | `admin/products` | `mgmt/d02` | Giữ cũ. Mới có thêm giá vốn, sửa nhiều món, nhập xuất file |
| Bàn & mã QR | `admin/tables` | `pos/b02/manage` | Giữ cũ |
| Pha chế | `staff/kitchen` | `ops/c01` | Giữ mới: có quầy pha, báo sự cố, đo thời gian pha. Pha chế đăng nhập vẫn vào màn cũ, việc làm ở đó không được tính vào thống kê |
| Đặt bàn | `staff/reservations` | `ops/c07` | Giữ mới |
| Giao hàng | `staff/deliveries` | `ops/c08` | Giữ mới |
| Ca & két | `staff/shift` | `pos/b06` | Giữ mới |
| Tùy chọn món | `admin/options` | `mgmt/d03` | Giữ mới |
| Kho | `admin/inventory`, `admin/warehouse` | `ops/c02`, `c03`, `c04` | Giữ mới |
| Nhà cung cấp, mua hàng | `admin/suppliers`, `admin/purchasing` | `ops/c05`, `c06` | Giữ mới |
| Tổng quan, báo cáo | `admin`, `admin/reports` | `mgmt/d12`, `d13` | Giữ mới |
| Combo & tài chính | `admin/business` | `mgmt/d04`, `d06`–`d11` | Giữ mới |
| Nhân viên | `admin/users` | `mgmt/d05` | Giữ cả hai: tài khoản và hồ sơ |
| Khách hàng | `admin/crm` | `crm/e01` | Giữ cả hai: chiến dịch chỉ có ở màn cũ |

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
- Toàn bộ test: 561/561 xanh.
- Mở mọi trang bằng cả 8 vai trò trên bản sao dữ liệu: không lỗi. 62 trang trong menu của chủ quán không tràn ngang ở cỡ điện thoại 390 px.
- Chưa thử với điện thoại thật và máy in thật.
