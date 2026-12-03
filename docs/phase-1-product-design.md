# An Nam Cafe — Thiết kế nghiệp vụ giai đoạn 1

**Ngày lập:** 02/12/2026  
**Trạng thái:** Bản đề xuất để chủ quán duyệt, chưa triển khai  
**Nguồn:** Trao đổi về quy trình quán và `Coffee_Management_System_SRS_Functional_Specification.md`  
**Phạm vi:** Một quán, khách gọi món bằng QR tại bàn, nhân viên xác nhận và pha chế, khách thanh toán tại quầy.

## 1. Mục tiêu và thông tin đã xác nhận

### Đã xác nhận từ chủ quán

- Quy trình hiện tại: khách gọi món tại quầy, nhân viên pha và mang món ra bàn, khách uống xong quay lại quầy thanh toán.
- Quy trình mong muốn: khách ngồi tại bàn, quét QR của bàn để chọn món; nhân viên tại quầy thấy bàn và món đã gọi, pha chế và mang đến bàn.
- Nền tảng được chọn: PHP, Laravel, MySQL.
- Giai đoạn này chỉ chốt nghiệp vụ và thiết kế, chưa viết hệ thống.

### Giả định tạm thời để thiết kế

- Khách tiếp tục thanh toán tại quầy sau khi dùng món; chưa có thanh toán trên điện thoại.
- Một bàn có thể có nhiều người quét QR. Mọi lượt gọi món cùng phiên bàn được cộng vào một hóa đơn bàn; khách không xem thông tin riêng của người khác.
- Mỗi lượt khách gửi món cần nhân viên tại quầy xác nhận trước khi chuyển đến pha chế.
- Khi món hết, nhân viên từ chối món/lượt gọi có lý do; khách chọn lại. Không tự thay món hoặc tự đổi giá.
- Mỗi bàn chỉ có một phiên phục vụ đang mở. Có thể tự tạo phiên chờ khi khách gửi yêu cầu đầu tiên; nhân viên xác nhận và kích hoạt phiên.
- Chưa bật đặt bàn, giao hàng, tích điểm, voucher, chia hóa đơn hoặc thanh toán trực tuyến.

Các giả định trên cần được xác nhận trước khi khóa giao diện và lập trình. Không nhập dữ liệu menu, giá, bàn hoặc giờ mở cửa minh họa vào môi trường thật.

## 2. Luồng phục vụ mục tiêu

```mermaid
flowchart TD
    A[Khách ngồi tại bàn] --> B[Quét QR bàn]
    B --> C[Chọn món và gửi lượt gọi]
    C --> D[Yêu cầu chờ nhân viên quầy]
    D -->|Từ chối, nêu lý do| E[Khách sửa và gửi lại]
    E --> D
    D -->|Xác nhận| F[Ticket pha chế]
    F --> G[Đang pha]
    G --> H[Sẵn sàng]
    H --> I[Nhân viên mang đến bàn]
    I --> J{Gọi thêm?}
    J -->|Có| B
    J -->|Không| K[Khách ra quầy thanh toán]
    K --> L[Thu ngân ghi nhận tiền và đóng đơn]
    L --> M[Đóng phiên, bàn trở lại trống]
```

### Quy tắc vận hành

1. QR tĩnh chỉ nhận diện bàn và mở menu. Nó không phải quyền xem hóa đơn hoặc quyền tự xác nhận món.
2. Khách thấy giá dự kiến trong giỏ. Máy chủ kiểm tra lại giá, tùy chọn và món còn bán khi gửi và khi nhân viên xác nhận. Nếu thay đổi, khách/nhân viên phải thấy chênh lệch trước khi tiếp tục.
3. Một lần gửi tạo **một lượt gọi** (`order_batch`) có mã chống gửi trùng. Gọi thêm tạo lượt mới, không gửi lại món cũ đến quầy pha chế.
4. Nhân viên quầy xem yêu cầu theo thời gian; xác nhận, từ chối có lý do hoặc yêu cầu khách chỉnh. Không để yêu cầu biến mất khi mất kết nối hoặc tải lại trang.
5. Pha chế xử lý theo từng món. Chỉ món đã xác nhận mới vào màn hình pha chế.
6. Nhân viên đánh dấu `đã giao` sau khi mang món tới bàn. Trạng thái pha chế và trạng thái thanh toán là hai luồng khác nhau.
7. Thu ngân ghi nhận thanh toán thực tế tại quầy. Chuyển khoản ở trạng thái chờ cho tới khi được đối chiếu; ảnh chụp giao dịch không phải bằng chứng duy nhất.
8. Chỉ đóng phiên bàn khi các món đã kết thúc và tiền còn phải trả bằng 0, trừ ngoại lệ được chủ/quản lý phê duyệt.

