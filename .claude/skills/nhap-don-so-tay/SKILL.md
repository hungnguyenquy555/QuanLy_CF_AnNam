---
name: nhap-don-so-tay
description: Nhập đơn từ ảnh sổ tay bán hàng của quán vào web An Nam Café. Đọc ảnh, đối chiếu với đơn đã có trên máy, hỏi chủ quán một lần, thử trên bản sao rồi chỉ nhập phần còn thiếu. Dùng mỗi khi chủ quán gửi ảnh sổ hoặc nói "nhập sổ", "nhập sổ ngày 30/12", "đây là doanh thu tối nay", "vào đơn giúp tôi từ ảnh", "sổ với máy lệch nhau", kể cả khi không nhắc tên Skill. Không dùng cho hóa đơn nhập hàng, sổ nợ hay việc chỉ xem báo cáo.
---

# Nhập đơn từ ảnh sổ tay

Nhân viên vừa viết sổ vừa bấm một phần lên máy, và một trang sổ có thể còn vài lượt của hôm trước. Nhập cả trang là tính tiền hai lần. Vì vậy phần chính của việc này là **đối chiếu**, không phải gõ lại.

Trả lời chủ quán bằng tiếng Việt, ngắn, không dùng từ kỹ thuật.

## Công cụ

Chạy từ thư mục gốc của dự án: `php .claude/skills/nhap-don-so-tay/scripts/so-tay.php <lệnh>`

| Lệnh | Làm gì | Ghi vào dữ liệu của quán |
| --- | --- | --- |
| `doc 2026-12-30` | đơn, tiền và ca két của ngày đó, hôm trước và hôm sau | không |
| `mon sữa chua` | món đang bán có chữ đó: tên, cỡ, giá, lựa chọn | không |
| `khop trang.json` | nhóm nào đã có, nhóm nào phải hỏi, nhóm nào còn thiếu, tiền lệch vì đâu | không |
| `thu trang.json` | nhập thử trên bản sao tạm, xong tự xóa bản sao | không |
| `nhap trang.json` | sao lưu, nhập thật, kiểm tra lại | **có** |

Đơn đi qua đúng mã của màn hình quầy, nên giá, kho, ca két, hóa đơn và nhật ký chạy như khi nhân viên bấm. Đừng tự viết lệnh ghi thẳng vào cơ sở dữ liệu: sẽ bỏ sót kho hoặc két.

## Bước 1. Đọc ảnh

