# Chữ viết tắt trong sổ tay của quán

Đọc tệp này trước khi đọc ảnh. Tên bên phải là tên trên thực đơn, dùng được ngay trong `trang.json`. Thực đơn có thể đã đổi, nên vẫn kiểm lại bằng lệnh `mon`.

| Trong sổ | Trên máy | Đã chắc chưa |
| --- | --- | --- |
| SC | Sữa chua (đọc tiếp chữ sau để biết loại) | chắc |
| SC đánh đá | Sữa chua đánh đá | chắc |
| KM, SC KM | Sữa chua kiều mạch | chắc |
| lắc | Đen Lắc | chắc |
| nâu lắc | Nâu lắc | chắc |
| đen phin, phin | Cà phê phin nóng/đá, cỡ M | chắc |
| cacao muối | Ca cao kem mặn, cỡ M | chắc |
| sen vàng | Trà Ô long Sen vàng kem cheese, cỡ M | chắc |
| cam | Nước ép cam (mix cà rốt), cỡ M | chắc |
| Ca cao 35k | Chocolate, cỡ M | chắc, chủ quán xác nhận 31/12/2026 |
| SC lắc 40k | Sữa chua kem muối (Sữa chua lắc trên thực đơn giá 45.000 ₫) | chắc, chủ quán xác nhận 31/12/2026 |
| chữ đọc như "trà sữa quế hoa" 45k | Sữa chua kiều mạch | chắc, chủ quán xác nhận 31/12/2026 |
| xay | Đen xay, cỡ M | chắc, chủ quán xác nhận 02/01/2027 |
| nâu 25k | Nâu xay, cỡ M | chắc, chủ quán xác nhận 02/01/2027 |
| trà đào 40k | Trà đào cam sả/cam quế, cỡ M | chắc, chủ quán xác nhận 02/01/2027 |
| matcha 45k | Matcha latte yến mạch, cỡ M | chủ quán chọn 02/01/2027; thực đơn có 5 loại cùng giá, sổ ghi thêm chữ thì hỏi lại |
| nâu lắc béo | Nâu lắc | **đoán** theo giá |

Gặp dòng còn ghi "đoán" thì đưa vào lượt hỏi chủ quán. Chủ quán trả lời xong thì sửa dòng đó thành "chắc"; gặp chữ mới thì thêm một dòng.

## Cách sổ được viết

- Mỗi cụm dòng là một lượt khách, số ở cuối cụm là tổng tiền của lượt đó. Sổ không ghi cỡ, số bàn, giờ gọi hay cách trả tiền.
- Không ghi cỡ thì gần như luôn là cỡ M. Tổng của cụm chỉ khớp khi có một món cỡ L thì món đó là cỡ L.
- Chữ nóng, ít đường, ít đá đi kèm món: nếu lệnh `mon` cho chọn thì ghi vào `chon`, không thì ghi vào `ghi_chu`.
- Số bị gạch là số cũ, lấy số viết sau cùng. Số to ở lề thường là tổng của nhiều nhóm phía trên, đừng tính thành một nhóm nữa.
- Chữ khoanh tròn cạnh số tiền có thể là số bàn, chưa chắc: đừng cộng vào tiền.
- Đầu trang có thể còn vài lượt của hôm trước, và nhân viên đã bấm sẵn một phần trong ngày lên máy.
- Dòng ghi nợ, trả nợ, ứng tiền, nhập hàng không phải là bán hàng: không đưa vào `trang.json`, chỉ báo lại cho chủ quán.
- Giá trong sổ đôi khi cao hơn thực đơn vài nghìn. Lần gần nhất chủ quán chọn giá thực đơn.