### Quyền truy cập của điện thoại khách

- QR chứa mã bàn ngẫu nhiên, có thể thay khi thất lạc hoặc bị chia sẻ. Chỉ quét QR chưa chứng minh người dùng đang ngồi tại quán.
- Sau khi khách gửi món, điện thoại giữ một mã yêu cầu ngắn hạn để xem **lượt gọi của chính điện thoại đó**. Nhân viên tại quầy phải đối chiếu bàn có khách trước khi xác nhận yêu cầu đầu tiên.
- Nếu muốn khách xem **toàn bộ hóa đơn bàn** trên điện thoại, cần thêm cơ chế cấp quyền phiên riêng (ví dụ mã phiên do nhân viên cung cấp). V1 mặc định để thu ngân xem và đọc tổng tiền tại quầy; điện thoại khách không thấy lượt gọi của người khác.
- Khi đóng bàn, chuyển bàn hoặc thay QR, thu hồi quyền phiên cũ. Hạn chế tốc độ gửi yêu cầu theo bàn, thiết bị và mạng; ghi lại yêu cầu bị từ chối để xử lý lạm dụng.

## 3. Vai trò và quyền V1

| Vai trò | Xem | Thao tác |
|---|---|---|
| Khách tại bàn | Menu công khai, lượt gọi và trạng thái của phiên được cấp quyền | Chọn món, gửi món, gọi thêm, yêu cầu hỗ trợ |
| Nhân viên quầy/thu ngân | Bàn, yêu cầu, đơn, số tiền cần thu | Xác nhận/từ chối, tạo món giúp khách, thu tiền, đóng bàn |
| Pha chế | Ticket đã xác nhận, bàn, tùy chọn và ghi chú món | Bắt đầu pha, báo hết món, đánh dấu sẵn sàng |
| Phục vụ (có thể kiêm quầy) | Bàn và món sẵn sàng | Xác nhận đã giao món |
| Chủ/quản lý | Toàn bộ dữ liệu trong phạm vi quán | Sửa menu/giá/bàn, phân quyền, xem báo cáo, duyệt ngoại lệ |

Mỗi nhân viên dùng tài khoản riêng. Máy chủ kiểm tra quyền cho từng yêu cầu; ẩn nút trên giao diện không thay thế kiểm tra quyền.

## 4. Danh sách màn hình và hành động

| Mã màn hình | Người dùng | Nội dung chính | Hành động chính |
|---|---|---|---|
| G01 — Menu QR | Khách | Tên bàn, danh mục, món, giá, tình trạng còn/hết | Xem món, chọn size/tùy chọn, thêm giỏ |
| G02 — Giỏ và gửi món | Khách | Món, số lượng, ghi chú, tổng dự kiến | Sửa giỏ, gửi yêu cầu, chống bấm lặp |
| G03 — Theo dõi | Khách | Lượt gọi chờ/xác nhận/từ chối, trạng thái món | Xem lý do từ chối, gọi thêm, yêu cầu nhân viên |
| Q01 — Sơ đồ bàn | Quầy | Bàn trống/đang phục vụ/chờ thanh toán, số lượt chờ | Mở bàn, xem đơn, chọn bàn cần xử lý |
| Q02 — Hộp đơn mới | Quầy | Số bàn, thời gian, món, tùy chọn, ghi chú | Xác nhận/từ chối có lý do |
| Q03 — Chi tiết bàn | Quầy | Các lượt gọi, món, tổng tiền, đã thu/còn lại | Gọi thêm giúp khách, xử lý món, mở thanh toán |
| P01 — Pha chế | Pha chế | Ticket theo thời gian, bàn, món và ghi chú | Bắt đầu pha, đánh dấu sẵn sàng, báo sự cố |
| T01 — Thanh toán | Thu ngân | Món hợp lệ, tổng, khoản đã trả, số dư | Thu tiền mặt/chuyển khoản đã xác minh, in phiếu, đóng bàn |
| A01 — Quản trị menu/bàn | Chủ/quản lý | Danh mục, món, giá, tùy chọn, bàn, QR | Thêm/sửa/ẩn, tạo lại QR, xem lịch sử |

### Phác thảo G01/G02 — Điện thoại khách