Đọc `references/viet-tat.md` trước. Ảnh gửi trong chat nằm ở `C:\Users\ADMIN\.claude\uploads\<mã phiên>\`. Cắt mỗi ảnh thành các dải phóng to rồi đọc từng dải, vì đọc cả trang một lần rất dễ nhầm 35 với 85:

```powershell
powershell -NoProfile -File .claude/skills/nhap-don-so-tay/scripts/phong-to.ps1 -Anh "<ảnh>" -Ra "<thư mục tạm của phiên>"
```

Lệnh tự xoay ảnh theo hướng chụp. Ảnh vẫn nằm ngang thì thêm `-Xoay 90` hoặc `-Xoay 270`. Hai dải liền nhau có phần trùng, đừng đếm một dòng hai lần.

Chép lại từng nhóm: món, số lượng, tổng tiền sổ ghi. Tự cộng giá thực đơn của nhóm và so với tổng sổ ghi, vì hai số khớp nhau là cách chắc nhất để biết đã đọc đúng chữ. Không khớp thì xem lại ảnh trước khi nghĩ tới lý do khác.

Dòng ghi nợ, trả nợ, ứng tiền không phải bán hàng: để ra ngoài và báo lại.

## Bước 2. Xem máy đang có gì

Chạy `doc` với ngày trên sổ. Kết quả kèm sẵn hôm trước, để nhận ra những lượt của hôm trước còn nằm ở đầu trang.

## Bước 3. Viết trang.json rồi chạy khop

Ghi **cả trang**, gồm cả nhóm đã có trên máy. Công cụ cần thấy đủ để mỗi đơn chỉ khớp với một nhóm; ghi thiếu thì nó sẽ hỏi thừa.

Để tệp trong thư mục tạm của phiên, không để trong dự án: tệp có số bán hàng thật mà kho mã đang công khai.

```json
{
  "ngay_ban": "2026-05-20",
  "chuyen_khoan_ca_ngay": 120000,
  "nhom": [
    {"ten": "SC đánh đá + trà chanh", "so_ghi": 65000,
     "mon": [{"ten": "Sữa chua đánh đá"}, {"ten": "Trà chanh", "co": "M", "ghi_chu": "ít ngọt"}],
     "thu": {"tien_mat": 65000}},
    {"ten": "2 đen lắc", "so_ghi": 50000, "mon": [{"ten": "Đen Lắc", "sl": 2}], "la_don": 101}
  ]
}
```

| Trường | Ý nghĩa |
| --- | --- |
| `ngay_ban` | ngày bán, dạng năm-tháng-ngày; bắt buộc |
| `chuyen_khoan_ca_ngay` | tổng tiền ngân hàng nhận trong ngày, nếu chủ quán cho biết |
| `tien_dem_trong_ket` | tiền đếm được trong két, tính cả tiền đầu ca |
| `ca` | số ca két, chỉ cần khi một ngày có nhiều ca |
| `duyet_dieu_chinh` | `true` khi chủ quán đã đồng ý duyệt phiếu điều chỉnh của ca đã chốt |
| `nhom[].ten`, `so_ghi` | tên gọi ngắn của nhóm; tổng tiền sổ ghi |
| `nhom[].mon[]` | `ten`, `co` (S, M, L), `sl`, `chon` (đúng chữ lệnh `mon` in ra), `ghi_chu` |
| `nhom[].thu` | `tien_mat`, `chuyen_khoan`; cộng lại phải bằng tiền món |
| `nhom[].ban` | tên bàn, nếu sổ có ghi |
| `nhom[].la_don` | số đơn trên máy chính là lượt này; nhân viên bấm tách thì ghi `[101, 102]` |
| `nhom[].khac_don` | các đơn trông giống nhưng là lượt khác, ví dụ `[101]` |

Kết quả của `khop`: **ĐÃ CÓ** thì bỏ qua; **PHẢI HỎI** là giống một đơn đã bấm, không được tự quyết; **CÒN THIẾU** là phần sẽ nhập. Dòng "Sổ cộng cả trang" giải thích từng khoản lệch. Còn chữ "chưa rõ vì sao" thì chưa được đi tiếp.

Hai kiểu PHẢI HỎI hay gặp:

- Nhân viên bấm một nhóm thành vài đơn. Các đơn gợi ý cùng ngày, cộng lại đúng từng món và đúng số tiền thì coi như đã có: ghi `la_don` rồi chạy lại `khop`, nêu trong báo cáo, không cần hỏi.
- Cùng số tiền nhưng khác món. Đọc lại ảnh trước; vẫn khác thì hỏi, vì kho đang trừ theo món trên máy.

## Bước 4. Hỏi chủ quán một lần

Gom mọi câu vào **một** hộp hỏi. Chủ quán đang bận bán hàng và đã từng ngắt giữa chừng khi bị hỏi lượt hai. Chỉ hỏi điều máy không trả lời được:

1. **Tổng chuyển khoản ngân hàng nhận trong ngày và tiền đếm được trong két.** Sổ không ghi cách trả tiền, nhưng hai số này đủ để tự chia.
2. **Nhóm PHẢI HỎI bán ngày nào**, có phải đơn đã bấm không. Nói kèm tổng cả trang: nếu tổng doanh thu chủ quán nêu đã gồm nhóm đó thì nhiều khả năng nó bán đúng ngày trên sổ.
3. **Giá sổ khác giá thực đơn**: thực tế thu bao nhiêu.
4. **Chữ còn ghi "đoán"** trong bảng viết tắt, nếu trang này có dùng.

Tự chia tiền: lấy tổng ngân hàng trừ phần chuyển khoản máy đã ghi, rồi tìm các nhóm còn thiếu cộng đúng số đó; phần còn lại là tiền mặt. Nhiều cách chia cùng đúng thì chọn cách ít phải tách nhóm nhất và nói rõ là mình chia. Két vẫn lệch sau khi chia thì báo đúng số lệch, đừng đổi cách trả tiền cho khớp: số lệch là điều chủ quán cần biết.

## Bước 5. Thử trên bản sao

Ghi câu trả lời vào `trang.json`, chạy lại `khop`, rồi chạy `thu`. Bước này nhập thật sự trên một bản sao và so lại: đơn cũ, khoản thu cũ, doanh thu ngày khác không đổi, kho không âm, không có lệnh in. Sai một điều là hủy hết.

So kết quả với điều chủ quán vừa nói (tổng ngày, chuyển khoản, tiền két). Khác nhau thì dừng và báo, chưa nhập.

## Bước 6. Nhập thật và báo kết quả

Chủ quán nhờ nhập sổ tức là đồng ý nhập phần còn thiếu, nên thử đạt và số khớp thì chạy `nhap`. Lệnh tự sao lưu trước, chỉ chạy trong vòng một giờ sau `thu`, và không chạy nếu tệp đã bị sửa. Bị chặn quyền thì dừng lại, nói rõ lệnh định chạy và chờ chủ quán đồng ý, không tìm đường vòng.

Xong thì chạy lại `khop`: mọi nhóm phải là ĐÃ CÓ. Báo theo mẫu, bỏ dòng nào không có gì để nói:

```
Đã nhập [số] đơn còn thiếu của ngày [ngày], tổng [tiền]. Các đơn khác đã có trên máy nên mình không nhập lại.

