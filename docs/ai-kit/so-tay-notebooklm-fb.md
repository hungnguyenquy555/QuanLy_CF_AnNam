# Sổ tay tri thức nền cho Google NotebookLM — Hệ thống quản lý quán cà phê

> Tài liệu này sạch 100% (không mật khẩu, không khóa mã hóa, không dữ liệu cá nhân khách hàng). Tải trực tiếp file này lên Google NotebookLM cùng các file tham khảo bên dưới để hỏi đáp chính xác có trích dẫn nguồn và tạo podcast hướng dẫn.

## 1. Tài liệu nên nạp kèm vào cùng một Sổ tay NotebookLM
- `docs/ai-kit/so-tay-notebooklm-fb.md` (file này)
- `docs/ban-giao.md` (quy trình demo sạch, đóng gói, cài đặt và cập nhật cho quán khác)
- `docs/reports/F10.md` (tài liệu Trợ lý cuối ngày Offline + Gemini API)
- `docs/reports/pr2-bao-mat-chuyen-khoan.md` (HTTPS, Cloudflare Turnstile CAPTCHA, Webhook đối chiếu chuyển khoản)
- `SoHoaSoTay/giay-to/bo-chay-thu-7-ngay.pdf` (quy trình chạy thử 7 ngày & giấy đồng ý cho dịch vụ Số hóa sổ tay)
- *Tùy chọn riêng của từng quán:* menu giá bán hiện hành, định lượng pha chế chuẩn, nội quy ca làm việc.

## 2. Tổng quan hệ thống
Hệ thống quản lý quán cà phê gồm 6 phân hệ chính, thiết kế cho mô hình mỗi quán một bản cài & cơ sở dữ liệu độc lập:

- **Phân hệ A — Website & Đặt món QR:** trang chủ, thực đơn, giỏ hàng, quét QR tại bàn, đặt món mang đi/giao hàng, đặt bàn trực tuyến, tài khoản khách hàng (có khóa tạm khi sai mật khẩu 5 lần + hỗ trợ CAPTCHA), tin tức & đánh giá.
- **Phân hệ B — Bán hàng POS:** màn hình bán tại quầy, sơ đồ bàn & khu vực (chuyển/gộp bàn), quản lý đơn hàng, thanh toán tiền mặt/VietQR/đối soát chuyển khoản tự động (`DH<id>`), hóa đơn & phiếu in, mở/đóng ca két tiền.
- **Phân hệ C — Vận hành KDS & Kho:** màn hình pha chế KDS (làm lại có ghi hao hụt), nguyên vật liệu, công thức BOM (có phiên bản hẹn giờ), quản lý kho theo lô & kiểm kê định kỳ, nhà cung cấp, mua/nhập/trả hàng, tiếp nhận đặt bàn, giao hàng.
- **Phân hệ D — Quản trị kinh doanh:** danh mục, sản phẩm & giá vốn, size/topping/tùy chọn, combo (giao diện trực quan nhóm món tự chọn), hồ sơ nhân viên, lịch làm & chấm công QR động, bảng lương, thu chi, sổ quỹ & dòng tiền, công nợ (khách/NCC), tài sản & thiết bị (khấu hao, bảo hành, bảo trì, liên kết phiếu chi D08), Dashboard tổng quan, báo cáo thống kê.
- **Phân hệ E — CRM & Marketing:** hồ sơ khách hàng, thành viên/tích điểm/thẻ trả phí, khuyến mãi, voucher, CMS website, SEO.
- **Phân hệ F — Quản trị hệ thống:** xác thực 2 lớp (TOTP/email), phân quyền RBAC chi tiết ở server, thông báo tự động & thủ công, nhật ký kiểm toán bất biến (Audit Log), cấu hình thương hiệu White-label (đổi tên, logo, màu theo từng quán), sao lưu mã hóa tự động (local + USB/Drive), đa chi nhánh, và **Trợ lý cuối ngày (F10)**.

## 3. Các quy tắc nghiệp vụ cốt lõi (Bắt buộc tuân thủ)
1. **Tiền tệ (BR-02):** Tiền VND luôn là số nguyên (`int`/`BIGINT`). Mọi tính toán giá, giảm giá, phân bổ combo, hoàn tiền, thuế, công nợ đều chạy tại server — không giao cho AI tự tính nhẩm.
2. **Kho & BOM (BR-03):** Số lượng nguyên liệu lưu 3 chữ số thập phân (`DECIMAL(12,3)` / milli). `Khả dụng = Tồn thực - Đang giữ`.
   - Xác nhận đơn → giữ nguyên liệu (`reserve`).
   - Bắt đầu pha → trừ kho 1 lần (`consume`).
   - Hủy **trước** khi pha → trả lại lượng giữ (`release`).
   - Hủy **sau** khi pha → ghi nhận **hao hụt**, tuyệt đối không cộng ngược vào tồn kho.
