# Bộ AI Kit F&B — 5 Google Gemini Gems & Sổ tay NotebookLM

Bộ tài liệu này biến kiến thức từ *Google Gemini Toàn Tập (Tái Bản 2026)*, *Kiếm Tiền Bằng Claude AI*, *AI 5.0* và *Claude AI Thực Chiến* thành công cụ **dán vào là chạy ngay** cho quán **An Nam Cafe**, dịch vụ **Số hóa sổ tay (`SoHoaSoTay`)** và khách mua phần mềm POS/QR.

## Trong thư mục này có gì?
- [bo-5-gems-fb.md](bo-5-gems-fb.md) — 5 prompt hệ thống hoàn chỉnh để dán thẳng vào **Google Gemini → Gem Manager**.
- [so-tay-notebooklm-fb.md](so-tay-notebooklm-fb.md) — Tài liệu tri thức nền sạch (không mật khẩu, không dữ liệu cá nhân khách hàng) để nạp thẳng vào **Google NotebookLM**, kèm 10 câu hỏi mẫu & kịch bản tạo podcast Audio Overview 5 phút.

## Cách cài đặt nhanh (5 phút)
1. **Tạo 5 Gems trong Google Gemini:**
   - Mở `https://gemini.google.com` → **Khám phá Gems (Gem Manager)** → **Tạo Gem mới**.
   - Đặt tên theo đúng tiêu đề trong `bo-5-gems-fb.md`, chép nguyên khối hướng dẫn dán vào ô **Hướng dẫn (Instructions)** → **Lưu**.
2. **Tạo Sổ tay NotebookLM nội bộ:**
   - Mở `https://notebooklm.google.com` → **Tạo sổ tay mới**.
   - Tải lên:
     - `docs/ai-kit/so-tay-notebooklm-fb.md`
     - `docs/ban-giao.md`
     - `docs/reports/F10.md`
     - `docs/reports/pr2-bao-mat-chuyen-khoan.md`
     - `SoHoaSoTay/giay-to/bo-chay-thu-7-ngay.pdf`
   - Nên tải thêm file SOP pha chế & thực đơn riêng của quán (sau khi bỏ giá vốn nội bộ nếu chia sẻ cho nhân viên).

## Quy tắc bảo mật dữ liệu (BẮT BUỘC)
- **Không** dán tên, số điện thoại, email, địa chỉ của khách hàng thật hay sao kê ngân hàng có tên người chuyển vào Gemini hoặc NotebookLM.
- **Không** dán tệp `app/.env`, `APP_KEY`, `CAFE_BACKUP_KEY`, mật khẩu Gmail/API key hay bản sao lưu `.enc`.
- **Không** giao AI tự tính tiền/thuế/tồn kho chính thức: mọi con số tiền VND, trừ kho BOM và chốt két lấy từ hệ thống phần mềm (các trang `D12`, `D13`, `D08`, `D09`, `F10`).
- **Tắt huấn luyện mô hình** trong phần cài đặt quyền riêng tư của tài khoản trước khi dán số liệu nội bộ của quán.
