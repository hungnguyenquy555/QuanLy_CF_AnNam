# Đề xuất route

- Phân hệ B (B01, B02, B04, B05, B06) và C (C01..C08) **đã được chief ghép trực tiếp** vào `app/routes/domain_b.php` và `app/routes/domain_c.php` (2026-12-06).
- Phân hệ D (D01..D13) **đã được chief ghép trực tiếp** vào `app/routes/domain_d.php` (2026-12-07). `route:list` trước và sau khi ghép giống hệt nhau (662 route).
- Các file B*.php, C*.php, D*.php ở đây chỉ còn là lưu trữ, không được nạp nữa; sửa route của B/C/D trong file domain tương ứng.
- Các phân hệ khác (E, F, ...) vẫn được nạp tự động từ thư mục này cho tới khi chief ghép.