3. **Bất biến & Nhật ký (BR-04):** Không xóa cứng đơn đã xác nhận, phiếu kho/thu chi đã ghi sổ, ca đã chốt hay nhật ký Audit Log. Sửa sai bằng chứng từ đảo/bù có lý do.
4. **Chống trùng lặp (BR-06):** Mọi thao tác tạo đơn, thanh toán, chi phí, webhook chuyển khoản đều kiểm tra khóa chống trùng (`idempotency_key` / `bank_transaction_id`) trong `DB::transaction()`.
5. **Phân quyền giá vốn & lợi nhuận:** Giá vốn, chi phí, lãi gộp/hoạt động, số dư quỹ, công nợ và thông tin ngân hàng NCC chỉ mở cho **Chủ quán** và **Kế toán**. Vai trò Quản lý và nhân viên khác bị chặn ở server (403) và ẩn trên cả HTML/JSON/lịch sử báo cáo F10.
6. **Chính sách dữ liệu AI & Pháp lý:**
   - Trợ lý cuối ngày F10 chạy 100% Offline bằng quy tắc nội bộ khi chưa cấu hình `GEMINI_API_KEY`; khi bật Gemini API cũng chỉ gửi số liệu tổng hợp (không gửi tên/SĐT/email khách).
   - Bảng số hóa sổ tay và phần mềm hỗ trợ quản trị nội bộ, không thay thế hóa đơn điện tử hay tờ khai thuế chính thức.

## 4. Quy trình mở bán & hỗ trợ hai hướng sản phẩm
- **Dịch vụ Số hóa sổ tay (`SoHoaSoTay`):**
  1. Chọn quán đang ghi tay (15–60 lượt/ngày, có đếm két, 1 tài khoản chuyển khoản).
  2. Ký giấy đồng ý 7 ngày trước khi nhận ảnh đầu tiên (cam kết không nhận tên/SĐT khách).
  3. Mỗi tối nhận ảnh trang sổ + 3 số (đầu ca, đếm két, tổng chuyển khoản).
  4. Chạy `so-hoa kiem` → gom mọi câu hỏi hỏi đúng 1 lần → `so-hoa xuat` trả phiếu ảnh + Excel tháng + tin nhắn Zalo.
  5. Ngày thứ 7 đánh giá số phút/ngày (< 15 phút), tỉ lệ sai (< 1%) và hỏi giá trị trước khi báo giá gợi ý 490.000 ₫/tháng.
- **Bán phần mềm White-label:**
  1. Demo bằng `mo-ban-demo.bat` (dữ liệu giả sạch 60 ngày, tuyệt đối không dùng dữ liệu quán thật).
  2. Đóng gói từ Git bằng `php artisan cafe:package` (tự soát loại bỏ `.env`, dữ liệu, khóa, bản sao lưu, ảnh `provided-*`).
  3. Cài ở máy quán mới bằng `chay-web.bat` (tự chạy `cafe:install`, chủ quán tự nhập mật khẩu, nhắc cất `APP_KEY` và `CAFE_BACKUP_KEY`).
  4. Khi quán mở web ra internet: bật `CAFE_FORCE_HTTPS`, `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE`, khóa `CAPTCHA_*` (Turnstile) và `BANK_WEBHOOK_*` (đối chiếu chuyển khoản tự động).

## 5. 10 câu hỏi mẫu hay nhất để hỏi trong NotebookLM
1. "Tóm tắt quy trình mở ca, bán hàng, hủy món trước/sau khi pha và chốt ca cho nhân viên mới trong 1 trang."
2. "Vì sao phần mềm không cho xóa đơn đã xác nhận hay phiếu chi đã ghi sổ? Khi thu ngân bấm nhầm thì xử lý thế nào?"
3. "Quyền của Quản lý khác gì Chủ quán và Kế toán ở các màn báo cáo, tài sản, công nợ và Trợ lý cuối ngày?"
4. "Nếu quán chưa cấu hình `GEMINI_API_KEY` thì Trợ lý cuối ngày F10 hoạt động như thế nào?"
5. "Liệt kê những gì tuyệt đối không được đưa vào gói bàn giao khi bán phần mềm cho quán khác."
6. "Kể tên 4 câu hỏi sàng lọc trước khi nhận quán chạy thử 7 ngày dịch vụ Số hóa sổ tay."
7. "Khi nào cần bật HTTPS, Turnstile CAPTCHA và Webhook chuyển khoản? Cần điền những biến `.env` nào?"
8. "So sánh cách chống trùng lặp thanh toán giữa thu tại quầy và Webhook chuyển khoản ngân hàng."
9. "Khi nâng cấp phần mềm cho quán đang chạy, các bước bắt buộc để không mất dữ liệu là gì?"
10. "Tạo bảng câu hỏi kiểm tra 5 phút cho thu ngân mới trước khi cho đứng ca chính."

## 6. Prompt tạo Podcast **Audio Overview** tiếng Việt (dùng để đào tạo nhân viên / gửi khách xem thử)
> Dán vào ô **Customize** của tính năng Audio Overview trong NotebookLM:

```text
Hãy thảo luận bằng tiếng Việt tự nhiên, dễ nghe như hai người chủ quán trò chuyện khoảng 5 phút.
Tập trung giải thích 3 điều thực tế nhất:
1. Quy trình 1 ngày vận hành quán gọn gàng từ lúc mở ca, nhận đơn QR/POS, pha chế trừ kho, đến chốt két và đọc bản tin Trợ lý cuối ngày lúc 22:00.
2. Những nguyên tắc giữ tiền và giữ dữ liệu an toàn (vì sao không xóa chứng từ, vì sao hủy sau khi pha phải ghi hao hụt, và không gửi thông tin cá nhân khách ra AI).
3. Sự khác biệt giữa dịch vụ Số hóa sổ tay cho quán nhỏ mới bắt đầu và gói phần mềm quản lý đầy đủ khi quán muốn mở rộng.
Tránh đọc tên file hay thuật ngữ lập trình khó hiểu.
```
