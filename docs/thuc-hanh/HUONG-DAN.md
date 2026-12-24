# Bản thực hành An Nam Café

Bấm đúp `chay-thuc-hanh.bat` ở thư mục gốc, trình duyệt tự mở http://localhost:8125/thuc-hanh. Chỉ máy này mở được.

Dữ liệu nằm riêng trong `du-lieu/` và được bày lại mỗi khi vào một chương, nên bấm gì cũng không ảnh hưởng quán.

- `bai.js`: nội dung 7 chương, 94 bước. `trang.js`: phần dẫn bước, con trỏ, phóng to.
- `dung.php` và `canh-N.php`: bày tình huống cho từng chương qua đúng địa chỉ thật của web.
- `cong.php`: cổng vào, chỉ nhận máy này và chỉ mở dữ liệu trong `du-lieu/`.

Sau khi đổi màn hình của web, mở trang, bấm F12 rồi chạy `await thucHanh.chayThu([0,1,2,3,4,5,6])`. Bước nào `dat: false` là nút hoặc chữ trên màn đó đã đổi, sửa ở `bai.js`.
