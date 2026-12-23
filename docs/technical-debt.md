# Nợ kỹ thuật

Danh sách việc đã biết nhưng chưa làm. Mỗi mục ghi nguồn, phạm vi và điều kiện xong.

## D11 — Form nhập hồ sơ tài sản (ghi 2026-12-07)
- **Nguồn:** commit `8647b6a` (chief), `docs/contract-requests/D11.md` mục "Trạng thái".
- **Hiện trạng:** migration `2026_12_07_075933_add_asset_register_and_maintenance_contract_columns.php` đã thêm cột cho `business_assets` và `asset_maintenances`, nhưng D11 chưa có form, validate và hiển thị cho:
  - `business_assets`: `model`, `serial_number`, `location`, `specs` (thông số, phụ kiện), `device_code`, `pos_station`, `document_ref`, `related_cost`, `in_service_on`, `warranty_supplier_id`, `warranty_until`, `warranty_terms`, `maintenance_interval_days`, `depreciation_method`, `useful_life_months`, `depreciation_approved_by/at`.
  - `asset_maintenances`: `work_done`, `vendor_name`, chức năng liên kết phiếu chi D08 đã có thay vì ghi phiếu mới (D11.15).
- **Việc cần làm:** lượt bổ sung W-D11:
  - Form tạo/sửa và màn chi tiết.
  - Khấu hao dùng `in_service_on` + `useful_life_months` khi có (D11.09, D11.16).
  - Cảnh báo hết bảo hành theo `warranty_until` (D11.10).
  - Tìm kiếm theo serial/mã thiết bị (D11.04, D11.07).
- **Xong khi:** các mục D11.02–D11.10, D11.14, D11.16 trong `docs/reports/D11.md` chuyển sang "Xong", có test cho từng cột mới.

## Phụ thuộc phân hệ F (ghi 2026-12-07)
- **D11, D10:** xong 2026-12-23. Số ngày báo trước đặt ở Thông báo → Cài đặt thông báo, F03 tự báo khi đến hạn.
- **D12:** toàn bộ `docs/contract-requests/D12.md`, gồm ngưỡng cảnh báo, bố cục, KPI, giờ chốt ngày, chi phí theo cơ sở và số khách mang đi.
- **D13.45:** lịch gửi báo cáo tự động, gồm bảng `report_schedules`, `report_delivery_logs`, hàng đợi và mailer.
- **D09:** cọc đặt bàn bằng chuyển khoản (C07) chưa vào sổ; chưa có `cash_movements.kind` và `finance_voucher_id`.

## Đăng nhập và sao lưu (ghi 2026-12-23)
- **F01.09, F01.12:** nối `LoginAttemptService` vào `/login` để khóa tạm theo tài khoản khi sai nhiều lần. Làm trước khi web mở ra internet.
- **F01.04:** xong 2026-12-23. Link hiện khi quán đã có hộp thư gửi mã.
- **F07.13:** chuyển "Sao lưu ngay" sang chạy nền khi dữ liệu lớn (177 MB mất khoảng 19 giây trong một lượt mở trang).
- **F07.17:** `cafe:restore` chưa thay được dữ liệu MySQL.

## Màn hình và phân quyền (ghi 2026-12-23)
- **Màn cũ trùng màn mới:** 15 việc đang có hai màn, danh sách và đề xuất ở `docs/reports/giai-doan-1.md`. Chờ chủ quán chọn rồi mới bỏ khỏi menu.
- **D04 ↔ B01, A03, A05:** combo khai báo được nhưng chưa bán được ở quầy, QR và web.
- **F02:** bảng phân quyền chỉ chỉnh được thu ngân và pha chế; chưa chỉnh được 5 vai trò còn lại.
- **B03:** quản lý chưa mở được trang đơn đầy đủ `staff/orders/{id}` (nơi có ô thẻ thành viên).
- **B04, E04:** hai màn thu tiền ở quầy chưa có ô nhập mã voucher; phần xử lý đã có, voucher hiện chỉ dùng được khi đặt trên web.
- **B02:** phục vụ chưa đánh dấu xong được lượt khách gọi.
- **F03.15, F03.18:** lỗi hệ thống mới báo khi sao lưu lỗi; chưa có âm thanh, email, SMS, thông báo đẩy.
- **F04:** `AuditRecorder` và `AuditQueryService` chưa nối vào màn nào, chưa có test; chưa có xuất nhật ký (F04.17) và phát hiện bất thường (F04.18).
