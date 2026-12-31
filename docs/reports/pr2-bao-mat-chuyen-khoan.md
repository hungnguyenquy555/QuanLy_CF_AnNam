# PR 2 — Bảo mật mở web (HTTPS, CAPTCHA) & đối chiếu chuyển khoản tự động

Thực hiện ngày `2026-12-31` trên nhánh `main`. Không thêm migration, không thêm thư viện `composer.json`/`package.json`.

## Đã triển khai
| Hạng mục | Tệp chính | Cấu hình `.env` |
|---|---|---|
| Ép HTTPS & tin tưởng reverse proxy | `app/Http/Middleware/EnsureHttps.php`, `bootstrap/app.php`, `Providers/AppServiceProvider.php` | `CAFE_FORCE_HTTPS=true`, `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE=true` |
| Chống robot Cloudflare Turnstile (đăng nhập nhân viên, đăng nhập/đăng ký/quên mật khẩu khách) | `app/Support/TurnstileCaptcha.php`, `resources/views/partials/captcha-widget.blade.php`, `CafeController::login`, `CustomerAccountController` | `CAPTCHA_SITE_KEY`, `CAPTCHA_SECRET_KEY` (tự bật khi điền đủ cả 2 khóa) |
| Webhook đối chiếu chuyển khoản tự động (SePay & JSON chuẩn, `DH<id>`, chống trùng `bank_transaction_id`) | `app/Http/Controllers/BankTransferWebhookController.php`, `routes/web.php` (`POST /api/webhooks/bank-transfer`) | `BANK_WEBHOOK_SECRET`, `BANK_WEBHOOK_ACCOUNT` (tự tắt trả `503` khi để trống) |

## Quy tắc an toàn
- Mặc định ở máy quán (local LAN HTTP): cả 3 tính năng đều tắt tự động, không ảnh hưởng vận hành hiện tại.
- CAPTCHA chạy **trước** khi kiểm tra mật khẩu và **trước** khi tăng bộ đếm khóa tạm tài khoản.
- Webhook chuyển khoản: xác thực secret bằng `hash_equals`, chặn số thập phân (`422`, BR-02), kiểm tra chiều tiền vào và số tài khoản nhận, bọc trong `DB::transaction`, ưu tiên nâng cấp dòng `pending` khớp số tiền thay vì tạo trùng, ghi `audit_logs` cho `order.paid_webhook`, `bank_webhook.unmatched`, `bank_webhook.mismatch`.

## Kiểm thử
- `tests/Feature/F09/Pr2SecurityAndBankWebhookTest.php`.