| Đơn | Món | Tiền | Khách trả |

Cả ngày [ngày]: [tổng], gồm [tiền mặt] tiền mặt và [chuyển khoản] chuyển khoản.
Két ca #[số]: phải có [tiền], đếm được [tiền], [khớp / thiếu / thừa].
Sổ nhiều hơn máy [tiền] vì [lý do].
Mình tự hiểu: [chữ đoán, cách chia tiền]. Không nhập: [dòng nợ].
```

Không còn gì để nhập cũng là kết quả đúng. Nói thẳng: mọi nhóm trong sổ đã có trên máy, mình không nhập thêm đơn nào.

Chữ viết tắt mới mà chủ quán đã xác nhận thì thêm vào `references/viet-tat.md`.

## Khi nào phải dừng

- Ngày bán cũ hơn 7 ngày: tháng đó có thể đã tính lương, đã báo cáo. Bàn riêng với chủ quán.
- Ngày đó không có ca két, hoặc có nhiều ca mà không rõ ca nào.
- Ca của ngày đó đã chốt và có thêm tiền mặt: ca đã chốt không được sửa, công cụ chỉ thêm phiếu điều chỉnh. Phải nói trước là két sẽ thành thiếu thêm bao nhiêu và hỏi có duyệt phiếu không.
- Sổ có topping, combo, mã giảm giá hay giao hàng: công cụ chưa nhập được. Nhờ nhân viên bấm nhóm đó trên màn hình quầy.
- Đã lỡ nhập sai: đơn hoàn tất không xóa được và quy tắc của quán cấm xóa. Báo chủ quán, không tự xóa, không khôi phục bản sao lưu cũ.

## Điều cần biết

- Đơn đứng tên tài khoản chủ quán; ghi chú đơn nói rõ nhập từ sổ tay, nhật ký ghi giờ nhập thật.
- Sổ không ghi bàn thì công cụ lấy bàn trống và nói rõ trong ghi chú đơn.
- Đơn của ngày đã qua được ghi giờ ngay sau đơn cuối của ngày đó, để không lẫn vào giờ bán thật.
