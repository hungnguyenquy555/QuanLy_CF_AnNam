# An Nam Café — Kế hoạch nâng cấp mẫu thử lấy vận hành QR làm trọng tâm

## Phạm vi và mức độ xác minh

Đối chiếu mã nguồn hiện có, tài liệu SRS và video “Luồng Nghiệp Vụ An Nam Cafe.mp4”. Video dài 362,112 giây, 1920 × 1080, 30 FPS, có âm thanh. Đã lấy mẫu hình trên toàn bộ thời lượng và xem kỹ đoạn xác nhận lượt gọi. Chưa có video StudentMS để đối chiếu phong cách. Chưa xác nhận được bằng thực nghiệm mọi tích hợp bên ngoài hay hiệu năng giờ cao điểm.

Kết quả kiểm thử nền trước khi sửa giao diện kết nối đạt 476 test, 8.811 assertions. Lần chạy đầu vượt giới hạn PHP 128 MB. Chạy lại bằng `php -d memory_limit=768M vendor/phpunit/phpunit/phpunit --no-progress` thành công. Đây là kiểm thử tự động, chưa thay thế chạy thử tại quán.

## 1. Định vị sản phẩm

Một hệ thống điều hành phục vụ tại quán cho chủ quán và nhân viên. QR giảm thời gian ghi món và giúp mỗi yêu cầu gắn với bàn, phiên phục vụ, lượt gọi và người xử lý. Khách sử dụng màn gọi món ngắn gọn. Quầy nắm quyền xác nhận và xử lý ngoại lệ.

Thước đo chính là giảm yêu cầu bị bỏ sót, giảm món gửi trùng, giảm thời gian từ khách gửi đến quầy nhận, đảm bảo tiền và kho đối chiếu được. Số lượng module và vẻ đẹp dashboard là tiêu chí hỗ trợ.

## 2. Luồng mục tiêu

```mermaid
flowchart TD
    A[QR đúng bàn] --> B[Khách gửi một lượt gọi]
    B --> C[Quầy thấy bàn, món, ghi chú, thời gian chờ]
    C --> D{Kiểm tra giá, món còn bán, nguyên liệu và phiên bàn}
    D -->|Không phục vụ được| E[Từ chối có lý do, khách nhận kết quả]
    D -->|Xác nhận| F[Giữ nguyên liệu, tạo phiếu pha chế]
    F --> G[Bắt đầu pha, tiêu hao đúng một lần]
    G --> H[Pha xong, đưa vào hàng chờ mang ra]
    H --> I[Nhân viên giao món, xác nhận đã phục vụ]
    I --> J{Gọi thêm}
    J -->|Có| B
    J -->|Không| K[Thu ngân đối chiếu và thu tiền]
    K --> L[In chứng từ, kết thúc phiên bàn]
    L --> M[Đối soát ca, doanh thu và kho]
```

Đặt món và thanh toán phải có trạng thái riêng. QR mở thực đơn không đồng nghĩa đã nhận đơn, thanh toán chuyển khoản không đồng nghĩa đã thu tiền. Gọi thêm tạo lượt mới trong phiên bàn đang phục vụ.

## 3. So sánh dự án cũ và hướng mới

| Nội dung | Dự án hiện có | Hướng nâng cấp | Vị trí thực hiện |
|---|---|---|---|
| Trọng tâm | Nhiều màn theo module | Hàng việc cần xử lý theo ca phục vụ | `/staff`, màn pha chế, chi tiết bàn |
| QR | Có gửi món và theo dõi lượt gọi | Đo thời gian tiếp nhận, làm rõ bàn và phiên, phục hồi khi mất mạng | Màn QR và quầy |
| Mạng | Tự tải lại mỗi 5 giây, lỗi trước đây im lặng | Hiện kết nối, báo dữ liệu có thể cũ, tự thử lại | `staff/partials/live-refresh` |
| Quầy | Sơ đồ bàn và hàng việc | Ưu tiên chờ xác nhận, quá hạn, chờ mang ra, gọi hỗ trợ | `/staff` |
| Pha chế | Phiếu theo lượt gọi, trạng thái món | Đối chiếu SLA, rõ gọi thêm, người phụ trách và ngoại lệ | C01 |
| Khách | Menu, tài khoản và các kênh bán hàng | QR không bắt đăng ký, ít bước, kết quả gửi rõ ràng | A03–A05 |
| Kho | Reserve, consume, release, lô và chứng từ | Xác minh xuyên luồng, cảnh báo thiếu, tránh trừ hai lần | C03–C06 |
| Tiền | Thanh toán, hoàn tiền, ca và sổ quỹ | Đối soát trạng thái chờ, thu nhiều lần, chống trùng callback | B04–B06, D08–D13 |
| Quản trị | Menu điều hướng dài | Nhóm chức năng theo vai trò và tần suất | Layout, RBAC |
| Video | 7 chương, nhiều sơ đồ và chữ lớn | Tăng diện tích giao diện thật, thao tác có kết quả và lời giải thích | Bộ hướng dẫn |

