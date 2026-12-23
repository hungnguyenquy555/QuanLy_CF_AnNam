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
- **D11, D10:** khóa cấu hình số ngày cảnh báo (`asset_maintenance_warning_days`, `debt_due_warning_days`) và đẩy thông báo qua F03.
- **D12:** toàn bộ `docs/contract-requests/D12.md`, gồm ngưỡng cảnh báo, bố cục, KPI, giờ chốt ngày, chi phí theo cơ sở và số khách mang đi.
- **D13.45:** lịch gửi báo cáo tự động, gồm bảng `report_schedules`, `report_delivery_logs`, hàng đợi và mailer.
- **D09:** cọc đặt bàn bằng chuyển khoản (C07) chưa vào sổ; chưa có `cash_movements.kind` và `finance_voucher_id`.

## Đăng nhập và sao lưu (ghi 2026-12-23)
- **F01.09, F01.12:** nối `LoginAttemptService` vào `/login` để khóa tạm theo tài khoản khi sai nhiều lần. Làm trước khi web mở ra internet.
- **F01.04:** trang đăng nhập chưa có link tới `f01.password.forgot`; chỉ hiện khi quán đã có hộp thư gửi mã.
- **F07.13:** chuyển "Sao lưu ngay" sang chạy nền khi dữ liệu lớn (177 MB mất khoảng 19 giây trong một lượt mở trang).
- **F07.17:** `cafe:restore` chưa thay được dữ liệu MySQL.
