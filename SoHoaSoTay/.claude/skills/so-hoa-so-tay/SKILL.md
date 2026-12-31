---
name: so-hoa-so-tay
description: Dịch vụ số hóa sổ tay bán hàng cho quán khác. Đọc ảnh sổ, đối chiếu với thực đơn, tiền két và tiền ngân hàng, rồi trả phiếu ảnh, Excel tháng và tin nhắn gửi quán. Dùng mỗi khi có ảnh sổ của một quán, hoặc nghe "làm sổ cho quán ...", "quán mới", "sổ hôm nay của quán", "báo cáo tuần", "quán báo sai", "xóa dữ liệu quán", kể cả khi không nhắc tên Skill. Không dùng cho An Nam Café, quán đó nhập thẳng vào web bằng Skill nhap-don-so-tay.
---

# Số hóa sổ tay cho quán

Quán trả tiền cho con số tin được, nên việc chính là đối chiếu, không phải chép chữ. Mỗi ngày phải chốt được ba con số khớp nhau: tiền trong sổ, tiền trong két, tiền ngân hàng nhận.

Mọi lệnh dưới đây chạy từ thư mục `D:\QuanLy_CF_AnNam\SoHoaSoTay`, viết tắt là `so-hoa`:
`php .claude/skills/so-hoa-so-tay/scripts/so-hoa.php`

## 1. Quán mới

1. Hỏi người dùng quán đã ký giấy đồng ý chưa (`giay-to/bo-chay-thu-7-ngay.pdf`, trang 3). Chưa ký thì chưa nhận ảnh.
2. `so-hoa tao <mã> "<Tên quán>"`, mã viết thường không dấu, ví dụ `ca-phe-mau`.
3. Điền thực đơn vào `khach/<mã>/quan.json` từ ảnh thực đơn. Mỗi món: `ten`, `gia` (đồng), `viet_tat` (các cách quán hay ghi trong sổ). Món có hai cỡ thì ghi thành hai món, ví dụ "Trà đào M" và "Trà đào L".

## 2. Nhận ảnh của một ngày

Cần đủ: ảnh từng trang, tiền đầu ca, tiền đếm cuối ngày, tổng chuyển khoản trong ngày. Thiếu số nào thì vẫn làm được, nhưng nói rõ phần đó chưa đối chiếu.

Ảnh có tên, số điện thoại hay địa chỉ khách thì dừng: không chép lại, nhờ quán che rồi chụp lại, xóa ảnh cũ. Lý do: nhận xử lý dữ liệu cá nhân thay người khác để lấy tiền là ngành phải có giấy chứng nhận, dịch vụ này cố ý không đụng tới.

Chép ảnh vào `khach/<mã>/anh/`, rồi phóng to thành từng dải và đọc hết các dải:
`powershell -NoProfile -ExecutionPolicy Bypass -File .claude/skills/so-hoa-so-tay/scripts/phong-to.ps1 -Anh <ảnh> -Ra <thư mục tạm>`

## 3. Viết `khach/<mã>/ngay/<ngày>.json`

```json
{
  "ngay": "2026-12-27", "dau_ca": 300000, "dem_ket": 515000, "chuyen_khoan": 400000, "tong_so": 730000,
  "chi": [{"noi_dung": "Mua đá", "tien": 40000}],
  "nhom": [{"mon": [{"ten": "đen", "sl": 2}, {"ten": "bx"}], "so_ghi": 70000, "tra": "tien_mat"}],
  "khong_doc_duoc": ["lượt 7, chữ đầu"]
}
```

- Mỗi lượt khách là một `nhom`, giữ đúng thứ tự trên trang để sau này dò lại ảnh. Sổ thật hay viết một lượt trên nhiều dòng rồi gộp bằng dấu ngoặc và một số tiền chung, nên nhìn dấu ngoặc và số tiền trước khi tách nhóm. Chỗ đã gạch bỏ thì không chép.
- `ten` ghi đúng chữ trong sổ, công cụ tự đổi viết tắt sang tên món.
- `so_ghi` là số tiền sổ ghi. `tra` là `tien_mat`, `chuyen_khoan`, `no` hoặc `chua_ro`.
- Quán không ghi cách trả ở lượt nào thì để `chua_ro` hết. Công cụ sẽ lấy doanh thu trừ tổng ngân hàng nhận ra tiền mặt rồi đối chiếu với két, vì hỏi từng lượt thì quán bỏ cuộc ngay tuần đầu.
- Chỉ thêm `gia` cho một món khi quán xác nhận đã thu giá khác thực đơn.
- `giai_thich` ghi lời quán nói khi tiền vẫn lệch sau khi đã hỏi.
- Chữ không chắc thì đưa vào `khong_doc_duoc`, đừng đoán. Đoán sai một món là sai cả doanh thu lẫn món bán chạy, mà quán khó phát hiện.

## 4. Đối chiếu

`so-hoa kiem <mã> <ngày>`

Có chỗ phải hỏi thì xem lại đúng lượt đó trên ảnh trước, vì nhiều khi lỗi là do đọc nhầm. Còn lại gom hết vào một tin, hỏi quán đúng một lần mỗi ngày. Quán trả lời xong thì sửa tệp ngày và chạy lại:

- Quán nói sổ ghi nhầm số tiền: sửa `so_ghi` của lượt đó và `tong_so`.
- Quán nói đã thu giá khác thực đơn: thêm `gia` cho món đó.
- Quán nhớ ra khoản lấy từ két: thêm vào `chi`.
- Quán không biết vì sao lệch: ghi `giai_thich` đúng lời quán, để phiếu vẫn hiện chỗ lệch.

## 5. Trả kết quả

1. `so-hoa xuat <mã> <ngày>` cho phiếu ảnh, Excel cả tháng và tin nhắn mẫu. Quán chưa trả lời kịp thì thêm `--tam`, phiếu sẽ ghi "Tạm tính" kèm câu hỏi.
2. Mở phiếu ảnh ra xem trước khi đưa cho người dùng.
3. Gửi người dùng phiếu ảnh, Excel và tin nhắn. Người dùng tự gửi cho quán qua Zalo, không gửi thay.

Cuối tuần: `so-hoa xuat <mã> <từ ngày> <đến ngày>`, viết thêm hai hoặc ba nhận xét, mỗi nhận xét dựa trên một con số có trong bảng.

## 6. Quán báo sai

Sửa tệp ngày, chạy `so-hoa loi <mã> <ngày> <số chỗ sai> "<sai gì>"`, rồi xuất lại. Sai vì chữ viết tắt mới thì thêm vào `viet_tat` để lần sau không lặp lại. `so-hoa theo-doi <mã>` cho biết số phút, số câu hỏi và tỉ lệ sai, dùng để quyết định có bán tiếp hay không.

## 7. Hết việc

Khi người dùng bảo xóa: `so-hoa xoa <mã> "<Tên quán>"`. Xóa rồi không lấy lại được, nên nhắc lại tên quán và chờ người dùng đồng ý. Nhắc họ xóa cả cuộc trò chuyện có ảnh sổ.

## Giới hạn

- Mỗi quán một thư mục, không so sánh hay kể chuyện quán này cho quán kia.
- Bảng này giúp ghi sổ, không thay hóa đơn điện tử hay tờ khai thuế. Trang "Sổ doanh thu" trong Excel theo các cột của mẫu S1a-HKD, quán tự kiểm với kế toán trước khi nộp.
- Quán nhờ bỏ bớt lượt hay hạ doanh thu thì từ chối. Sổ sai thật thì sửa và ghi lý do.