```text
┌───────────────────────────────┐
│ AN NAM CAFE       Bàn [mã bàn]│
│ [Tìm món]                     │
│ Cà phê | Trà | Khác           │
│ ┌───────────────────────────┐ │
│ │ Ảnh  Tên món   Giá từ ... │ │
│ │      [Chọn món]           │ │
│ └───────────────────────────┘ │
│ ...                           │
│ [Xem giỏ: n món · tổng dự kiến]│
└───────────────────────────────┘

┌───────────────────────────────┐
│ Giỏ hàng — Bàn [mã bàn]       │
│ Món · size · tùy chọn · SL     │
│ Ghi chú cho từng món          │
│ Tổng dự kiến: ... VND         │
│ [Gửi món cho nhân viên]       │
│ Sau gửi: Chờ nhân viên xác nhận│
└───────────────────────────────┘
```

### Phác thảo Q01/Q02 — Màn hình quầy

```text
┌──────────────────────────────────────────────────────┐
│ AN NAM — QUẦY           Yêu cầu mới [n]  [Nhân viên]│
│ Bàn 01 [đang dùng]  Bàn 02 [chờ món]  Bàn 03 [trống]│
├──────────────────────────────────────────────────────┤
│ BÀN 02 · lượt gọi mới · thời gian gửi                 │
│ 2 × [Món A] · [size/tùy chọn] · [ghi chú]             │
│ 1 × [Món B]                                           │
│ Giá/tình trạng được kiểm tra lại                      │
│ [Xác nhận và gửi pha chế] [Từ chối, nhập lý do]       │
└──────────────────────────────────────────────────────┘
```

### Phác thảo P01/T01 — Pha chế và thanh toán

```text
PHA CHẾ: Bàn 02 · lượt #2 → [Món + tùy chọn + ghi chú]
          [Bắt đầu pha] → [Sẵn sàng] → phục vụ [Đã giao]

THANH TOÁN: Bàn 02 → món hợp lệ → tổng phải trả
             tiền đã thu → còn phải trả
             [Thu tiền mặt] [Ghi nhận chuyển khoản đã đối chiếu]
             [In phiếu] [Đóng bàn khi đủ điều kiện]
```

Các phác thảo là bố cục chức năng, chưa phải thiết kế hình ảnh cuối cùng. Tên món và giá trong đó là ký hiệu, không phải dữ liệu quán.

## 5. Trạng thái cần thống nhất

| Đối tượng | Trạng thái V1 | Quy tắc chuyển |
|---|---|---|
| Bàn/phiên | Trống → Chờ xác nhận phiên → Đang phục vụ → Chờ thanh toán → Đóng | Một bàn tối đa một phiên hoạt động |
| Lượt gọi | Nháp → Chờ xác nhận → Đã xác nhận / Từ chối | Lượt đã xác nhận tạo ticket pha chế đúng một lần |
| Món | Chờ pha → Đang pha → Sẵn sàng → Đã giao; nhánh Hủy | Hủy trước/sau pha phải xử lý kho khác nhau |
| Thanh toán | Chưa trả → Trả một phần → Đã trả; hoàn tiền là luồng riêng | Không tự đánh dấu chuyển khoản thành công |

Đơn đã hoàn tất không sửa trực tiếp. Mọi điều chỉnh tiền, hủy món hoặc hoàn tiền cần bản ghi lý do và người thực hiện.

## 6. Dữ liệu cần thu thập từ quán trước khi lập trình

| Nhóm | Dữ liệu cần có | Tình trạng |
|---|---|---|
| Nhận diện | Logo, màu, ảnh quán, tên hiển thị | Chưa được chủ quán cung cấp |
| Liên hệ | Địa chỉ chính xác, bản đồ, số điện thoại, giờ mở cửa/ngày nghỉ | Cần xác minh; thông tin Facebook chưa đủ để khóa |
| Bàn | Mã bàn, khu vực, số chỗ, vị trí và số lượng QR | Chưa được cung cấp |
| Menu | Danh mục, tên món, ảnh, mô tả, giá, size, topping, nóng/lạnh, món tạm hết | Chưa được cung cấp |
| Nhân sự | Danh sách vai trò, ai kiêm quầy/pha chế/phục vụ, quyền duyệt hủy/giảm giá | Chưa được cung cấp |
| Thanh toán | Tiền mặt/chuyển khoản, cách đối chiếu, máy in và mẫu phiếu | Chưa được cung cấp |
| Kho | Nguyên liệu, đơn vị, công thức, tồn đầu, cách xử lý hao hụt | Chưa được cung cấp |
| Hạ tầng | Số thiết bị, chất lượng mạng, máy in, màn hình pha chế, domain/hosting | Chưa được cung cấp |

## 7. Tiêu chí nghiệm thu giai đoạn thiết kế