Giữ nguyên các bất biến về tiền nguyên VND, kho chính xác, phân quyền ở server, audit, chứng từ đảo và idempotency. Không xóa chức năng đã dùng chỉ để làm menu ngắn hơn.

Đưa CRM sâu, payroll, tài sản, marketing tự động, nhiều chi nhánh và AI ra khỏi đường đi hàng ngày của thu ngân. Các phần này vẫn có thể nằm trong quản trị. Chưa đủ bằng chứng để loại bỏ khỏi mã nguồn.

Phần thừa nằm ở việc hiển thị quá nhiều nghiệp vụ cùng một lúc và thao tác lặp giữa các màn. Phần thiếu cần xác minh gồm khả năng vận hành khi gián đoạn mạng, đo thời gian xử lý, in trên thiết bị thật, khôi phục sao lưu, kiểm thử đồng thời và đối soát tích hợp thật.

## 4. Kế hoạch theo mốc nghiệm thu

| Mốc | Công việc | Điều kiện hoàn thành | Ước lượng |
|---|---|---|---|
| M0 — Chốt nền | Lưu bản sao dữ liệu, lập danh sách route đang dùng, test nền, phân biệt mẫu và thật | Có bản sao khôi phục và danh sách lỗi có thể tái hiện | 1–2 ngày |
| M1 — QR ổn định | Phiên bàn, gửi trùng, nhiều điện thoại, mạng mất rồi trở lại, giá đổi, hết món | Các kịch bản QR dưới đây chạy qua UI và DB | 3–5 ngày |
| M2 — Quầy và pha chế | Hàng việc ưu tiên, trạng thái kết nối, SLA, giao một phần, gọi thêm | Không bỏ sót phiếu khi tải lại hoặc đổi vai trò | 3–5 ngày |
| M3 — Tiền và kho | Thu nhiều lần, hủy trước/sau pha, hoàn tiền, tồn theo lô, ca lệch | Tiền, kho, chứng từ và báo cáo khớp cho cùng dữ liệu | 4–6 ngày |
| M4 — Thiết bị thật | Điện thoại, máy quầy, máy in, Wi-Fi, backup/restore, quyền nhân viên | Chạy nguyên ca thử, ghi lỗi và xử lý lỗi ưu tiên | 3–5 ngày |
| M5 — Đóng gói mẫu thử | Hướng dẫn cài, dữ liệu mẫu có đánh dấu, video, checklist vận hành | Người chưa sử dụng tự hoàn thành đơn và chốt ca theo hướng dẫn | 2–3 ngày |

Ước lượng cho một người làm liên tục, cần điều chỉnh sau M0. Mốc hoàn thành được quyết định bằng kết quả nghiệm thu, không bằng thời gian ước lượng.

## 5. Các tình huống phải kiểm tra

1. Một bàn, hai điện thoại gửi đồng thời. Không ghi đè và không làm mất lượt gọi.
2. Bấm gửi hai lần hoặc mạng chậm khiến khách gửi lại. Một khóa yêu cầu tạo đúng một lượt.
3. Quầy mất mạng. Có cảnh báo, dữ liệu đang xem không được hiểu là mới, kết nối lại lấy bù.
4. Đóng phiên bàn rồi khách dùng đường dẫn cũ. Không xem hoặc ghi nhầm đơn của khách sau.
5. Đổi giá sau khi khách mở menu. Hiển thị và kiểm tra chênh lệch trước xác nhận.
6. Thiếu nguyên liệu hoặc lô hết hạn. Không xác nhận vượt lượng có thể dùng.
7. Hai nhân viên bắt đầu pha cùng một món. Trừ kho đúng một lần.
8. Hủy trước pha giải phóng giữ chỗ. Hủy sau pha ghi hao hụt, không cộng nguyên liệu đã dùng vào tồn.
9. Pha xong một phần. Chỉ món thực sự xong được đưa vào hàng mang ra.
10. Gọi thêm sau khi đã phục vụ. Tạo phiếu mới, không in lại món cũ.
11. Thanh toán một phần, chuyển khoản đang chờ và callback lặp. Không thu trùng, không hoàn tất sớm.
12. Chuyển/gộp bàn có giảm giá, có tiền đã thu. Chặn hoặc phân bổ theo quy tắc đang có, có audit.
13. Chốt ca lệch tiền. Bắt buộc ghi lý do, giữ chứng từ đã chốt.
14. Khôi phục một bản sao lưu vào môi trường riêng. Đối chiếu số đơn, tổng tiền và tồn.
15. Thu ngân truy cập API quản trị bằng đường dẫn trực tiếp. Máy chủ từ chối.

## 6. Chỉ tiêu thử nghiệm đề xuất

