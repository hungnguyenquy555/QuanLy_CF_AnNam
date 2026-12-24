# Bản thử An Nam Café (có dữ liệu mẫu)

- **Mở:** bấm đúp `chay-ban-thu.bat` ở thư mục gốc dự án, rồi vào http://localhost:8123/login và bấm **Chủ quán**, **Quầy / thu ngân** hoặc **Pha chế** (không cần mật khẩu). Chỉ mở được trên máy tính này. Đóng cửa sổ đen là tắt.
- **Dữ liệu:** thực đơn, bàn, công thức chép từ quán thật ngày 24/12/2026; đơn bán từ 05/12 trở đi, chi phí, chấm công, bảng lương nháp, giao hàng, đặt bàn là **số liệu mẫu**. Nhân viên mẫu: Lan, Minh, Hương, Dũng, Mai.
- **Mỗi lần mở lại**, nếu lần sinh trước đã quá 90 phút, `sinh.php` tự làm tiếp: hoàn tất các đơn đang dở, thêm đơn cho những ngày còn thiếu, chốt ca từng ngày và bày vài đơn đang làm cho hôm nay. Các ngày đã sinh giữ nguyên số.
- **Không đụng quán thật:** `chung.php` ép mọi đường dẫn vào `docs/ban-thu/du-lieu/`; `sinh.php` dừng ngay nếu ứng dụng trỏ ra ngoài thư mục đó.
- `du-lieu/` có tên khách và nhân viên thật nên **không đưa lên GitHub** (đã chặn trong `.gitignore`).

## Tệp

| Tệp | Việc |
|---|---|
| `chay.ps1` | dựng bản thử nếu chưa có, thêm dữ liệu mẫu đến hôm nay, mở web cổng 8123 |
| `dung.php` | chép dữ liệu quán thật (chỉ đọc), bỏ hộp thư, phiên đăng nhập và xác thực 2 lớp |
| `sinh.php` | sinh dữ liệu mẫu qua đúng các thao tác của web; làm trên bản chép rồi mới thay vào |
| `dieu-huong.php` | cửa vào của web bản thử, ảnh lấy trong kho riêng |

Thử trước mà không thay dữ liệu: `php docs/ban-thu/sinh.php xem "2026-12-27 10:15"` (giả định mở lại vào giờ đó, kết quả ở `du-lieu/thu-moi.sqlite`).

Báo cáo in ngày 24/12 lúc 09:25 (`BaoCao_BanHang_Thang12_SoLieuMau.pdf`): 326 đơn, doanh thu thuần 30.827.100 ₫.