- [x] Mô tả luồng khách → quầy → pha chế → giao món → thanh toán.
- [x] Xác định vai trò, màn hình, hành động và trạng thái cốt lõi.
- [x] Chỉ rõ dữ liệu thực tế chưa có và các giả định tạm thời.
- [ ] Chủ quán xác nhận các quyết định tại mục 8 và cung cấp dữ liệu tại mục 6.
- [ ] Chốt bản giao diện trực quan cuối cùng trên thiết bị dự kiến sử dụng.
- [ ] Duyệt phạm vi triển khai V1 trước khi chuyển sang giai đoạn lập trình.

### Kịch bản phải đạt trước khi vận hành V1

1. Quét QR bàn A, gửi hai món: quầy thấy đúng bàn A và đúng tùy chọn; pha chế chưa thấy món trước khi quầy xác nhận.
2. Bấm gửi hai lần hoặc mạng tự gửi lại: hệ thống chỉ tạo một lượt gọi.
3. Khách gọi thêm sau khi món cũ đã pha: pha chế chỉ nhận món mới.
4. Hai điện thoại cùng gọi ở một bàn: quầy thấy hai lượt; mỗi điện thoại chỉ xem lượt của mình; hóa đơn quầy cộng đúng một lần.
5. Món hết hoặc giá thay đổi trước xác nhận: yêu cầu không được âm thầm chuyển thành đơn với giá/món khác.
6. Pha chế đánh dấu xong, phục vụ đánh dấu đã giao; tải lại màn hình không làm mất trạng thái.
7. Khách thanh toán tiền mặt tại quầy: tổng tiền và số dư đúng; chỉ một lần ghi nhận dù nhân viên bấm lặp.
8. Chuyển khoản chưa đối chiếu: bàn vẫn còn số dư, không tự đóng.
9. Đóng bàn rồi quét QR cũ: vẫn xem được menu nhưng không xem đơn hoặc đặt vào phiên đã đóng.
10. Mất mạng ở quầy/pha chế rồi kết nối lại: tải được trạng thái mới nhất từ máy chủ, không nhân đôi đơn hoặc món.

## 8. Quyết định cần chủ quán xác nhận

| ID | Câu hỏi | Mặc định đề xuất |
|---|---|---|
| DEC-01 | Khách vẫn thanh toán tại quầy sau khi uống? | Có; chưa thanh toán qua QR |
| DEC-02 | Nhiều điện thoại có được gọi vào cùng một bàn? | Có; gộp vào một hóa đơn bàn |
| DEC-03 | Mỗi lượt gọi thêm có cần nhân viên xác nhận? | Có |
| DEC-04 | Ai đánh dấu món đã giao? | Nhân viên quầy hoặc phục vụ |
| DEC-05 | Món hết xử lý thế nào? | Từ chối có lý do, khách chọn lại |
| DEC-06 | Bàn được mở lúc nào? | Khi có yêu cầu QR đầu tiên, chờ nhân viên xác nhận |
| DEC-07 | Có cần máy in phiếu pha chế và phiếu thu ngay V1? | Chỉ bật nếu quán có thiết bị tương ứng |
| DEC-08 | V1 có cho phép thanh toán một phần/nhiều phương thức? | Hoãn nếu quán chưa dùng thực tế |
| DEC-09 | Có cần theo dõi kho và công thức ngay khi vận hành? | Có theo SRS; chốt mức chi tiết trước lập trình |

## 9. Ranh giới phiên bản

**V1 vận hành:** menu QR, gọi món, nhân viên xác nhận, pha chế, giao món, gọi thêm, thanh toán tại quầy, quản lý bàn/menu, phân quyền, nhật ký thay đổi, báo cáo cơ bản và dữ liệu kho theo phạm vi được duyệt.

**Để sau V1:** đặt bàn/giao hàng trực tuyến, tài khoản khách, tích điểm, voucher, chia hóa đơn, nhiều chi nhánh và AI. Nếu chủ quán cần một mục trong số này từ ngày đầu, phải cập nhật phạm vi và thiết kế trước khi lập trình.

## 10. Liên kết với SRS

- QR và giỏ: A03–A05.
- Bàn, đơn, thanh toán: B02–B04.
- Pha chế và kho: C01–C04.
- Menu, nhân viên, báo cáo: D01–D03, D05, D12–D13.
- Xác thực, phân quyền, audit, bảo mật: F01–F05, F07, F09.
- Quy tắc chung: BR-01 đến BR-06; kiểm thử tương ứng E2E-01 đến E2E-25.

Tài liệu này rút phạm vi từ SRS để phục vụ quy trình thực tế của quán. Các câu trong SRS dành cho người phát triển/AI agent là yêu cầu của tài liệu nguồn, không phải chỉ thị để tự triển khai khi chủ quán mới yêu cầu thiết kế.
