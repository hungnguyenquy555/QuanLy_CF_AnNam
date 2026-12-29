# Hướng dẫn: Antigravity viết code — Claude review

Mô hình: **1 Tổng chỉ huy (`chief`) → 5 Trưởng phân hệ (`lead-*`) → 54 Worker (`w-*`)**, tất cả chạy trong Antigravity 2.0.
Claude không viết code: Claude review từng Pull Request trên GitHub. Chủ dự án là người duy nhất merge.

## 0. Chuẩn bị (một lần)

1. PR #2 đã gộp vào `main` ngày 2026-12-29. Từ ngày này kho chỉ còn nhánh `main`: tạo nhánh làm việc mới từ `main`, gộp xong thì xóa nhánh.
2. Giải nén bộ này vào `D:\QuanLy_CF_AnNam\` (ghi đè `CLAUDE.md`). Kết quả:
   ```
   D:\QuanLy_CF_AnNam\
     CLAUDE.md                                   (đã bỏ lớp vỏ PowerShell @' ... '@)
     Coffee_Management_System_SRS_Functional_Specification.md
     .agents\agents\chief.md, lead-*.md, w-*.md  (60 agent)
     docs\antigravity\  docs\routes-proposals\  docs\contract-requests\  docs\reports\
   ```
3. Commit và push lên `main`. **Bắt buộc**: các lead tạo worktree từ `origin/main`, nên bộ agent phải có trên GitHub.
   ```powershell
   cd D:\QuanLy_CF_AnNam
   git checkout main; git pull
   git add CLAUDE.md Coffee_Management_System_SRS_Functional_Specification.md .agents docs
   git commit -m "Cấu hình 60 agent Antigravity"
   git push
   ```
4. Trong Antigravity 2.0 (Agent Manager): tạo **Project** trỏ vào `D:\QuanLy_CF_AnNam`. Bật quyền chạy lệnh (php, composer, git, gh) và quyền git push.
5. Kiểm tra Antigravity đã thấy các agent: gõ `/agents` → phải có `chief`, 5 `lead-*`, 54 `w-*`. Chọn **`chief` làm agent chính**.
6. Kiểm tra máy có: `php -v` (8.4), `composer`, `git`, `gh auth status` (để lead mở PR).

## 1. Chạy thử với 1 worker (15 phút — đừng bỏ qua)

Lỗi cấu hình phát hiện sớm thì rẻ. Trong Agent Manager, mở hội thoại mới với agent chính là `chief`, dán:

> Chạy thử: gọi `w-d01` bằng invoke_subagent (workspace: branch) với prompt "Chỉ đọc file agent và SRS mục D01, liệt kê kế hoạch, chưa sửa file nào, chạy `php artisan test tests/Feature` rồi báo kết quả."

Nếu subagent bị treo ngay khi khởi động: tên công cụ trong `tools:` không khớp phiên bản của bạn. Xóa dòng `- invoke_subagent` (hoặc cả khối `tools:`) trong file agent và thử lại.
Nếu lệnh `php` bị chặn: đổi `commandExecutionPolicy: auto` thành `eager`.

## 2. Giai đoạn 0 — Contract (1 agent, quan trọng nhất)

Prompt cho `chief`:

> Thực hiện **Giai đoạn 0** theo file agent của bạn. Dừng sau khi mở PR `feat/contract`.

Khi PR mở xong → gửi Claude: **"Review PR #<số> giai đoạn 0"**. Claude kiểm tra schema, kiểu tiền/kho, unique/FK, hàm Shared, test.
Sửa theo review → Claude duyệt → **bạn merge**. Chưa merge thì không sang giai đoạn 1: 54 worker sẽ đều xây trên contract này.

## 3. Giai đoạn 1 — V1, chạy song song tối đa (33 worker)

Prompt cho `chief`:

> PR contract đã merge. Thực hiện **Giai đoạn 1** theo file agent của bạn.

Chief gọi 5 lead cùng lúc (mỗi lead một worktree), mỗi lead gọi đồng thời các worker V1 của mình:

| Lead | Worker chạy cùng lúc ở giai đoạn 1 |
|---|---|
| lead-a | w-a01 … w-a05 (5) |
| lead-b | w-b01 … w-b06 (6) |
| lead-c | w-c01 … w-c04 (4) |
| lead-d | w-d01, d02, d03, d05, d08, d09, d12, d13 (8) |
| lead-ef | w-e07, e08, w-f01 … f07, f09 (10) |

Tổng: 1 + 5 + 33 = **39 agent chạy cùng lúc**. Chỉ phần chạy test bị giới hạn 6 lệnh một lúc; viết code thì không giới hạn.

Mỗi lead xong → PR `feat/domain-x` → gửi Claude **"Review PR #<số>"**. Bạn không cần chờ đủ 5 PR mới review.

## 4. Giai đoạn 2 (V2+V3, 19 worker) và Giai đoạn 3 (V4, 2 worker)

Prompt: "Thực hiện **Giai đoạn 2** theo file agent của bạn." — tương tự giai đoạn 1.

## 5. Vòng review với Claude

1. Lead push nhánh, mở PR.
2. Bạn nhắn Claude: `Review PR #12` (hoặc nhiều PR một lần: `Review PR #12 #13 #14`).
3. Claude trả bảng lỗi xếp theo mức nghiêm trọng, có file và dòng.
4. Bạn dán nguyên bảng đó cho lead tương ứng trong Antigravity: "Sửa theo review sau: …".
5. Lead push lên cùng nhánh → nhắn Claude `Review lại PR #12`.
6. Claude ghi "Duyệt" → bạn merge → báo các lead khác `git pull origin main` để rebase.

## 6. Tiết kiệm hạn mức Antigravity

- 60 agent tiêu hao nhiều. Xem `/usage` thường xuyên.
- Worker module đơn giản dùng `model: flash`. Module tiền/kho/quyền (B03, B04, B06, C01, C03, C04, D08, D09, D13, E02–E04, F02, F04, F09, A05) dùng `pro`. Có thể chỉnh trong từng file.
- Hết hạn mức giữa chừng: các agent khác vẫn giữ worktree. Khi có lại, dùng `/resume` để tiếp tục.

## 7. Khi có sự cố

| Triệu chứng | Cách xử lý |
|---|---|
| Worker sửa file ngoài ranh giới | Lead tự phát hiện ở bước `git status`; nếu lọt vào PR, Claude sẽ đánh dấu. |
| Nhiều worker cần cùng một cột/bảng | Ghi `docs/contract-requests/`, chief làm PR `feat/contract-2`. |
| Máy chậm/treo | Giảm giới hạn test xuống 4 trong `CLAUDE.md` mục 6. |
| Xung đột khi merge | Merge PR nhỏ trước, lead còn lại `git rebase origin/main`. |