- Không mất hoặc trùng lượt gọi trong 100 lượt gửi có chủ động ngắt mạng và thử lại.
- Với cơ chế polling hiện tại, quầy nhận cập nhật trong khoảng một chu kỳ 5 giây cộng thời gian xử lý khi mạng tốt. Mục tiêu nghiệm thu ban đầu P95 dưới 7 giây trên mạng quán, phải đo trước khi khẳng định.
- Không có chênh lệch tiền/kho không giải thích được trong dữ liệu ca thử.
- Nhân viên mới hoàn thành luồng đơn tại bàn sau tối đa 15 phút hướng dẫn, cần thử với người sử dụng thật.
- Không lấy số test xanh làm bằng chứng về khả năng chịu tải hoặc mức độ sẵn sàng triển khai thật.

## 7. Thay đổi đã thực hiện trong lượt rà soát này

`app/resources/views/staff/partials/live-refresh.blade.php` hiển thị trạng thái kết nối. Khi pulse hoặc HTML cập nhật lỗi, giữ dữ liệu đang xem, hiện cảnh báo và tiếp tục thử. Chỉ ghi nhận fingerprint mới sau khi có vùng HTML hợp lệ. Tránh trường hợp đánh dấu đã cập nhật dù nội dung mới không tải được.

Mỗi lượt đồng bộ có thời hạn 10 giây bằng AbortController để một kết nối treo không làm khóa toàn bộ vòng cập nhật tiếp theo.

Sau thay đổi, kiểm thử pulse hiện có đạt 1 test/8 assertions. Kiểm thử JavaScript `node --test tests/live-refresh.test.cjs` đạt, bao phủ mất mạng, HTML cập nhật thiếu vùng nội dung, giữ dữ liệu cũ và tải bù cùng fingerprint khi kết nối lại. Biên dịch toàn bộ Blade bằng `php artisan view:cache` thành công.

Các mốc M1–M5 là kế hoạch đề xuất. Không tuyên bố đã hoàn thành mọi mục trong bảng hoặc toàn bộ 1.034 chức năng của SRS.

## 8. Đối chiếu sản phẩm thị trường

KiotViet và Sapo có tài liệu về quy trình QR nối về POS để nhân viên xử lý. Đây là tham chiếu cho tổ chức luồng và tính liên tục khi phục vụ. Không có đủ dữ liệu trong lượt đánh giá này để so sánh độ ổn định, giá thành hoặc toàn bộ tính năng giữa các sản phẩm.

- https://www.kiotviet.vn/huong-dan-su-dung-kiotviet/fnb-thuc-don-dien-tu/goi-mon-qua-ma-qr
- https://help.sapo.vn/van-hanh-qr-order-tai-ban-tren-ung-dung-sapo-fnb
- https://ipos.vn/web-order/

## 9. Kịch bản video bản quay lại đầy đủ

| Thời gian mục tiêu | Chương | Người thao tác và minh chứng |
|---|---|---|
| 00:00–00:30 | Vai trò | Giới thiệu khách, quầy, pha chế, phục vụ, chủ quán bằng các màn được cấp quyền |
| 00:30–02:15 | Một đơn tại bàn | Bàn 102, 2 cà phê kem muối × 35.000 và 1 capuchino có tùy chọn thành 43.000, tổng 113.000. Chỉ dùng tổ hợp này khi giá trên hệ thống được xác minh |
| 02:15–02:45 | Kênh bán | Tại bàn, tại quầy/mang đi, web, giao hàng và đặt bàn. Đặt bàn là quy trình giữ chỗ, không mô tả như một nguồn doanh thu độc lập |
| 02:45–03:45 | Tình huống | Gọi thêm, hết món, hủy trước/sau pha, chuyển bàn, giảm giá, hoàn tiền |
| 03:45–04:25 | Ca và két | Mở ca, thu thực tế, kiểm đếm, chênh lệch và chốt |
| 04:25–05:15 | Kho và mua hàng | Duyệt mua, nhận hàng, ghi sổ, lô/hạn dùng, giữ/trừ/giải phóng |
| 05:15–06:00 | Quản trị và tổng kết | Menu, quyền, báo cáo, audit, cấu hình, phân biệt dịch vụ đã cấu hình và chưa cấu hình |

Mỗi cảnh quay lại cần ghi trước vai trò, URL, nhãn nút thật, dữ liệu trước/sau, tọa độ click và thời điểm lời đọc. Không thêm vòng click vào ảnh tĩnh để giả làm thao tác đã thực hiện. Phụ đề hai dòng ở vùng riêng, tên nút màu vàng, màn ứng dụng chiếm 80–90% chiều rộng, zoom 130–180% khi chữ nguồn đủ nét.

## 10. Phạm vi bản biên tập từ nguồn

Script `scripts/enhance-business-video.py` xuất `AnNamCafe_HuongDanNghiepVu.mp4` bằng video gốc. Giữ âm thanh, phụ đề và 7 chương theo thời gian gốc, mở rộng vùng giao diện quầy trong cảnh xác nhận và thêm nhận diện. Bản này không thay thế bản quay lại đầy đủ ở mục 9. Chưa có StudentMS, chưa thu lại lời đọc, chưa thêm phụ đề có từ khóa tô màu riêng, chưa xác minh toàn bộ click và nhập từng ký tự. Các giới hạn này phải được báo cùng video.
