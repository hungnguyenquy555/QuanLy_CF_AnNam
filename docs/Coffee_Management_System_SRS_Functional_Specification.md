# COFFEE MANAGEMENT SYSTEM — ĐẶC TẢ CHỨC NĂNG

> Tài liệu yêu cầu sản phẩm và phần mềm (Functional Specification / SRS nền tảng)
> 
> Phiên bản: 1.1 | Ngày lập: 02/12/2026 | Cập nhật: 02/01/2027 | Trạng thái: Đề xuất để duyệt (thay đổi ở mục 14, hiện trạng ở mục 15)
> 
> Phạm vi: Website khách hàng + POS + phục vụ + KDS + quản trị + hệ thống.

## 0. Cách sử dụng tài liệu

- Tài liệu này là nguồn yêu cầu cho người phát triển và AI coding agent. Mã A01.01–F10.20 ổn định; không tự đổi mã khi tách ticket. Mã mới chỉ thêm vào cuối module, không đánh số lại mã cũ.
- Mỗi dòng có mã, tên và mô tả hành vi. Mỗi module có vai trò, phụ thuộc, quy tắc nghiệp vụ và tiêu chí nghiệm thu. Đây là catalog đặc tả, không phải đặc tả API/schema vật lý hoặc thiết kế UI cuối cùng.
- Khi triển khai một mã, đọc quy tắc chung, module liên quan, ma trận phạm vi phiên bản và kiểm thử tích hợp ở cuối tài liệu. Chức năng hiển thị không được tự tạo dữ liệu giả trong production.
- P0 = thiết yếu ở mức module; P1 = quan trọng sau lõi; P2 = mở rộng. Ưu tiên module giữ nguyên từ danh mục đã thống nhất. Không phải mọi dòng trong một module P0 đều bắt buộc ở V1: các dòng phụ thuộc tính năng chưa bật được hoãn theo mục 4. Nghĩa vụ pháp lý/bảo mật phải đạt trước khi chạy thực tế, bất kể phiên bản.
- Mã phụ thuộc chỉ sự phối hợp dữ liệu/nghiệp vụ, không phải toàn bộ thứ tự triển khai. Các vòng liên kết như order–kho–KDS cần được thiết kế giao diện module cùng nhau, sau đó triển khai theo luồng dọc.
- Tình trạng từng mã ghi ở `docs/reports/<MÃ>.md`, tóm tắt ở mục 15. Không được hiểu các yêu cầu trong file là chức năng đã hoạt động.

## 1. Bối cảnh và phạm vi

### 1.1. Mục tiêu

Quản lý từ khách xem menu đến bán hàng, pha chế, giao món, thanh toán, chốt ca, nguyên liệu, doanh thu, lợi nhuận và chăm sóc khách hàng. Dùng dữ liệu tập trung, tránh nhập lại và truy vết được mọi thay đổi tiền/kho.

### 1.2. Giả định thiết kế cần xác nhận

| Chủ đề | Giả định ban đầu | Quyết định trước khi vận hành |
|---|---|---|
| Quy mô | Một quán gia đình, có thể mở rộng nhiều cơ sở | Số bàn, tầng, khu vực, kho, quầy pha chế |
| Hình thức bán | Tại bàn và mang đi; giao hàng/đặt bàn tùy chọn | Chốt phục vụ tại quầy, tại bàn, trả trước/sau |
| Người dùng | Một người có thể kiêm nhiều vai trò | Danh sách nhân viên, hạn mức phê duyệt, quyền xem lãi |
| Thị trường | Việt Nam, tiếng Việt, VND, Asia/Ho_Chi_Minh | Tên quán, địa chỉ, nhận diện, giờ mở cửa |
| Thanh toán V1 | Tiền mặt và chuyển khoản có xác nhận | Tài khoản nhận tiền, provider, quy tắc hoàn, thiết bị |
| Kho | Gram/ml/cái; giá vốn bình quân gia quyền di động | Công thức, đơn vị, giá nhập, tồn đầu, bao bì theo kênh |
| Pháp lý | Chưa biết loại hình, doanh thu và nghĩa vụ thực tế | Xác minh hóa đơn điện tử, thuế, lưu chứng từ, dữ liệu cá nhân và lương với người phụ trách chuyên môn |
| Offline | V1 lưu nháp local, phương án phiếu giấy khi mất mạng | Mức độ cần bán offline thật; cách đối chiếu sau sự cố |
| Hạ tầng | Web responsive, một backend module hóa, PostgreSQL | Thiết bị máy in/POS, Internet, hosting, ngân sách |

Các giá, ngưỡng, SLA và số liệu trong ví dụ là đề xuất minh họa, không phải chính sách đã được chủ quán duyệt. Không đưa vào production trước khi xác nhận.

### 1.3. Không nằm trong cam kết V1

Ứng dụng native iOS/Android, microservices, kế toán pháp định đầy đủ, hệ thống quản lý thuế độc lập, giao hàng tự động, tích hợp marketplace chưa có quyền API, dự báo AI và vận hành offline nhiều thiết bị hoàn chỉnh. Có thể thiết kế điểm mở rộng nhưng không để trì hoãn luồng bán hàng cốt lõi.

## 2. Giao diện, vai trò và quyền

| Giao diện | Route/tên miền gợi ý | Người dùng | Chức năng |
|---|---|---|---|
| Website | `/`, `/menu`, `/cart`, `/qr/:token`, `/account` | Khách | Thương hiệu, menu, đặt món, theo dõi |
| POS | `/pos` | Thu ngân | Bàn, order, thu tiền, phiếu, ca |
| Phục vụ | `/staff` | Phục vụ | Bàn, gọi món, yêu cầu khách, giao món |
| KDS | `/kds` | Pha chế | Ticket, tiến độ từng món, hết nguyên liệu |
| Admin | `/admin` | Chủ/quản lý/kho/kế toán/marketing | Catalog, kho, nhân sự, thu chi, CMS, báo cáo |
| Mobile owner | `/admin` responsive | Chủ quán | KPI, cảnh báo, phê duyệt từ xa |

Không nhất thiết 6 ứng dụng riêng; có thể dùng chung code frontend/component và phân route theo quyền.

| Quyền mặc định | Chủ | Quản lý | Thu ngân | Phục vụ | Pha chế | Kho | Kế toán | Marketing/CMS |
|---|---|---|---|---|---|---|---|---|
| Đơn hàng | Toàn quyền | Trong cơ sở | Tạo/xem/thu | Tạo/xem bàn | Xem ticket | — | Xem theo quyền | — |
| Hủy món/giảm giá | Duyệt | Theo hạn mức | Đề nghị/giới hạn | Đề nghị | Báo sự cố | — | Xem | — |
| Hoàn tiền | Duyệt | Theo hạn mức | Đề nghị | — | — | — | Đối soát | — |
| Ca/két | Xem/duyệt | Duyệt | Ca mình | — | — | — | Xem/đối soát | — |
| Catalog/giá | Sửa | Được cấp | Xem giá bán | Xem giá bán | Xem món | Xem liên kết | Xem theo quyền | Nội dung công khai |
| Công thức/kho | Toàn quyền | Theo cấp | Khả dụng | Khả dụng | Hướng dẫn | Nhập/kiểm kê | Giá trị theo cấp | — |
| Doanh thu | Toàn quyền | Theo scope | Ca mình | — | — | — | Được cấp | Chỉ số chiến dịch theo cấp |
| Giá vốn/lợi nhuận | Toàn quyền | Mặc định không | — | — | — | Giá nhập theo cấp | Được cấp | — |
| Nhân sự/lương | Toàn quyền | Theo cấp | Hồ sơ mình | Hồ sơ mình | Hồ sơ mình | Hồ sơ mình | Lương theo cấp | Hồ sơ mình |
| CRM/CMS | Toàn quyền | Theo cấp | Tìm khách tối thiểu | — | — | — | — | Theo vai trò cụ thể |
| Tài khoản/phân quyền/secret | Toàn quyền | Theo ủy quyền hẹp | — | — | — | — | — | — |

`—` = mặc định không cấp quyền; backend luôn kiểm tra quyền, phạm vi cơ sở, ownership và trạng thái. Không dùng menu ẩn làm bảo mật. Vai trò kỹ thuật không mặc nhiên được xem dữ liệu tài chính hoặc PII. Khách chỉ truy cập tài nguyên công khai và phiên/đơn của mình.

## 3. Quy tắc nghiệp vụ toàn hệ thống (bắt buộc)

### BR-01 — Đơn hàng và trạng thái

- `order.status`: DRAFT → PENDING_CONFIRMATION (nếu từ khách) → CONFIRMED → IN_PROGRESS → COMPLETED; REJECTED/CANCELLED là nhánh kết thúc có điều kiện. POS có thể đi thẳng DRAFT → CONFIRMED theo quyền. Đơn COMPLETED không sửa trực tiếp; dùng hoàn/điều chỉnh. Gọi thêm sau khi đóng tạo đơn mới.
- `order_item.status`: PENDING → PREPARING → READY → SERVED; CANCELLED là nhánh có lý do; hàng đóng chai có thể đi tắt theo cấu hình nhưng vẫn ghi tiêu hao. Nếu xử lý theo số lượng, tách line hoặc theo dõi quantity states để trạng thái không mơ hồ. Remake tạo ticket riêng.
- `payment.status`: PENDING, SUCCEEDED, FAILED, EXPIRED, CANCELLED; trạng thái thanh toán tổng hợp của order là UNPAID, PARTIAL, PAID, PARTIALLY_REFUNDED, REFUNDED (và số dư công nợ nếu bật). Refund có lifecycle riêng; không đồng nhất trạng thái thanh toán với pha chế.
- Đóng order khi tất cả món đã ở trạng thái kết thúc và số dư hợp lệ; ngoại lệ công nợ chỉ khi bật và được duyệt. Hoàn tiền sau đóng không tự mở lại bàn. Đóng phiên bàn chỉ khi không còn order mở cần xử lý.
- Tách kênh phục vụ `DINE_IN/PICKUP/DELIVERY` khỏi nguồn order `POS/STAFF/QR/WEB/EXTERNAL`; không đếm QR và tại bàn thành hai doanh thu.
- Mỗi order item lưu tên, mã biến thể, giá, số lượng, tùy chọn, thuế/phí, giảm giá phân bổ, recipe version và snapshot cần thiết. Không hồi tố khi đổi menu/công thức.

### BR-02 — Tiền và giá

- VND dùng số nguyên hoặc decimal chính xác không dùng floating point; lượng nguyên liệu dùng decimal. Tất cả số tiền được tính trên server, frontend chỉ dự tính.
- Giá dòng = (giá biến thể + phụ thu tùy chọn) × số lượng; giá combo được phân bổ xuống dòng theo quy tắc ổn định. Tổng đơn = tổng giá dòng - giảm giá + phụ phí + thuế nếu chưa bao gồm (không cộng thuế hai lần). Thứ tự tính thuế/chiết khấu phải cấu hình và được xác minh. Tổng không âm.
- Phân bổ giảm giá cấp đơn theo tỷ trọng dòng đủ điều kiện, xử lý phần dư làm tròn theo quy tắc cố định; tổng các dòng phải đúng tổng đơn. Snapshot breakdown trước xác nhận.
- `outstanding = max(0, payable_adjusted - net_payment_allocated)`; `net_payment = successful_payment - successful_refund`. Khi hoàn một dòng, ghi credit/điều chỉnh nghĩa vụ tương ứng; hoàn không có credit phải xử lý số dư theo nghiệp vụ. Tiền thừa không được tính doanh thu.
- Chuyển khoản cần xác minh từ nguồn ngân hàng/provider hoặc đối chiếu thủ công có quyền. Không chấp nhận ảnh màn hình làm bằng chứng duy nhất. Webhook xác minh chữ ký, mã đơn, số tiền, tiền tệ, transaction ID; sai lệch vào danh sách đối soát.
- Mỗi payment/refund có idempotency key, source reference và transaction ID duy nhất khi có. Refund không vượt số tiền ròng có thể hoàn; lưu người yêu cầu, người duyệt, lý do, thời gian.

### BR-03 — Kho, BOM và giá vốn

- Đơn vị nhập có hệ số quy đổi rõ ràng theo nguyên liệu, lưu snapshot hệ số trên chứng từ. Ví dụ 1 kg = 1000 g; không tự suy 1 g = 1 ml.
- `available = on_hand - reserved`. Xác nhận món → reserve; bắt đầu pha → consume (giảm on_hand và reserved); hủy trước pha → release; hủy sau pha → phân loại hao hụt, không tăng lại tồn. Remake → consume riêng. Hàng chưa pha có thể release, không tạo phiếu nhập giả.
- Một event chỉ post một movement; thao tác kho thực hiện trong transaction có khóa phù hợp. Mặc định chặn tồn khả dụng âm; ngoại lệ điều chỉnh cần quyền/lý do, không âm thầm bỏ qua.
- Giá vốn bình quân mới = (giá trị tồn trước + giá trị nhập hợp lệ)/(lượng tồn trước + lượng nhập). Tính decimal đủ chính xác, xử lý tồn bằng 0, hàng trả và chi phí mua theo chính sách. Lô hết hạn không được sử dụng; ưu tiên FEFO nếu quản lý hạn.
- Giá vốn thực lưu khi consume; giá vốn dự kiến từ BOM × giá hiện tại chỉ dùng báo giá/phân tích. COGS của món bán và hao hụt món hủy tách loại; không đưa cùng chi phí vào cả hai. Topping/bao bì/bán thành phẩm phải tính đúng theo tùy chọn và kênh bán.
- Chứng từ kho có DRAFT/POSTED/REVERSED; không xóa hoặc sửa movement đã post. Điều chỉnh/đảo là movement mới với tham chiếu nguồn.

### BR-04 — Ca, sổ quỹ, tài chính

- Ca nhân sự và ca bán hàng là hai khái niệm khác nhau. Mỗi két có tối đa một ca bán đang mở; mọi thu/chi tiền mặt gắn ca/két khi vận hành. Quy tắc này áp dụng cho bán hàng, hoàn tiền, phiếu thu/chi, trả lương, nộp/rút tiền ngân hàng, thu/trả công nợ, trả nhà cung cấp và tiền cọc. Khi ca đang mở, mỗi khoản tiền mặt làm đổi tiền dự kiến của két đúng một lần và không chi quá số tiền két đang có. Chưa mở ca thì chỉ ghi sổ quỹ, hoặc chặn nếu module bắt buộc có ca. Khoản có ngày trước lúc mở ca và chứng từ đảo của khoản thuộc ca đã chốt chỉ ghi sổ quỹ, vì tiền đầu ca đã được đếm thật. Chốt ca snapshot và khóa, điều chỉnh qua chứng từ bù có phê duyệt.
- Tiền mặt dự kiến = đầu ca + thu tiền mặt + thu khác - chi tiền mặt - hoàn tiền mặt - bàn giao ra + bàn giao vào (không tính trùng khoản đầu ca). Chênh lệch = thực đếm - dự kiến.
- Doanh thu quản trị ghi nhận khi nghĩa vụ giao món hoàn thành theo chính sách duyệt; không mặc định mọi khoản tiền nhận là doanh thu. Tiền cọc/thu trước, công nợ, góp vốn, chuyển quỹ có bản chất riêng. Báo cáo thu tiền theo ngày payment, doanh thu theo ngày ghi nhận, có nhãn phân biệt.
- Ngày kinh doanh mặc định trùng ngày lịch tại giờ cơ sở (từ 00:00). Quán bán qua nửa đêm thì đặt giờ chốt ngày ở F05.27. Doanh thu thuộc ngày đơn hoàn thành; đơn nhập bù từ sổ giấy (B03.30) thuộc ngày bán thật.
- Doanh thu thuần quản trị = doanh thu bán hợp lệ (không gồm thuế thu hộ nếu có) - giảm giá - điều chỉnh/hoàn doanh thu. Lợi nhuận gộp = doanh thu thuần - COGS; lợi nhuận hoạt động = lợi nhuận gộp - chi phí hoạt động - hao hụt chưa nằm trong COGS. Không gọi đây là lợi nhuận sau thuế nếu chưa tính thuế, lãi vay và khoản cần thiết.
- Nhập hàng tăng tài sản tồn kho và có thể giảm tiền/tăng nợ; chỉ tiêu hao mới thành giá vốn/hao hụt theo mục đích. Trả nợ không ghi chi phí lần hai. Chuyển tiền nội bộ không tạo thu nhập/chi phí toàn quán. Tất cả chứng từ có nguồn duy nhất.

### BR-05 — QR, quyền và sự riêng tư

- QR bàn tĩnh chỉ mở menu/nhận diện bàn. Muốn gọi món hoặc đọc hóa đơn phải được cấp quyền phiên hiện hành (mã phiên ngắn hạn hoặc nhân viên xác nhận). Token không đoán được, hết hạn/thu hồi khi đóng/chuyển phiên. Không dùng ID tăng dần làm quyền truy cập.
- Chủ quán MFA; mỗi nhân viên tài khoản riêng. Không tự nâng quyền. Thao tác tiền, kho, giá, cấu hình tài khoản ngân hàng cần audit và hạn mức/phê duyệt.
- Dữ liệu khách thu tối thiểu; số điện thoại và email không lộ cho người khác; consent marketing riêng theo kênh; yêu cầu xóa/ẩn danh tuân thủ nghĩa vụ lưu chứng từ. Không log mật khẩu/OTP/token hay dữ liệu thẻ đầy đủ.

### BR-06 — Đồng bộ và độ tin cậy

- Server/DB là nguồn dữ liệu chính. WebSocket/SSE chỉ chuyển sự kiện, client phải refetch khi reconnect và kiểm tra phiên bản. Dùng outbox cùng transaction cho sự kiện quan trọng; consumer có idempotency.
- Request ghi dữ liệu nhạy cảm có idempotency key và version. Cùng key khác payload trả lỗi xung đột. Tránh race condition ở bàn, tồn, payment, điểm, voucher.
- V1 offline: hiện banner mất mạng, lưu nháp local; không tự đánh dấu thanh toán hoặc tồn đã xác nhận. Nếu quán bán bằng phiếu giấy dự phòng, ghi mã ngoại tuyến, tiền thực nhận, đối chiếu nhập lại một lần khi online. Không tuyên bố offline-first đầy đủ.
- Job in phiếu thất bại có thể in lại cùng mã job/phiếu; không phát sinh order hoặc payment mới. Retry dịch vụ bên ngoài có giới hạn và màn hình xử lý ngoại lệ.

## 4. Phạm vi triển khai và thứ tự phát triển

| Mốc | Module/lát cắt | Điều kiện hoàn thành |
|---|---|---|
| V1.0-01 | F01, F02, F04, F05, D05 cơ bản, D01–D03, B02, C02 | Đăng nhập, branch mặc định, menu và bàn; quyền server; cấu hình quán |
| V1.0-02 | B01, B03, C01, C03, C04 lõi, F03, F09 lõi | Order tại bàn/mang đi POS, KDS, reserve/consume/release, gọi thêm/hủy/chuyển bàn, không trùng |
| V1.0-03 | B04, B05, B06, D08, D09, D12, D13 lõi, F06 cần thiết, F07 | Thu tiền, in phiếu, chốt ca, kho/tiền/báo cáo đối chiếu, sao lưu và phục hồi |
| V1.0-04 | A01–A05, E07 lõi, E08 SEO cơ bản | Website/menu, QR có phiên, gọi món không tài khoản, dữ liệu đồng bộ; chạy thử toàn luồng |
| V2 | C05–C06 nâng cao, D06–D07, D10–D11, D13 nâng cao, kho nâng cao | Mua hàng, công nợ, kiểm kê/lô chi tiết, nhân sự, tài sản |
| V3 | A06–A09, C07–C08, D04, E01–E06, E07/E08 nâng cao | Mang đi trực tuyến, thành viên, ưu đãi, đặt bàn/giao hàng nếu cần, chăm sóc khách |
| V4 | F08, F10, F06 mở rộng | Nhiều chi nhánh, tích hợp ngoài, AI có dữ liệu và kiểm soát |

**Làm rõ các ngoại lệ V1** (ghi đè mức P0/P1/P2 ở cấp module):

- V1 bắt buộc: A01–A05 chức năng công khai và order tại bàn; A04.08/A05.13 chỉ bật nếu có module voucher/QR thanh toán; A01.07–10, A02.07–08, A03.18–20, A05.14 cần dữ liệu/module tương ứng, có thể ẩn. A01.15 dẫn QR hoặc luồng được bật, không giả vờ hỗ trợ đặt ngoài quán.
- POS V1: B01.13–17, B02.20, B03.03–04, B03.17, B04.05–06, B04.16–18, B05.06 được hoãn hoặc dùng lát cắt tối thiểu nếu module liên quan chưa bật. B04.07–10, B03.13–14 và B02.13–14 cần nghiệm thu trước khi bật; nếu chưa triển khai thì khóa chức năng, vận hành bằng quy trình đã duyệt. B05.12–15 tùy nghĩa vụ hóa đơn, không hoãn nếu bắt buộc.
- Kho V1 phải có nguyên liệu, quy đổi, tồn đầu, nhập, tiêu hao, giữ chỗ, giải phóng, điều chỉnh, kiểm kê cơ bản, cảnh báo thấp và giá vốn. Có thể hoãn đa kho, dự báo, bán thành phẩm phức tạp; hạn sử dụng/lô phải có từ V1 nếu nguyên liệu của quán cần quản lý. C05 cung cấp hồ sơ nhà cung cấp tối thiểu ngay V1 nếu cần chứng từ nhập. Không hoãn an toàn thực phẩm.
- D02.16, D04, D05.10/D05.18–20, D06–07, D10–11 và KPI phụ thuộc dữ liệu chưa có được hoãn hoặc hiển thị “chưa có dữ liệu”; không hiển thị số 0 giả. D13 V1 ưu tiên .01–.03, .06, .08–.10, .13–.17, .19–.23, .34–.37, .42–.44 trong phạm vi nguồn đã triển khai.
- E07 V1 gồm logo, banner, giới thiệu, ảnh, điều hướng, liên hệ, giờ mở cửa, chính sách; bài viết/sự kiện nâng cao tùy nhu cầu. E08 SEO nền tảng .01–.09 nên làm cùng website, analytics tùy consent và cấu hình.
- F06 V1 tích hợp máy in/KDS/QR cần thiết, hóa đơn điện tử nếu bắt buộc, sao lưu và lưu media; các provider khác tắt mặc định. F03 chỉ sự kiện từ module đã bật. F08 chỉ tạo branch mặc định và scope dữ liệu; không cần UI đa chi nhánh. F09 chỉ offline nháp + quy trình dự phòng ở V1.
- Mã thêm ở bản 1.1: B03.30 cần khi quán còn ghi sổ giấy; B04.25 và F05.27 chỉ làm khi chủ quán xác nhận có nhu cầu (DEC-13).
- Chính sách cá nhân, pháp lý, bảo mật, kiểm thử khôi phục và khả năng vận hành dự phòng là cổng go-live, không phải tính năng có thể bỏ qua.

## 5. Danh mục module và chức năng chi tiết

**Tổng cộng: 54 module. 1.037 hạng mục có mã và mô tả riêng.**

| Phân hệ | Số module | Số hạng mục |
|---|---:|---:|
| [A — Website khách hàng](#a-modules) | 9 | 131 |
| [B — Bán hàng POS](#b-modules) | 6 | 132 |
| [C — Quản lý vận hành](#c-modules) | 8 | 144 |
| [D — Quản trị kinh doanh](#d-modules) | 13 | 270 |
| [E — CRM, Marketing và quản trị website](#e-modules) | 8 | 162 |
| [F — Quản trị hệ thống](#f-modules) | 10 | 198 |
| **Tổng** | **54** | **1037** |

### Mục lục module

- **A. Website khách hàng:** [A01 Trang chủ](#a01), [A02 Trang giới thiệu quán](#a02), [A03 Menu trực tuyến](#a03), [A04 Giỏ hàng](#a04), [A05 Gọi món bằng QR tại bàn](#a05), [A06 Đặt món trực tuyến](#a06), [A07 Đặt bàn trực tuyến](#a07), [A08 Tài khoản khách hàng](#a08), [A09 Tin tức, đánh giá và liên hệ](#a09)
- **B. Bán hàng POS:** [B01 Màn hình bán hàng POS](#b01), [B02 Quản lý bàn và khu vực](#b02), [B03 Quản lý đơn hàng](#b03), [B04 Thanh toán](#b04), [B05 Quản lý hóa đơn](#b05), [B06 Quản lý ca bán hàng và két tiền](#b06)
- **C. Quản lý vận hành:** [C01 Quản lý pha chế – KDS](#c01), [C02 Quản lý nguyên vật liệu](#c02), [C03 Quản lý công thức pha chế – BOM](#c03), [C04 Quản lý kho hàng](#c04), [C05 Quản lý nhà cung cấp](#c05), [C06 Quản lý mua hàng và nhập hàng](#c06), [C07 Quản lý đặt bàn và tiếp nhận khách](#c07), [C08 Quản lý giao hàng](#c08)
- **D. Quản trị kinh doanh:** [D01 Quản lý danh mục sản phẩm](#d01), [D02 Quản lý sản phẩm](#d02), [D03 Quản lý size, topping và tùy chọn](#d03), [D04 Quản lý combo](#d04), [D05 Quản lý nhân viên](#d05), [D06 Quản lý lịch làm việc và chấm công](#d06), [D07 Quản lý tiền lương](#d07), [D08 Quản lý thu chi](#d08), [D09 Quản lý sổ quỹ và dòng tiền](#d09), [D10 Quản lý công nợ](#d10), [D11 Quản lý tài sản và thiết bị](#d11), [D12 Dashboard tổng quan](#d12), [D13 Báo cáo và thống kê](#d13)
- **E. CRM, Marketing và quản trị website:** [E01 Quản lý khách hàng – CRM](#e01), [E02 Quản lý thành viên và tích điểm](#e02), [E03 Quản lý khuyến mãi](#e03), [E04 Quản lý voucher](#e04), [E05 Quản lý chiến dịch Marketing](#e05), [E06 Quản lý phản hồi và chăm sóc khách hàng](#e06), [E07 Quản trị nội dung website – CMS](#e07), [E08 Quản lý SEO và phân tích website](#e08)
- **F. Quản trị hệ thống:** [F01 Xác thực và quản lý tài khoản](#f01), [F02 Quản lý vai trò và phân quyền](#f02), [F03 Quản lý thông báo](#f03), [F04 Nhật ký hoạt động – Audit Log](#f04), [F05 Cấu hình hệ thống](#f05), [F06 Tích hợp thiết bị và dịch vụ bên ngoài](#f06), [F07 Bảo mật và sao lưu dữ liệu](#f07), [F08 Quản lý nhiều chi nhánh](#f08), [F09 Quản lý hoạt động kỹ thuật](#f09), [F10 AI và tự động hóa thông minh](#f10)


<a id="a-modules"></a>

### PHÂN HỆ A — WEBSITE KHÁCH HÀNG

<a id="a01"></a>

#### A01. Trang chủ

**Ưu tiên:** P0 · **Vai trò:** Khách, CMS editor · **Số hạng mục:** 15  
**Phụ thuộc/liên kết:** CMS, D01, D02, E03

**Quy tắc nghiệp vụ:** Trang chủ dùng dữ liệu đã xuất bản; sản phẩm ẩn hoặc hết hạn không xuất hiện trong CTA bán; không tự tạo số liệu bán chạy.

**Nghiệm thu module:** Kiểm tra mobile/desktop, thay banner từ CMS, ẩn sản phẩm và kiểm tra trang công khai; không lộ dữ liệu nội bộ.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A01.01` | Hiển thị logo và nhận diện thương hiệu | Dùng logo, màu và tên quán được cấu hình; có văn bản thay thế. |
| `A01.02` | Hiển thị banner giới thiệu | Render ảnh, tiêu đề, CTA theo thứ tự và lịch xuất bản. |
| `A01.03` | Hiển thị câu chuyện thương hiệu | Trích nội dung giới thiệu đã xuất bản, dẫn tới trang đầy đủ. |
| `A01.04` | Hiển thị danh mục đồ uống | Chỉ hiện danh mục đang hoạt động, dẫn đúng menu. |
| `A01.05` | Hiển thị sản phẩm nổi bật | Lấy các món được quản trị viên đánh dấu nổi bật và được phép bán. |
| `A01.06` | Hiển thị sản phẩm bán chạy | Tính theo số lượng bán hợp lệ trong kỳ cấu hình, không dùng đơn hủy. |
| `A01.07` | Hiển thị sản phẩm mới | Lấy món đánh dấu mới trong khoảng hiệu lực. |
| `A01.08` | Hiển thị chương trình khuyến mãi | Hiện ưu đãi công khai còn hiệu lực, kèm điều kiện. |
| `A01.09` | Hiển thị hình ảnh không gian quán | Album tối ưu dung lượng, có ảnh thay thế khi lỗi. |
| `A01.10` | Hiển thị đánh giá của khách hàng | Chỉ hiện đánh giá đã duyệt và được phép công khai. |
| `A01.11` | Hiển thị giờ mở cửa | Dùng giờ từng ngày và ngoại lệ nghỉ lễ. |
| `A01.12` | Hiển thị địa chỉ và bản đồ chỉ đường | Hiện địa chỉ cơ sở, liên kết bản đồ và hướng dẫn. |
| `A01.13` | Liên kết Facebook, TikTok, Instagram, Zalo | Chỉ mở URL đã cấu hình hợp lệ. |
| `A01.14` | Nút liên hệ nhanh | Gọi điện hoặc mở kênh liên hệ đã chọn. |
| `A01.15` | Nút đặt món trực tuyến | Dẫn đến luồng đặt món đang bật; nếu đóng cửa, giải thích trạng thái. |

<a id="a02"></a>

#### A02. Trang giới thiệu quán

**Ưu tiên:** P0 · **Vai trò:** Khách, CMS editor · **Số hạng mục:** 8  
**Phụ thuộc/liên kết:** E07, F05

**Quy tắc nghiệp vụ:** Nội dung lấy từ CMS, không hardcode; chỉ hiển thị hồ sơ nhân viên được đồng ý công khai.

**Nghiệm thu module:** Thay nội dung, kiểm tra ảnh/video, đường dẫn cơ sở và trạng thái xuất bản.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A02.01` | Giới thiệu lịch sử hình thành | Hiển thị mốc thời gian và nội dung do quán cung cấp. |
| `A02.02` | Giới thiệu câu chuyện gia đình và thương hiệu | Hiển thị nội dung kể chuyện được duyệt. |
| `A02.03` | Giới thiệu phong cách của quán | Mô tả concept, trải nghiệm và dịch vụ. |
| `A02.04` | Giới thiệu nguồn gốc nguyên liệu | Hiện thông tin nguồn gốc đã xác minh, không tự tạo tuyên bố. |
| `A02.05` | Giới thiệu không gian quán | Phân nhóm ảnh theo khu vực và tiện ích. |
| `A02.06` | Thư viện hình ảnh và video | Xem album, ảnh phóng to và video được cấp quyền. |
| `A02.07` | Giới thiệu đội ngũ nhân viên | Hiện tên/vai trò/ảnh được phép công khai; không lộ hồ sơ HR. |
| `A02.08` | Giới thiệu các cơ sở kinh doanh | Danh sách cơ sở hoạt động, địa chỉ, giờ và liên hệ. |

<a id="a03"></a>

#### A03. Menu trực tuyến

**Ưu tiên:** P0 · **Vai trò:** Khách · **Số hạng mục:** 21  
**Phụ thuộc/liên kết:** D01, D02, D03, D04, C04

**Quy tắc nghiệp vụ:** Giá và khả dụng tính theo cơ sở, kênh, thời điểm; máy chủ kiểm tra tùy chọn hợp lệ; không lộ giá vốn hoặc công thức bí mật.

**Nghiệm thu module:** Chọn size/topping làm giá đổi đúng; món hết không thêm được; tìm kiếm tiếng Việt; kiểm tra mobile.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A03.01` | Xem toàn bộ menu | Hiển thị món đang công khai và trạng thái khả dụng. |
| `A03.02` | Xem sản phẩm theo danh mục | Lọc theo danh mục đang hoạt động, giữ ngữ cảnh cơ sở. |
| `A03.03` | Tìm kiếm đồ uống | Tìm theo tên có dấu/không dấu, trả trạng thái không có kết quả. |
| `A03.04` | Lọc sản phẩm theo giá | Lọc theo khoảng giá và quy tắc giá hiển thị đã thống nhất. |
| `A03.05` | Sắp xếp sản phẩm | Sắp theo thứ tự quản trị, giá hoặc độ phổ biến. |
| `A03.06` | Xem chi tiết sản phẩm | Hiển thị mô tả, ảnh, biến thể, tùy chọn và giá. |
| `A03.07` | Xem hình ảnh sản phẩm | Xem nhiều ảnh, tải lười và fallback. |
| `A03.08` | Xem thành phần đồ uống | Hiển thị thành phần công khai đã duyệt. |
| `A03.09` | Xem thông tin thành phần gây dị ứng | Hiện dị nguyên đã khai báo và cảnh báo nhiễm chéo nếu có. |
| `A03.10` | Xem giá bán theo size | Hiển thị từng biến thể và giá theo kênh/cơ sở. |
| `A03.11` | Lựa chọn size | Bắt buộc chọn một size khả dụng nếu có nhiều size. |
| `A03.12` | Lựa chọn nóng hoặc lạnh | Chỉ cho phép lựa chọn được gán cho món. |
| `A03.13` | Lựa chọn lượng đường | Chọn mức đường được phép, dùng mặc định nếu không chọn. |
| `A03.14` | Lựa chọn lượng đá | Chọn mức đá hợp lệ theo món nóng/lạnh. |
| `A03.15` | Lựa chọn topping | Kiểm tra số lượng tối đa, trạng thái và giá phụ thu. |
| `A03.16` | Nhập ghi chú riêng | Giới hạn độ dài, lọc nội dung nguy hiểm, hiển thị cho KDS. |
| `A03.17` | Hiển thị trạng thái hết món | Hiện nhãn hết món, vô hiệu hóa đặt món. |
| `A03.18` | Hiển thị sản phẩm theo mùa | Chỉ hiện trong thời gian/kênh được phép. |
| `A03.19` | Hiển thị combo | Hiển thị thành phần, lựa chọn và giá gói. |
| `A03.20` | Gợi ý sản phẩm liên quan | Dùng liên kết do quản trị viên chọn hoặc danh mục liên quan. |
| `A03.21` | Thêm sản phẩm vào giỏ hàng | Ghi biến thể, tùy chọn, số lượng; tính lại giá trên server trước khi đặt. |

<a id="a04"></a>

#### A04. Giỏ hàng

**Ưu tiên:** P0 · **Vai trò:** Khách · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** A03, E03, E04, B03

**Quy tắc nghiệp vụ:** Giỏ hàng không phải đơn; không giữ tồn vĩnh viễn; giá hiển thị chỉ là dự kiến cho tới xác nhận; tách giỏ theo cơ sở/kênh.

**Nghiệm thu module:** Thay giá từ admin trong lúc giỏ đang mở; server báo chênh lệch và yêu cầu xác nhận lại.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A04.01` | Xem danh sách sản phẩm đã chọn | Hiện từng dòng món, biến thể, tùy chọn, đơn giá và tổng. |
| `A04.02` | Thay đổi số lượng | Chỉ nhận số nguyên dương trong giới hạn; tính lại tổng. |
| `A04.03` | Thay đổi size | Kiểm tra biến thể, giá và tùy chọn tương thích. |
| `A04.04` | Thay đổi topping | Kiểm tra giới hạn và giá mới. |
| `A04.05` | Chỉnh sửa ghi chú | Cập nhật riêng từng dòng món. |
| `A04.06` | Xóa sản phẩm | Xóa đúng dòng, không ảnh hưởng món có tùy chọn khác. |
| `A04.07` | Xóa toàn bộ giỏ hàng | Yêu cầu xác nhận, xóa giỏ hiện tại. |
| `A04.08` | Áp dụng mã giảm giá | Kiểm tra điều kiện trên server, trả lý do nếu không hợp lệ. |
| `A04.09` | Tính tổng tiền | Tính tiền món, giảm giá, thuế/phụ phí theo cấu hình. |
| `A04.10` | Hiển thị phí phát sinh | Tách từng loại phí và tổng cuối cùng trước khi gửi. |
| `A04.11` | Kiểm tra tình trạng sản phẩm trước khi đặt | Kiểm tra lại giá, tồn, giờ bán và tùy chọn. |
| `A04.12` | Lưu giỏ hàng tạm thời | Lưu theo phiên khách hoặc tài khoản, hết hạn theo cấu hình. |

<a id="a05"></a>

#### A05. Gọi món bằng QR tại bàn

**Ưu tiên:** P0 · **Vai trò:** Khách, phục vụ, thu ngân · **Số hạng mục:** 15  
**Phụ thuộc/liên kết:** B02, B03, C01, F03

**Quy tắc nghiệp vụ:** QR tĩnh chỉ định danh bàn; cần phiên bàn hợp lệ và xác nhận nhân viên hoặc mã phiên ngắn hạn. Không công khai hóa đơn của phiên cũ; giới hạn tốc độ và chống gửi trùng.

**Nghiệm thu module:** Quét bàn 05, đặt hai lần gọi thêm; chỉ tạo món mới; QR cũ sau đóng phiên không đọc được hóa đơn; từ chối đơn giả.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A05.01` | Quét mã QR trên bàn | Mở URL HTTPS tới menu, không cần cài app. |
| `A05.02` | Tự động nhận diện mã bàn và cơ sở | Giải mã định danh không đoán được, kiểm tra bàn hoạt động. |
| `A05.03` | Kiểm tra phiên sử dụng bàn | Kiểm tra phiên đang mở; xin nhân viên kích hoạt nếu chưa có. |
| `A05.04` | Hiển thị menu dành cho khách tại bàn | Áp dụng menu, giá, giờ bán tại cơ sở. |
| `A05.05` | Gọi món không cần tài khoản | Tạo phiên khách giới hạn quyền trên bàn hiện tại. |
| `A05.06` | Gửi yêu cầu gọi món đến POS | Tạo yêu cầu chờ xác nhận bằng khóa chống trùng. |
| `A05.07` | Nhận thông báo xác nhận đơn | Hiện xác nhận hoặc từ chối và lý do; polling nếu mất realtime. |
| `A05.08` | Theo dõi trạng thái pha chế | Chỉ hiện trạng thái món thuộc phiên được cấp quyền. |
| `A05.09` | Gọi thêm món | Gửi đợt order mới vào phiên đang mở. |
| `A05.10` | Xem hóa đơn tạm tính của bàn | Hiện tổng và chi tiết theo quyền truy cập phiên; che dữ liệu cá nhân. |
| `A05.11` | Yêu cầu nhân viên phục vụ | Gửi thông báo có mã bàn; giới hạn yêu cầu lặp. |
| `A05.12` | Yêu cầu thanh toán | Đặt cờ yêu cầu, thông báo thu ngân; không tự đóng đơn. |
| `A05.13` | Thanh toán bằng mã QR nếu được hỗ trợ | Tạo yêu cầu thanh toán theo số dư còn lại; xác nhận giao dịch thật. |
| `A05.14` | Gửi đánh giá sau khi sử dụng dịch vụ | Liên kết phiên/đơn hợp lệ, chống spam. |
| `A05.15` | Chống đặt món giả từ bên ngoài quán | Xác nhận tại quán, token ngắn hạn, rate limit và thu hồi phiên. |

<a id="a06"></a>

#### A06. Đặt món trực tuyến

**Ưu tiên:** P1 · **Vai trò:** Khách, thu ngân, giao hàng · **Số hạng mục:** 15  
**Phụ thuộc/liên kết:** A04, B03, B04, C08

**Quy tắc nghiệp vụ:** Mang đi và giao hàng là hai kênh riêng; giao hàng chỉ bật khi có quy trình thực tế; không cam kết giờ lấy/giao trước xác nhận.

**Nghiệm thu module:** Đặt mang đi hợp lệ; từ chối ngoài giờ; thử giao ngoài vùng và hủy sau pha chế.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A06.01` | Đặt món mang đi | Tạo đơn pickup, chọn thời gian và cơ sở. |
| `A06.02` | Đặt món giao tận nơi | Tạo đơn delivery với địa chỉ và phí đã xác nhận. |
| `A06.03` | Lựa chọn cơ sở nhận đơn | Chỉ hiện cơ sở đang nhận kênh bán tương ứng. |
| `A06.04` | Lựa chọn thời gian đến lấy món | Kiểm tra giờ mở cửa, lead time và năng lực nhận đơn. |
| `A06.05` | Nhập thông tin người nhận | Thu thập tên, số điện thoại tối thiểu cần thiết. |
| `A06.06` | Nhập địa chỉ giao hàng | Xác thực trường địa chỉ, ghi chú giao nhận. |
| `A06.07` | Kiểm tra phạm vi giao hàng | So khớp vùng/phạm vi đã cấu hình. |
| `A06.08` | Tính phí giao hàng | Tính phí theo vùng hoặc quy tắc đã công bố. |
| `A06.09` | Lựa chọn phương thức thanh toán | Chỉ hiện phương thức được hỗ trợ cho kênh. |
| `A06.10` | Xác nhận đơn hàng | Hiện mã đơn, tổng tiền và trạng thái chờ quán nhận. |
| `A06.11` | Theo dõi tiến độ đơn hàng | Hiện xác nhận, pha chế, sẵn sàng, giao và hoàn tất. |
| `A06.12` | Hủy đơn theo điều kiện | Kiểm tra trạng thái, chính sách, phí và hoàn tiền nếu cần. |
| `A06.13` | Nhận thông báo khi món sẵn sàng | Gửi qua kênh khách đã đồng ý hoặc trên web. |
| `A06.14` | Đặt lại đơn hàng cũ | Tạo giỏ mới, kiểm tra lại giá và tình trạng món. |
| `A06.15` | Liên hệ hỗ trợ đơn hàng | Hiện kênh liên hệ cùng mã đơn, không công khai thông tin nhạy cảm. |

<a id="a07"></a>

#### A07. Đặt bàn trực tuyến

**Ưu tiên:** P2 · **Vai trò:** Khách, quản lý · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** C07, B02, B04

**Quy tắc nghiệp vụ:** Đặt bàn là yêu cầu có thời hạn, không đồng nghĩa đã xác nhận; chống trùng khoảng thời gian; chính sách cọc công khai.

**Nghiệm thu module:** Hai khách cùng đặt bàn/giờ chỉ một xác nhận; hủy và hoàn cọc theo chính sách.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A07.01` | Chọn ngày đặt bàn | Chỉ cho phép ngày trong khoảng nhận đặt trước. |
| `A07.02` | Chọn khung giờ | Kiểm tra giờ mở cửa và thời lượng giữ bàn. |
| `A07.03` | Chọn số lượng khách | Kiểm tra sức chứa và số khách hợp lệ. |
| `A07.04` | Chọn khu vực ngồi | Hiện khu vực có thể đặt, không bảo đảm bàn cụ thể trước xác nhận. |
| `A07.05` | Kiểm tra bàn còn trống | Dựa trên lịch đặt, sức chứa và thời gian đệm. |
| `A07.06` | Nhập yêu cầu đặc biệt | Ghi chú hỗ trợ, giới hạn độ dài. |
| `A07.07` | Gửi yêu cầu đặt bàn | Tạo booking chờ xác nhận, mã tra cứu riêng. |
| `A07.08` | Đặt cọc giữ bàn | Tạo giao dịch cọc liên kết booking; chỉ ghi nhận khi xác nhận tiền. |
| `A07.09` | Nhận xác nhận đặt bàn | Thông báo mã, giờ, số khách, điều kiện giữ bàn. |
| `A07.10` | Thay đổi thông tin đặt bàn | Kiểm tra lại sức chứa và cần xác nhận lại khi đổi giờ. |
| `A07.11` | Hủy đặt bàn | Kiểm tra quyền, thời hạn và xử lý cọc. |
| `A07.12` | Nhận thông báo nhắc lịch | Gửi trước giờ đặt theo cấu hình và quyền nhận tin. |

<a id="a08"></a>

#### A08. Tài khoản khách hàng

**Ưu tiên:** P1 · **Vai trò:** Khách, CRM · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** F01, E01, E02, E04

**Quy tắc nghiệp vụ:** Khách chỉ truy cập dữ liệu của chính mình; OTP hết hạn, chống dò mã; xóa tài khoản không xóa chứng từ bắt buộc lưu.

**Nghiệm thu module:** Hai tài khoản không đọc chéo đơn; khôi phục mật khẩu vô hiệu token cũ; hủy nhận quảng cáo có hiệu lực.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A08.01` | Đăng ký tài khoản | Xác minh số điện thoại/email và đồng ý điều khoản. |
| `A08.02` | Đăng nhập | Xác thực thông tin, cấp phiên khách hàng. |
| `A08.03` | Đăng xuất | Thu hồi phiên hiện tại. |
| `A08.04` | Quên mật khẩu | Gửi liên kết/mã một lần, không tiết lộ tài khoản tồn tại. |
| `A08.05` | Xác thực OTP | Mã ngắn hạn, giới hạn thử và gửi lại. |
| `A08.06` | Đăng nhập bằng Google | OAuth/OIDC, kiểm tra token và liên kết tài khoản an toàn. |
| `A08.07` | Cập nhật thông tin cá nhân | Cho sửa trường cho phép, xác minh lại thông tin liên hệ. |
| `A08.08` | Thay đổi ảnh đại diện | Kiểm tra định dạng, kích thước và quyền tệp. |
| `A08.09` | Đổi mật khẩu | Yêu cầu mật khẩu hiện tại hoặc xác thực lại. |
| `A08.10` | Quản lý địa chỉ giao hàng | Thêm, sửa, xóa, đặt địa chỉ mặc định. |
| `A08.11` | Xem lịch sử mua hàng | Chỉ hiển thị đơn được liên kết với tài khoản. |
| `A08.12` | Xem chi tiết hóa đơn | Hiện bản phiếu/hóa đơn hợp lệ của khách. |
| `A08.13` | Xem điểm tích lũy | Hiện số dư khả dụng và điểm sắp hết hạn. |
| `A08.14` | Xem hạng thành viên | Hiện hạng, quyền lợi, điều kiện lên hạng. |
| `A08.15` | Xem lịch sử tích và tiêu điểm | Hiện giao dịch cộng, trừ, hết hạn, hoàn tác. |
| `A08.16` | Xem voucher cá nhân | Hiện voucher khả dụng, đã dùng, hết hạn. |
| `A08.17` | Quản lý sản phẩm yêu thích | Thêm/bỏ món yêu thích, đánh dấu món ngừng bán. |
| `A08.18` | Quản lý thông báo | Xem, đánh dấu đã đọc, chọn kênh phù hợp. |
| `A08.19` | Quản lý quyền nhận thông tin quảng cáo | Cho phép bật/tắt riêng từng kênh, lưu bằng chứng đồng ý. |
| `A08.20` | Yêu cầu xóa tài khoản | Xác minh danh tính, tạo yêu cầu xử lý và ẩn danh khi được phép. |

<a id="a09"></a>

#### A09. Tin tức, đánh giá và liên hệ

**Ưu tiên:** P1 · **Vai trò:** Khách, CMS, CRM · **Số hạng mục:** 13  
**Phụ thuộc/liên kết:** E06, E07

**Quy tắc nghiệp vụ:** Chỉ bài đã xuất bản công khai; xác thực đơn nếu gắn nhãn đã mua; lọc spam và bảo vệ dữ liệu người gửi.

**Nghiệm thu module:** Gửi phản hồi hợp lệ, kiểm tra duyệt và không công khai email; trang chính sách luôn truy cập được.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `A09.01` | Xem danh sách bài viết | Phân trang bài đã xuất bản theo ngày/danh mục. |
| `A09.02` | Xem chi tiết bài viết | Hiển thị nội dung, tác giả công khai, ảnh, ngày đăng. |
| `A09.03` | Tìm kiếm bài viết | Tìm theo tiêu đề/nội dung công khai. |
| `A09.04` | Xem thông tin sự kiện | Hiện thời gian, địa điểm, điều kiện tham gia. |
| `A09.05` | Đánh giá sản phẩm | Gửi điểm và nội dung, liên kết món/đơn nếu có. |
| `A09.06` | Đánh giá chất lượng phục vụ | Gửi điểm dịch vụ và phản hồi theo phiên. |
| `A09.07` | Gửi phản hồi | Tạo yêu cầu hỗ trợ, trả mã tiếp nhận. |
| `A09.08` | Gửi khiếu nại | Ghi nội dung, mã đơn và thông tin liên hệ tối thiểu. |
| `A09.09` | Gửi biểu mẫu liên hệ | Kiểm tra trường bắt buộc, chống spam. |
| `A09.10` | Xem câu hỏi thường gặp | Hiện FAQ đã xuất bản theo nhóm. |
| `A09.11` | Xem chính sách bảo mật | Hiện phiên bản chính sách đang có hiệu lực. |
| `A09.12` | Xem điều khoản sử dụng | Hiện điều khoản và thời điểm cập nhật. |
| `A09.13` | Xem chính sách thanh toán và hoàn tiền | Hiện phương thức, điều kiện hủy, hoàn và hỗ trợ. |


<a id="b-modules"></a>

### PHÂN HỆ B — BÁN HÀNG POS

<a id="b01"></a>

#### B01. Màn hình bán hàng POS

**Ưu tiên:** P0 · **Vai trò:** Thu ngân, phục vụ, quản lý · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** D01-D03, B02, B03, B06

**Quy tắc nghiệp vụ:** POS dùng tài khoản riêng, ca đang mở khi thu tiền; server là nguồn giá chính thức; không ghi đè đơn đồng thời.

**Nghiệm thu module:** Tạo đơn hai món, tùy chỉnh, gửi KDS một lần; giá và tổng khớp website theo cùng kênh.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B01.01` | Hiển thị danh mục sản phẩm | Hiện nhóm đang bán, thao tác cảm ứng nhanh. |
| `B01.02` | Hiển thị danh sách đồ uống | Hiện ảnh, tên, giá và khả dụng tại cơ sở. |
| `B01.03` | Tìm kiếm sản phẩm theo tên hoặc mã | Tìm nhanh có dấu/không dấu, hỗ trợ mã SKU. |
| `B01.04` | Lọc sản phẩm theo danh mục | Đổi nhóm món không mất đơn nháp. |
| `B01.05` | Hiển thị sản phẩm bán chạy | Gợi ý món theo thống kê hợp lệ hoặc cấu hình. |
| `B01.06` | Hiển thị trạng thái còn món, hết món | Đồng bộ khả dụng, chặn chọn món hết. |
| `B01.07` | Chọn hình thức bán hàng | Chọn tại bàn, mang đi hoặc giao hàng đã bật. |
| `B01.08` | Chọn bàn phục vụ | Chọn bàn/phiên đang hợp lệ. |
| `B01.09` | Chọn sản phẩm vào đơn hàng | Tạo dòng mới hoặc gộp dòng giống hệt chưa gửi KDS. |
| `B01.10` | Chọn size, topping, đường, đá | Hiển thị tùy chọn hợp lệ và phụ thu. |
| `B01.11` | Thay đổi số lượng | Sửa dòng nháp; món đã gửi phải qua quy trình điều chỉnh. |
| `B01.12` | Nhập ghi chú pha chế | Ghi riêng từng món, truyền nguyên vẹn tới KDS. |
| `B01.13` | Tìm kiếm khách hàng | Tìm theo số điện thoại/mã, che thông tin không cần thiết. |
| `B01.14` | Thêm nhanh khách hàng mới | Tạo hồ sơ tối thiểu, kiểm tra trùng. |
| `B01.15` | Áp dụng khuyến mãi | Máy chủ kiểm tra điều kiện và ưu tiên chương trình. |
| `B01.16` | Áp dụng voucher | Kiểm tra hạn, lượt dùng, khách hàng và giá trị đơn. |
| `B01.17` | Sử dụng điểm thưởng | Kiểm tra số dư, khóa điểm tránh dùng đồng thời. |
| `B01.18` | Tính tổng tiền tự động | Tính giá dòng, giảm, thuế, phí và làm tròn tập trung. |
| `B01.19` | Lưu đơn hàng tạm thời | Lưu nháp có mã, khôi phục đúng phiên và người thao tác. |
| `B01.20` | Gửi đơn đến quầy pha chế | Xác nhận đơn, giữ nguyên liệu và phát sự kiện KDS một lần. |

<a id="b02"></a>

#### B02. Quản lý bàn và khu vực

**Ưu tiên:** P0 · **Vai trò:** Quản lý, thu ngân, phục vụ · **Số hạng mục:** 23  
**Phụ thuộc/liên kết:** F08, B03, A05

**Quy tắc nghiệp vụ:** Một bàn chỉ có một phiên hoạt động tại một thời điểm; ghép/tách/chuyển phải giao dịch nguyên tử; không xóa bàn có lịch sử.

**Nghiệm thu module:** Chuyển đơn từ bàn A sang B, QR phiên cũ bị thu hồi; không chuyển vào bàn đang dùng nếu chưa ghép.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B02.01` | Tạo khu vực | Tạo tên và mã duy nhất trong cơ sở. |
| `B02.02` | Chỉnh sửa khu vực | Đổi tên/thứ tự, giữ lịch sử. |
| `B02.03` | Ngừng sử dụng khu vực | Ẩn khu vực sau khi xử lý phiên đang mở. |
| `B02.04` | Quản lý tầng | Tạo tầng, gán khu vực và sắp xếp hiển thị. |
| `B02.05` | Thêm bàn | Tạo mã bàn, khu vực, sức chứa và trạng thái. |
| `B02.06` | Chỉnh sửa thông tin bàn | Đổi tên, ghế, vị trí; không làm mất phiên. |
| `B02.07` | Ngừng sử dụng bàn | Chỉ vô hiệu khi không có phiên/đặt bàn xung đột. |
| `B02.08` | Thiết lập số lượng ghế | Số nguyên dương, dùng cho sức chứa. |
| `B02.09` | Thiết kế sơ đồ bàn | Lưu vị trí và kích thước hoặc dạng lưới. |
| `B02.10` | Theo dõi trạng thái bàn | Hiện trống, đang phục vụ, chờ thanh toán, đặt trước, khóa. |
| `B02.11` | Mở phiên phục vụ bàn | Tạo phiên duy nhất, ghi giờ và người mở. |
| `B02.12` | Chuyển bàn | Chuyển phiên/đơn sang bàn hợp lệ, ghi nhật ký. |
| `B02.13` | Ghép bàn | Liên kết các bàn cùng nhóm phục vụ, giữ đơn và số dư. |
| `B02.14` | Tách bàn | Phân bổ lại đơn/dòng món và bàn, không nhân đôi giá trị. |
| `B02.15` | Khóa bàn tạm thời | Ngừng nhận khách mới, ghi lý do bảo trì. |
| `B02.16` | Theo dõi thời gian sử dụng bàn | Tính từ mở phiên tới hiện tại hoặc đóng phiên. |
| `B02.17` | Tạo mã QR cho từng bàn | Sinh URL với định danh ngẫu nhiên hoặc ký số. |
| `B02.18` | Tải xuống và in mã QR | Xuất mã rõ nét, tên bàn và cơ sở. |
| `B02.19` | Vô hiệu hóa và cấp lại mã QR | Thu hồi mã cũ, cấp mã mới có hiệu lực. |
| `B02.20` | Quản lý bàn đặt trước | Hiện booking theo khung giờ, tránh xung đột. |
| `B02.21` | Xem hóa đơn hiện tại của bàn | Hiện đơn, tổng, đã trả và còn phải trả. |
| `B02.22` | Xem lịch sử phục vụ của bàn | Tra phiên và đơn cũ theo quyền. |
| `B02.23` | Đóng phiên và giải phóng bàn | Chỉ đóng khi đơn đã xử lý, số dư bằng 0 hoặc ngoại lệ được duyệt. |

<a id="b03"></a>

#### B03. Quản lý đơn hàng

**Ưu tiên:** P0 · **Vai trò:** Thu ngân, phục vụ, quản lý · **Số hạng mục:** 30  
**Phụ thuộc/liên kết:** B01, B02, C01, C04, B04

**Quy tắc nghiệp vụ:** Tách trạng thái order, item và payment; lưu snapshot giá/tùy chọn/công thức; cập nhật theo version; đơn đã xác nhận không xóa cứng.

**Nghiệm thu module:** Thử gọi thêm, hủy trước/sau pha, ghép/tách, cập nhật đồng thời và gửi request lặp; không sai tổng hoặc kho.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B03.01` | Tạo đơn tại bàn | Liên kết phiên bàn và cơ sở, sinh mã duy nhất. |
| `B03.02` | Tạo đơn mang đi | Không yêu cầu bàn, lưu mã nhận món. |
| `B03.03` | Tạo đơn giao hàng | Lưu thông tin giao và phí nếu kênh bật. |
| `B03.04` | Tiếp nhận đơn từ website | Nhận yêu cầu có mã nguồn, chống gửi trùng. |
| `B03.05` | Tiếp nhận đơn từ QR Order | Kiểm tra token phiên, tạo yêu cầu chờ xác nhận. |
| `B03.06` | Xác nhận đơn hàng | Kiểm tra giá, tồn, quyền; giữ nguyên liệu và tạo ticket KDS. |
| `B03.07` | Từ chối đơn hàng có lý do | Lưu lý do, thông báo khách, giải phóng giữ chỗ nếu có. |
| `B03.08` | Thêm món vào đơn hiện tại | Tạo đợt order mới, chỉ gửi món bổ sung tới KDS. |
| `B03.09` | Chỉnh sửa món chưa pha chế | Đối chiếu trạng thái, điều chỉnh giữ chỗ và thông báo KDS. |
| `B03.10` | Hủy từng món | Kiểm tra quyền, lý do và tiêu hao; điều chỉnh tiền/điểm nếu cần. |
| `B03.11` | Hủy toàn bộ đơn | Kiểm tra thanh toán, hủy dòng hợp lệ, hoàn tiền qua nghiệp vụ riêng. |
| `B03.12` | Thay đổi bàn của đơn hàng | Chuyển theo phiên đích, giữ lịch sử. |
| `B03.13` | Ghép nhiều đơn hàng | Kiểm tra cùng cơ sở/tiền tệ; bảo toàn dòng, tiền, thanh toán và trace nguồn. |
| `B03.14` | Tách đơn hàng | Phân bổ dòng, giảm giá, thuế, thanh toán hợp lệ; không mất giá trị. |
| `B03.15` | Sao chép đơn hàng | Tạo nháp mới từ món cũ, áp dụng giá hiện hành. |
| `B03.16` | Gán nhân viên phục vụ | Lưu nhân viên phụ trách và lịch sử bàn giao. |
| `B03.17` | Gán thông tin khách hàng | Liên kết hồ sơ đã xác minh để tích điểm và lịch sử. |
| `B03.18` | Theo dõi trạng thái đơn | Hiện trạng thái nghiệp vụ tổng hợp từ quá trình xử lý. |
| `B03.19` | Theo dõi trạng thái từng món | Hiện chờ, đang pha, sẵn sàng, đã phục vụ, hủy. |
| `B03.20` | Theo dõi lịch sử thay đổi | Lưu người, thời điểm, lý do, trước/sau. |
| `B03.21` | Tìm kiếm đơn hàng | Tìm theo mã, bàn, khách hàng có quyền. |
| `B03.22` | Lọc đơn hàng theo thời gian | Lọc theo ngày kinh doanh và mốc tạo/hoàn tất. |
| `B03.23` | Lọc theo trạng thái | Lọc order/item/payment theo nhu cầu. |
| `B03.24` | Lọc theo nhân viên | Lọc người tạo hoặc phụ trách. |
| `B03.25` | Lọc theo kênh bán hàng | Lọc tại bàn, mang đi, giao, QR. |
| `B03.26` | In phiếu order | In ticket chứa mã đơn và món, không tạo đơn mới khi in lại. |
| `B03.27` | In phiếu tạm tính | In số tiền hiện tại, ghi rõ chưa phải chứng từ thu tiền. |
| `B03.28` | Xuất danh sách đơn hàng | Xuất theo bộ lọc và quyền, không lộ trường nhạy cảm. |
| `B03.29` | Đóng đơn hàng | Kiểm tra món kết thúc và số dư/ngoại lệ, khóa chỉnh sửa trực tiếp. |
| `B03.30` | Nhập bù đơn từ sổ giấy | Đối chiếu đơn đã có trước khi thêm, chống nhập trùng; ghi ngày bán thật, cách trả tiền, người nhập; ca đã chốt chỉ đổi qua điều chỉnh được duyệt. |

<a id="b04"></a>

#### B04. Thanh toán

**Ưu tiên:** P0 · **Vai trò:** Thu ngân, quản lý, chủ · **Số hạng mục:** 25  
**Phụ thuộc/liên kết:** B03, B06, D09, F06

**Quy tắc nghiệp vụ:** Số tiền VND dùng số nguyên; giao dịch có trạng thái riêng; webhook xác minh chữ ký, mã giao dịch, số tiền; không tin ảnh chụp chuyển khoản; hoàn tiền là bản ghi riêng.

**Nghiệm thu module:** Thanh toán kết hợp, thiếu tiền, webhook lặp, hoàn một phần và timeout; tổng thu ròng đúng, không trùng sổ quỹ.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B04.01` | Thanh toán bằng tiền mặt | Ghi số tiền thu và tiền thừa, liên kết ca/két. |
| `B04.02` | Thanh toán bằng chuyển khoản | Tạo giao dịch chờ và đối chiếu tiền thực nhận. |
| `B04.03` | Tạo mã QR thanh toán theo đơn | Mã theo số tiền còn phải trả, tài khoản và nội dung tham chiếu. |
| `B04.04` | Xác nhận giao dịch chuyển khoản | Xác minh từ ngân hàng/provider hoặc thu ngân có quyền đối chiếu. |
| `B04.05` | Thanh toán bằng thẻ ngân hàng | Ghi nhận giao dịch thiết bị/provider, không lưu số thẻ đầy đủ. |
| `B04.06` | Thanh toán bằng ví điện tử | Tạo yêu cầu qua provider đã kết nối, xác nhận callback. |
| `B04.07` | Thanh toán bằng nhiều phương thức | Nhiều payment cho một đơn, tổng không vượt dư nợ trừ tiền thừa. |
| `B04.08` | Thanh toán một phần | Ghi nhận phần đã trả, giữ số dư chưa thanh toán. |
| `B04.09` | Chia tiền theo từng khách | Phân bổ tổng tiền theo số người, xử lý phần làm tròn. |
| `B04.10` | Chia tiền theo từng món | Phân bổ dòng món và giảm giá/phí tương ứng. |
| `B04.11` | Nhập số tiền khách đưa | Kiểm tra số tiền hợp lệ và đủ cho phần thanh toán tiền mặt. |
| `B04.12` | Tính tiền thừa | Tính tiền khách đưa trừ khoản thu tiền mặt. |
| `B04.13` | Giảm giá theo phần trăm | Giới hạn tỷ lệ và quyền, không làm tổng âm. |
| `B04.14` | Giảm giá theo số tiền | Kiểm tra mức tối đa và lý do giảm. |
| `B04.15` | Áp dụng phụ thu | Tính phụ thu theo cấu hình, công khai trước thanh toán. |
| `B04.16` | Áp dụng voucher | Kiểm tra hợp lệ, ghi lượt dùng nguyên tử với đơn. |
| `B04.17` | Quy đổi điểm thưởng | Khóa/trừ điểm theo giao dịch, hoàn tác khi thất bại. |
| `B04.18` | Ghi nhận tiền đặt cọc | Liên kết cọc với booking/đơn, tránh ghi nhận doanh thu hai lần. |
| `B04.19` | Hoàn tiền toàn bộ | Yêu cầu quyền, lý do, phương thức; không vượt tiền đã thu. |
| `B04.20` | Hoàn tiền một phần | Ghi số tiền/dòng hoàn, điều chỉnh báo cáo và điểm tương ứng. |
| `B04.21` | Ghi nhận giao dịch thất bại | Lưu mã lỗi, cho thử lại bằng yêu cầu mới hoặc khóa cũ hợp lệ. |
| `B04.22` | Tra cứu lịch sử thanh toán | Hiện mã giao dịch, trạng thái, phương thức, người xử lý. |
| `B04.23` | Đối soát giao dịch | So sánh giao dịch nội bộ và nguồn ngân hàng/provider, đánh dấu lệch. |
| `B04.24` | Ngăn chặn thanh toán trùng lặp | Dùng idempotency key, unique provider transaction ID và khóa giao dịch. |
| `B04.25` | Ghi nhận tiền tip | Tách tip khỏi tiền hàng khi thu, không tính doanh thu; tip tiền mặt vẫn vào két; chuyển số liệu cho D07.09. |

<a id="b05"></a>

#### B05. Quản lý hóa đơn

**Ưu tiên:** P0 · **Vai trò:** Thu ngân, kế toán, quản lý · **Số hạng mục:** 15  
**Phụ thuộc/liên kết:** B03, B04, F06

**Quy tắc nghiệp vụ:** Phiếu POS khác hóa đơn điện tử pháp lý; lưu snapshot; in lại không sinh doanh thu; tích hợp pháp lý phải xác minh trước go-live.

**Nghiệm thu module:** In lại phiếu hai lần, số đơn và tiền không đổi; lỗi phát hành có thể thử lại không tạo hóa đơn trùng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B05.01` | Tạo mã hóa đơn tự động | Sinh mã phiếu duy nhất theo quy tắc cơ sở. |
| `B05.02` | Tạo phiếu tính tiền | Render dữ liệu đơn, thanh toán, giảm giá và số dư. |
| `B05.03` | In phiếu bằng máy in nhiệt | Tạo print job đúng máy và khổ giấy. |
| `B05.04` | In lại phiếu tính tiền | Dùng snapshot cũ, đánh dấu bản in lại nếu cần. |
| `B05.05` | Tải phiếu dạng PDF | Tạo bản PDF theo quyền, không thay đổi giao dịch. |
| `B05.06` | Gửi thông tin hóa đơn qua email | Gửi cho địa chỉ được xác nhận, lưu trạng thái gửi. |
| `B05.07` | Tra cứu hóa đơn | Tìm theo mã, đơn, ngày và quyền truy cập. |
| `B05.08` | Quản lý mẫu phiếu tính tiền | Thiết lập trường, bố cục, xem trước. |
| `B05.09` | Tùy chỉnh logo trên phiếu | Chọn ảnh phù hợp in nhiệt. |
| `B05.10` | Tùy chỉnh thông tin quán | Lấy thông tin pháp lý và liên hệ đúng cơ sở. |
| `B05.11` | Tùy chỉnh nội dung cuối phiếu | Thêm lời cảm ơn, chính sách hoặc QR hợp lệ. |
| `B05.12` | Quản lý hóa đơn điều chỉnh, thay thế | Liên kết chứng từ gốc, dùng quy trình nhà cung cấp phù hợp. |
| `B05.13` | Kết nối dịch vụ hóa đơn điện tử | Adapter phát hành/tra cứu, quản lý cấu hình bảo mật. |
| `B05.14` | Theo dõi trạng thái phát hành hóa đơn điện tử | Hiện chờ, thành công, lỗi và mã tham chiếu. |
| `B05.15` | Xuất báo cáo hóa đơn | Xuất danh sách chứng từ, trạng thái và liên kết đơn. |

<a id="b06"></a>

#### B06. Quản lý ca bán hàng và két tiền

**Ưu tiên:** P0 · **Vai trò:** Thu ngân, quản lý, chủ · **Số hạng mục:** 19  
**Phụ thuộc/liên kết:** B04, C06, C07, D07, D08, D09, D10

**Quy tắc nghiệp vụ:** Ca thu ngân khác ca nhân sự; tiền kỳ vọng = đầu ca + thu tiền mặt + thu khác - chi - hoàn tiền mặt - bàn giao ra + bàn giao vào; không tính chuyển khoản vào két.

**Nghiệm thu module:** Mở ca 500k, thu 2.5tr, chi 200k, cuối 2.78tr: kỳ vọng 2.8tr, lệch -20k; khóa ca đã chốt.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `B06.01` | Mở ca bán hàng | Tạo phiên quỹ cho thiết bị/két và nhân viên được phép. |
| `B06.02` | Nhập tiền mặt đầu ca | Ghi số dư thực đếm, xác nhận bàn giao. |
| `B06.03` | Ghi nhận nhân viên trực ca | Gán thu ngân chịu trách nhiệm, lưu người bàn giao. |
| `B06.04` | Theo dõi doanh thu trong ca | Tổng giao dịch hợp lệ theo ca và phương thức. |
| `B06.05` | Theo dõi tiền mặt trong két | Tính số dư dự kiến từ sổ quỹ ca. |
| `B06.06` | Ghi nhận thu tiền ngoài bán hàng | Tạo phiếu thu liên kết ca, lý do và danh mục. |
| `B06.07` | Ghi nhận chi tiền trong ca | Tạo phiếu chi có quyền và chứng từ nếu cần. |
| `B06.08` | Ghi nhận hoàn tiền | Liên kết refund và phương thức, trừ két nếu hoàn tiền mặt. |
| `B06.09` | Bàn giao két tiền | Ghi số tiền chuyển, người giao/nhận và thời điểm. |
| `B06.10` | Kiểm đếm tiền cuối ca | Nhập số tiền thực tế hoặc theo mệnh giá. |
| `B06.11` | Tính số tiền dự kiến trong két | Tổng hợp các movement đã xác nhận. |
| `B06.12` | Tính chênh lệch tiền mặt | Thực đếm trừ dự kiến, hiển thị thiếu/thừa. |
| `B06.13` | Nhập lý do chênh lệch | Bắt buộc nếu lệch, lưu người giải trình. |
| `B06.14` | Chốt ca bán hàng | Khóa ghi nhận mới vào ca, snapshot báo cáo. |
| `B06.15` | Phê duyệt báo cáo chốt ca | Quản lý xác nhận hoặc yêu cầu giải trình, không sửa trực tiếp. |
| `B06.16` | In báo cáo chốt ca | In số dư, tổng phương thức, lệch, chữ ký nếu cần. |
| `B06.17` | Xem lịch sử ca bán hàng | Lọc ngày, két, nhân viên, trạng thái. |
| `B06.18` | Cảnh báo ca chưa đóng | Báo quản lý sau ngưỡng thời gian cấu hình. |
| `B06.19` | Điều chỉnh ca đã chốt theo quyền và nhật ký | Tạo bản điều chỉnh hoặc bút toán bù có phê duyệt. |


<a id="c-modules"></a>

### PHÂN HỆ C — QUẢN LÝ VẬN HÀNH

<a id="c01"></a>

#### C01. Quản lý pha chế – KDS

**Ưu tiên:** P0 · **Vai trò:** Pha chế, phục vụ, quản lý · **Số hạng mục:** 24  
**Phụ thuộc/liên kết:** B03, C03, C04, F03

**Quy tắc nghiệp vụ:** Ticket theo từng món/đợt gửi; bắt đầu pha ghi tiêu hao một lần; hủy sau pha ghi hao hụt, không hoàn kho. KDS chỉ hiện dữ liệu cần thiết.

**Nghiệm thu module:** Gửi thêm món, mất kết nối và kết nối lại, thử cập nhật cùng món hai lần; không trừ kho trùng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C01.01` | Nhận đơn hàng theo thời gian thực | Nhận sự kiện order đã xác nhận; tải lại trạng thái khi reconnect. |
| `C01.02` | Hiển thị đơn mới | Hiện ticket chưa xử lý, phân biệt đợt gọi thêm. |
| `C01.03` | Phát âm thanh thông báo đơn | Phát một lần mỗi sự kiện mới, có nút bật/tắt. |
| `C01.04` | Hiển thị mã đơn và mã bàn | Hiện mã nhận món hoặc kênh nếu không có bàn. |
| `C01.05` | Hiển thị danh sách món cần pha | Hiện số lượng còn phải xử lý theo từng dòng. |
| `C01.06` | Hiển thị ghi chú của khách | Hiện ghi chú nổi bật, không mất khi đổi trạng thái. |
| `C01.07` | Hiển thị size, topping, đường, đá | Dùng snapshot tùy chọn trong đơn. |
| `C01.08` | Sắp xếp đơn theo thời gian | Theo thời điểm xác nhận, ưu tiên được phép. |
| `C01.09` | Phân loại đơn theo quầy pha chế | Định tuyến món tới quầy đã cấu hình. |
| `C01.10` | Ưu tiên đơn cần xử lý trước | Quản lý đổi độ ưu tiên, lưu lý do. |
| `C01.11` | Xác nhận bắt đầu pha chế | Chuyển item sang preparing, ghi tiêu hao nguyên liệu nguyên tử. |
| `C01.12` | Xác nhận hoàn thành từng món | Đánh dấu số lượng đã làm, lưu thời điểm và nhân viên. |
| `C01.13` | Xác nhận hoàn thành toàn bộ món | Chỉ hoàn tất các món còn đang xử lý hợp lệ. |
| `C01.14` | Thông báo món đã sẵn sàng | Gửi sự kiện cho phục vụ/thu ngân đúng đơn. |
| `C01.15` | Xác nhận đã giao món cho khách | Ghi trạng thái served, người giao và thời gian. |
| `C01.16` | Tiếp nhận thông báo thay đổi món | Hiện delta thay đổi và yêu cầu đọc xác nhận. |
| `C01.17` | Tiếp nhận thông báo hủy món | Hiện cảnh báo hủy, dừng làm nếu chưa pha. |
| `C01.18` | Báo cáo món không thể thực hiện | Ghi lý do, chuyển quản lý xử lý thay/hủy. |
| `C01.19` | Báo hết nguyên liệu | Gửi cảnh báo kho và quản lý trạng thái món. |
| `C01.20` | Cảnh báo món pha chế quá lâu | So thời gian với SLA của món, không tự hủy. |
| `C01.21` | Yêu cầu pha chế lại | Tạo ticket remake, lý do, người duyệt và tiêu hao bổ sung. |
| `C01.22` | Xem lịch sử pha chế | Tra món, thời gian, nhân viên, sự cố. |
| `C01.23` | Thống kê thời gian pha chế | Tính thời gian chờ và thời gian thực hiện riêng. |
| `C01.24` | Thống kê số lượng món đã thực hiện | Tách món phục vụ, hủy và remake. |

<a id="c02"></a>

#### C02. Quản lý nguyên vật liệu

**Ưu tiên:** P0 · **Vai trò:** Kho, quản lý, chủ · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** C04, C05

**Quy tắc nghiệp vụ:** Đơn vị cơ sở thống nhất; số lượng decimal, không float; không đổi đơn vị cơ sở khi có giao dịch nếu chưa chuyển đổi có kiểm soát.

**Nghiệm thu module:** Nhập 2 kg thành 2000 g, kiểm tra số dư và giá; nguyên liệu ngừng dùng vẫn tra lịch sử.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C02.01` | Tạo danh mục nguyên liệu | Tạo tên/mã nhóm, ví dụ cà phê, sữa, bao bì. |
| `C02.02` | Thêm nguyên liệu | Tạo mã, tên, đơn vị cơ sở và thông tin tồn. |
| `C02.03` | Chỉnh sửa nguyên liệu | Cập nhật thuộc tính không làm đổi chứng từ cũ. |
| `C02.04` | Ngừng sử dụng nguyên liệu | Ẩn khỏi công thức mới, cảnh báo công thức còn phụ thuộc. |
| `C02.05` | Quản lý mã nguyên liệu | Mã duy nhất theo tổ chức, tìm kiếm bằng mã. |
| `C02.06` | Quản lý hình ảnh nguyên liệu | Tải ảnh có kiểm tra, dùng cho nhận diện kho. |
| `C02.07` | Quản lý đơn vị tính | Khai báo g, ml, cái và đơn vị mua. |
| `C02.08` | Quy đổi đơn vị tính | Lưu hệ số theo nguyên liệu; không tự đổi khối lượng sang thể tích. Công thức ghi ml mà kho tính gram (hoặc ngược lại) phải có hệ số cân đo thật hoặc theo bao bì, kèm nguồn. |
| `C02.09` | Thiết lập tồn kho ban đầu | Tạo movement opening với số lượng và giá trị, chỉ một lần mỗi kỳ khởi tạo. |
| `C02.10` | Thiết lập tồn kho tối thiểu | Ngưỡng cảnh báo theo kho. |
| `C02.11` | Thiết lập tồn kho tối đa | Ngưỡng chống nhập dư. |
| `C02.12` | Quản lý giá nhập | Lưu giá từng lần mua, không ghi đè lịch sử. |
| `C02.13` | Quản lý giá vốn bình quân | Tính bình quân gia quyền di động từ nhập kho hợp lệ. |
| `C02.14` | Quản lý hạn sử dụng | Lưu ngày hết hạn theo lô, hỗ trợ nguyên liệu không có hạn. |
| `C02.15` | Quản lý nguyên liệu theo lô | Mã lô, số lượng, hạn, nguồn nhập. |
| `C02.16` | Quản lý vị trí lưu trữ | Gán kho/kệ/tủ, hỗ trợ kiểm kê. |
| `C02.17` | Quản lý điều kiện bảo quản | Ghi hướng dẫn nhiệt độ/bảo quản do quán xác định. |
| `C02.18` | Quản lý bao bì và vật tư tiêu hao | Theo dõi ly, nắp, ống hút, vật tư theo đơn vị. |
| `C02.19` | Quản lý nguyên liệu sơ chế, bán thành phẩm | Khai báo hàng trung gian có công thức sản xuất riêng. |
| `C02.20` | Tìm kiếm và lọc nguyên liệu | Lọc nhóm, kho, trạng thái, ngưỡng và hạn. |

<a id="c03"></a>

#### C03. Quản lý công thức pha chế – BOM

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý, pha chế được cấp quyền · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** C02, D02, D03

**Quy tắc nghiệp vụ:** Công thức phiên bản hóa theo biến thể; định lượng dương, không vòng lặp bán thành phẩm; snapshot tại xác nhận đơn, giá vốn thực theo lúc tiêu hao.

**Nghiệm thu module:** Đổi công thức sau khi order xác nhận không đổi lượng trừ của đơn cũ; tính đúng thêm topping và mang đi.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C03.01` | Tạo công thức sản phẩm | Gắn sản phẩm/size với danh sách nguyên liệu và định lượng. |
| `C03.02` | Chỉnh sửa công thức | Tạo bản nháp/phiên bản mới thay vì sửa bản đã dùng. |
| `C03.03` | Sao chép công thức | Tạo nháp từ món/size khác để chỉnh sửa. |
| `C03.04` | Quản lý phiên bản công thức | Lưu thời điểm hiệu lực, người duyệt, bản đang áp dụng. |
| `C03.05` | Thiết lập định lượng nguyên liệu | Nhập lượng theo đơn vị cơ sở, kiểm tra dương. |
| `C03.06` | Thiết lập công thức theo size | Gắn công thức cụ thể với mỗi biến thể. |
| `C03.07` | Thiết lập công thức theo topping | Định lượng bổ sung khi khách chọn topping. |
| `C03.08` | Thiết lập định lượng theo lựa chọn của khách | Khai báo delta đường, đá, nóng/lạnh hoặc bao bì theo kênh. |
| `C03.09` | Thiết lập công thức bán thành phẩm | Khai báo đầu vào, sản lượng đầu ra và đơn vị. |
| `C03.10` | Thiết lập tỷ lệ hao hụt | Chọn định lượng đã gồm hao hụt hoặc hệ số, không cộng hai lần. |
| `C03.11` | Tính giá vốn sản phẩm | Tính định lượng nhân đơn giá kho hiện tại, hiển thị ước tính. |
| `C03.12` | Tính biên lợi nhuận dự kiến | Giá bán thuần trừ giá vốn ước tính, chia giá bán thuần khi dương. |
| `C03.13` | Hiển thị hướng dẫn pha chế | Hiện các bước được phép cho nhân viên. |
| `C03.14` | Quản lý thời gian pha chế tiêu chuẩn | Đặt SLA theo biến thể/quầy. |
| `C03.15` | Đính kèm hình ảnh hoặc video hướng dẫn | Lưu tệp riêng tư và quyền xem. |
| `C03.16` | Kiểm tra khả năng cung ứng theo tồn kho | Tính số phần khả dụng từ nguyên liệu giới hạn, trừ lượng giữ chỗ. |
| `C03.17` | Cập nhật giá vốn khi giá nguyên liệu thay đổi | Tính lại giá dự kiến, không sửa giá vốn lịch sử. |
| `C03.18` | Phân quyền xem và chỉnh sửa công thức | Tách quyền xem hướng dẫn, định lượng và giá vốn. |

<a id="c04"></a>

#### C04. Quản lý kho hàng

**Ưu tiên:** P0 · **Vai trò:** Kho, quản lý, chủ · **Số hạng mục:** 28  
**Phụ thuộc/liên kết:** C02, C03, B03, C01

**Quy tắc nghiệp vụ:** Sổ movement bất biến; available = on_hand - reserved; ghi nhận nguyên tử, chặn âm trừ điều chỉnh có kiểm soát; FEFO lô có hạn; không đếm trùng hao hụt và giá vốn.

**Nghiệm thu module:** Xác nhận 2 ly, giữ chỗ; hủy 1 trước pha và 1 sau pha; tồn, reserved, hao hụt và giá trị đúng; retry không tạo movement trùng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C04.01` | Quản lý danh sách kho | Tạo kho/khu vực, trạng thái và cơ sở. |
| `C04.02` | Quản lý số lượng tồn kho | Hiện tồn vật lý, giữ chỗ, khả dụng và giá trị. |
| `C04.03` | Tạo phiếu nhập kho | Lưu số lượng, đơn giá, lô, chứng từ; tăng kho khi post. |
| `C04.04` | Tạo phiếu xuất kho | Xuất theo lý do và kho, kiểm tra tồn khả dụng. |
| `C04.05` | Giữ chỗ nguyên liệu cho đơn đã xác nhận | Reserve theo snapshot công thức và item. |
| `C04.06` | Tự động trừ kho theo công thức | Khi bắt đầu pha, giảm tồn và reserve tương ứng, lưu giá vốn. |
| `C04.07` | Giải phóng nguyên liệu khi hủy món chưa pha | Release reserve đúng số lượng, không tạo nhập kho giả. |
| `C04.08` | Điều chỉnh tồn kho | Tạo movement chênh lệch có lý do, không sửa số dư trực tiếp. |
| `C04.09` | Chuyển nguyên liệu giữa các kho | Tạo xuất/nhập liên kết, bảo toàn số lượng và giá trị. |
| `C04.10` | Kiểm kê định kỳ | Tạo phiên kiểm đếm theo lịch và phạm vi. |
| `C04.11` | Kiểm kê đột xuất | Tạo phiên theo yêu cầu, ghi lý do. |
| `C04.12` | So sánh tồn thực tế và tồn hệ thống | So theo thời điểm chốt hoặc bù movement phát sinh. |
| `C04.13` | Xử lý chênh lệch kiểm kê | Tạo đề nghị điều chỉnh số lượng và giá trị. |
| `C04.14` | Phê duyệt điều chỉnh tồn | Quản lý duyệt và post một lần. |
| `C04.15` | Theo dõi lịch sử nhập xuất | Hiện movement, nguồn, actor, số dư sau giao dịch. |
| `C04.16` | Cảnh báo sắp hết nguyên liệu | So available với ngưỡng theo kho. |
| `C04.17` | Cảnh báo tồn kho vượt mức | So on_hand với ngưỡng tối đa. |
| `C04.18` | Cảnh báo nguyên liệu sắp hết hạn | Liệt kê lô còn tồn trong số ngày cấu hình. |
| `C04.19` | Cảnh báo nguyên liệu đã hết hạn | Khóa lô khỏi sử dụng, yêu cầu xử lý. |
| `C04.20` | Quản lý hàng hỏng | Ghi lý do, lô, lượng và giá trị hủy. |
| `C04.21` | Quản lý nguyên liệu đổ vỡ, thất thoát | Tạo movement loss được phê duyệt. |
| `C04.22` | Quản lý nguyên liệu sử dụng nội bộ | Xuất nội bộ theo mục đích, không tạo doanh thu giả. |
| `C04.23` | Quản lý hao hụt do pha chế lại | Phân loại tiêu hao remake; không trừ lần nữa ngoài movement pha lại. |
| `C04.24` | Quản lý hao hụt do khách hủy món đã pha | Phân loại lại giá trị đã tiêu hao thành hao hụt theo chính sách, không xuất lại. |
| `C04.25` | Quản lý sản xuất bán thành phẩm | Xuất đầu vào, nhập đầu ra cùng giao dịch; phân bổ giá trị. |
| `C04.26` | Thống kê tiêu hao nguyên liệu | Tách bán hàng, hao hụt, nội bộ và sản xuất. |
| `C04.27` | Thống kê giá trị tồn kho | Tính theo phương pháp giá vốn đã chọn, đối chiếu sổ movement. |
| `C04.28` | Xuất báo cáo kho | Xuất tồn, lô, movement và bộ lọc theo quyền. |

<a id="c05"></a>

#### C05. Quản lý nhà cung cấp

**Ưu tiên:** P1 · **Vai trò:** Kho, quản lý, kế toán · **Số hạng mục:** 13  
**Phụ thuộc/liên kết:** C02, C06, D10

**Quy tắc nghiệp vụ:** Không xóa nhà cung cấp đã có chứng từ; chỉ người có quyền xem công nợ, thông tin ngân hàng.

**Nghiệm thu module:** Tạo nhà cung cấp, gán nguyên liệu, nhập hàng và tra lịch sử; ngừng hợp tác không mất dữ liệu.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C05.01` | Thêm nhà cung cấp | Tạo mã, tên và trạng thái. |
| `C05.02` | Chỉnh sửa thông tin | Cập nhật địa chỉ, mã số thuế và ghi chú nếu có. |
| `C05.03` | Ngừng hợp tác | Vô hiệu lựa chọn mua mới, giữ đơn/công nợ cũ. |
| `C05.04` | Quản lý thông tin liên hệ | Lưu đầu mối, điện thoại, email và thông tin thanh toán được bảo vệ. |
| `C05.05` | Quản lý danh sách nguyên liệu cung cấp | Gắn mã hàng nhà cung cấp với nguyên liệu nội bộ. |
| `C05.06` | Quản lý bảng giá nhập hàng | Lưu đơn vị mua, giá, thời gian hiệu lực. |
| `C05.07` | Theo dõi lịch sử thay đổi giá | So sánh giá từng thời điểm, người cập nhật. |
| `C05.08` | Quản lý lịch sử nhập hàng | Tra phiếu nhập/đơn mua theo nhà cung cấp. |
| `C05.09` | Quản lý công nợ nhà cung cấp | Hiện dư nợ từ chứng từ và thanh toán. |
| `C05.10` | Quản lý chứng từ mua hàng | Đính kèm hóa đơn, biên nhận và tài liệu liên quan. |
| `C05.11` | Đánh giá chất lượng nhà cung cấp | Ghi điểm, lỗi hàng, giao trễ và nhận xét. |
| `C05.12` | So sánh giá giữa các nhà cung cấp | Quy về cùng đơn vị, chỉ rõ ngày báo giá. |
| `C05.13` | Theo dõi thời hạn thanh toán | Lưu điều khoản và kỳ hạn công nợ. |

<a id="c06"></a>

#### C06. Quản lý mua hàng và nhập hàng

**Ưu tiên:** P1 · **Vai trò:** Kho, quản lý, kế toán · **Số hạng mục:** 16  
**Phụ thuộc/liên kết:** C05, C04, D10

**Quy tắc nghiệp vụ:** Đơn mua không làm tăng tồn; nhận hàng đã post mới tăng; hóa đơn/công nợ và phiếu thanh toán độc lập, không nhân đôi chi phí.

**Nghiệm thu module:** Đặt 10 kg, nhận 6 rồi 4, thanh toán một phần và trả 1 kg; tồn/công nợ đúng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C06.01` | Tạo yêu cầu mua hàng | Ghi nguyên liệu, lượng cần và lý do. |
| `C06.02` | Đề xuất nhập nguyên liệu sắp hết | Tính theo tồn khả dụng, ngưỡng, đơn mua chưa nhận. |
| `C06.03` | Tạo đơn đặt hàng nhà cung cấp | Lưu dòng hàng, giá, thuế/phí, thời gian giao. |
| `C06.04` | Phê duyệt đơn mua hàng | Kiểm tra hạn mức, người duyệt và trạng thái. |
| `C06.05` | Ghi nhận hàng thực tế đã nhận | Tạo receipt đối chiếu đơn mua, post nhập kho. |
| `C06.06` | Nhập hàng từng phần | Theo dõi đã nhận/còn thiếu, ngăn vượt nếu chưa duyệt. |
| `C06.07` | Kiểm tra số lượng và chất lượng hàng | Ghi lượng đạt, không đạt, lý do và chứng từ. |
| `C06.08` | Ghi nhận lô hàng và hạn sử dụng | Bắt buộc với nguyên liệu quản lý lô. |
| `C06.09` | Ghi nhận chiết khấu mua hàng | Phân bổ chiết khấu vào giá trị nhập theo quy tắc. |
| `C06.10` | Ghi nhận chi phí vận chuyển | Phân bổ chi phí mua phù hợp hoặc ghi chi phí riêng, không trùng. |
| `C06.11` | Thanh toán tiền nhập hàng | Ghi payment liên kết khoản phải trả và quỹ. |
| `C06.12` | Ghi nhận công nợ | Tạo dư nợ khi nghĩa vụ thanh toán phát sinh. |
| `C06.13` | Trả hàng nhà cung cấp | Xuất hàng trả, liên kết lô/chứng từ gốc. |
| `C06.14` | Ghi nhận khoản hoàn tiền | Giảm công nợ hoặc tăng quỹ khi thực nhận. |
| `C06.15` | Tra cứu lịch sử mua hàng | Lọc theo nhà cung cấp, ngày, trạng thái. |
| `C06.16` | Xuất báo cáo mua hàng | Xuất đơn, nhận hàng, trả hàng và tổng giá trị. |

<a id="c07"></a>

#### C07. Quản lý đặt bàn và tiếp nhận khách

**Ưu tiên:** P2 · **Vai trò:** Phục vụ, quản lý · **Số hạng mục:** 13  
**Phụ thuộc/liên kết:** A07, B02, B04

**Quy tắc nghiệp vụ:** Giữ chỗ có thời hạn; chống đặt trùng; cọc là khoản nhận trước cho tới xử lý theo chính sách.

**Nghiệm thu module:** Xác nhận booking, khách đến mở phiên; thử booking trùng và khách không đến.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C07.01` | Tiếp nhận yêu cầu đặt bàn từ website | Hiện yêu cầu chờ và thông tin khách tối thiểu. |
| `C07.02` | Tạo đặt bàn trực tiếp | Nhân viên nhập thời gian, số khách, liên hệ. |
| `C07.03` | Kiểm tra sức chứa của quán | Tính số ghế khả dụng theo khu vực và khung giờ. |
| `C07.04` | Xác nhận hoặc từ chối đặt bàn | Chốt bàn/khung giờ nguyên tử hoặc ghi lý do. |
| `C07.05` | Phân bổ bàn theo số lượng khách | Chọn một/nhiều bàn đủ sức chứa. |
| `C07.06` | Quản lý lịch đặt bàn | Lịch ngày/tuần, lọc khu vực và trạng thái. |
| `C07.07` | Quản lý tiền đặt cọc | Theo dõi yêu cầu, đã thu, áp dụng vào đơn, hoàn. |
| `C07.08` | Thay đổi thời gian đặt | Kiểm tra xung đột, lưu lịch sử thay đổi. |
| `C07.09` | Hủy đặt bàn | Giải phóng bàn, xử lý cọc có quyền. |
| `C07.10` | Ghi nhận khách đã đến | Check-in và liên kết phiên phục vụ. |
| `C07.11` | Ghi nhận khách không đến | Đóng booking sau thời gian giữ, xử lý cọc. |
| `C07.12` | Quản lý danh sách khách chờ | Ghi số khách, thời gian, thứ tự, gọi khách. |
| `C07.13` | Thống kê tỷ lệ sử dụng bàn | Tính thời gian bàn có khách trên thời gian bàn khả dụng. |

<a id="c08"></a>

#### C08. Quản lý giao hàng

**Ưu tiên:** P2 · **Vai trò:** Thu ngân, giao hàng, quản lý · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** A06, B03, B04

**Quy tắc nghiệp vụ:** Trạng thái giao riêng trạng thái pha và tiền; COD chỉ ghi nhận khi thu thực tế; địa chỉ chỉ chia sẻ cho người giao được phân công.

**Nghiệm thu module:** Giao thành công, COD, giao thất bại và hoàn đơn; không nhân đôi doanh thu hay kho.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `C08.01` | Tiếp nhận đơn giao hàng | Hiện đơn đã xác nhận cùng thông tin giao cần thiết. |
| `C08.02` | Kiểm tra địa chỉ giao | Xác minh vùng phục vụ và liên hệ. |
| `C08.03` | Thiết lập khu vực giao hàng | Cấu hình vùng, khoảng cách/địa giới và trạng thái. |
| `C08.04` | Thiết lập phí giao hàng | Đặt quy tắc phí, phụ phí và miễn phí. |
| `C08.05` | Phân công người giao hàng | Gán nhân viên hoặc provider, ghi thời gian. |
| `C08.06` | Cập nhật trạng thái giao hàng | Chờ lấy, đang giao, đã giao, thất bại, trả lại. |
| `C08.07` | Ghi nhận thanh toán khi nhận hàng | Ghi COD thực thu và nghĩa vụ đối soát. |
| `C08.08` | Ghi nhận giao hàng thất bại | Lưu lý do, thời gian, phương án liên hệ. |
| `C08.09` | Xử lý đơn bị trả lại | Quyết định hoàn tiền/hao hụt; không nhập lại đồ uống đã pha. |
| `C08.10` | Đối soát tiền giao hàng | So COD, phí và tiền đã bàn giao. |
| `C08.11` | Tích hợp đơn vị vận chuyển được hỗ trợ | Adapter API có quyền, mapping trạng thái và retry. |
| `C08.12` | Thống kê hiệu quả giao hàng | Tỷ lệ giao thành công, thời gian và chi phí. |


<a id="d-modules"></a>

### PHÂN HỆ D — QUẢN TRỊ KINH DOANH

<a id="d01"></a>

#### D01. Quản lý danh mục sản phẩm

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý · **Số hạng mục:** 10  
**Phụ thuộc/liên kết:** D02, A03

**Quy tắc nghiệp vụ:** Danh mục có mã/slug duy nhất; không tạo vòng lặp cha con; ẩn không xóa lịch sử.

**Nghiệm thu module:** Tạo, đổi thứ tự, ẩn danh mục và kiểm tra POS/web đồng bộ.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D01.01` | Thêm danh mục | Tạo tên, mã, slug và thứ tự. |
| `D01.02` | Chỉnh sửa danh mục | Đổi tên/mô tả, giữ khóa liên kết món. |
| `D01.03` | Xóa danh mục chưa phát sinh nghiệp vụ | Chỉ xóa khi không còn món hoặc tham chiếu. |
| `D01.04` | Ẩn hoặc hiện danh mục | Cập nhật khả năng hiển thị theo kênh. |
| `D01.05` | Quản lý danh mục cha, con | Gán cha hợp lệ, chặn vòng lặp. |
| `D01.06` | Quản lý hình ảnh danh mục | Upload ảnh và alt text. |
| `D01.07` | Sắp xếp thứ tự hiển thị | Lưu thứ tự không xung đột. |
| `D01.08` | Thiết lập danh mục nổi bật | Đánh dấu để homepage dùng. |
| `D01.09` | Tìm kiếm danh mục | Tìm theo tên/mã, trạng thái. |
| `D01.10` | Thiết lập danh mục theo kênh bán hàng | Chọn kênh được công khai hoặc bán. |

<a id="d02"></a>

#### D02. Quản lý sản phẩm

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý · **Số hạng mục:** 31  
**Phụ thuộc/liên kết:** D01, D03, C03, C04

**Quy tắc nghiệp vụ:** Giá và tùy chọn phiên bản hóa; món có lịch sử chỉ ngừng bán; giá vốn không công khai; trạng thái thủ công và khả dụng kho tách riêng.

**Nghiệm thu module:** Đổi giá 35k thành 40k, đơn cũ giữ 35k; tạm hết món khóa cả POS/web; import lỗi không ghi nửa chừng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D02.01` | Thêm sản phẩm | Tạo SKU, tên, danh mục, trạng thái nháp. |
| `D02.02` | Chỉnh sửa sản phẩm | Cập nhật thuộc tính và xuất bản theo quyền. |
| `D02.03` | Sao chép sản phẩm | Tạo món nháp mã mới, không sao chép lịch sử. |
| `D02.04` | Ngừng kinh doanh sản phẩm | Vô hiệu bán mới, giữ tham chiếu đơn. |
| `D02.05` | Quản lý mã sản phẩm | SKU duy nhất, hỗ trợ mã biến thể. |
| `D02.06` | Quản lý tên sản phẩm | Tên hiển thị, tìm kiếm và snapshot đơn. |
| `D02.07` | Quản lý mô tả ngắn | Tóm tắt trên thẻ menu. |
| `D02.08` | Quản lý mô tả chi tiết | Nội dung đã làm sạch cho trang chi tiết. |
| `D02.09` | Quản lý ảnh đại diện | Chọn ảnh chính, kiểm tra file và alt. |
| `D02.10` | Quản lý bộ ảnh sản phẩm | Thêm, xóa liên kết, sắp xếp ảnh. |
| `D02.11` | Quản lý thành phần | Lưu danh sách công khai, tách BOM bí mật. |
| `D02.12` | Quản lý thông tin dị ứng | Khai báo dị nguyên, cảnh báo nhiễm chéo nếu có. |
| `D02.13` | Quản lý giá bán | Thiết lập giá cơ sở VND không âm. |
| `D02.14` | Quản lý giá bán theo size | Đặt giá tuyệt đối hoặc chênh lệch thống nhất. |
| `D02.15` | Quản lý giá theo kênh bán hàng | Giá theo dine-in/pickup/delivery, quy tắc ưu tiên. |
| `D02.16` | Quản lý giá theo cơ sở | Override giá theo cơ sở, fallback giá chung. |
| `D02.17` | Quản lý giá vốn | Xem giá vốn ước tính hoặc actual theo quyền. |
| `D02.18` | Quản lý lợi nhuận từng sản phẩm | Tính biên gộp theo giá thuần và giá vốn. |
| `D02.19` | Thiết lập sản phẩm nổi bật | Đánh dấu và thứ tự hiển thị. |
| `D02.20` | Thiết lập sản phẩm mới | Đặt cờ hoặc thời hạn tự hết. |
| `D02.21` | Thiết lập sản phẩm theo mùa | Giới hạn ngày/kênh bán. |
| `D02.22` | Thiết lập thời gian được phép bán | Khung giờ, ngày trong tuần, ngoại lệ. |
| `D02.23` | Đánh dấu tạm hết món | Khóa bán thủ công, có lý do và thời hạn nếu cần. |
| `D02.24` | Tự động ngừng nhận đơn khi thiếu nguyên liệu | Tính available theo công thức, kiểm tra lúc xác nhận. |
| `D02.25` | Quản lý sản phẩm liên quan | Gắn món gợi ý, loại món ngừng bán. |
| `D02.26` | Liên kết công thức pha chế | Gán phiên bản hiệu lực theo biến thể. |
| `D02.27` | Liên kết quầy pha chế | Chọn quầy nhận ticket. |
| `D02.28` | Quản lý lịch sử thay đổi giá | Ghi giá cũ/mới, người sửa, thời điểm hiệu lực. |
| `D02.29` | Cập nhật hàng loạt sản phẩm | Preview thay đổi, xác nhận và báo từng lỗi. |
| `D02.30` | Nhập danh sách sản phẩm từ Excel | Template, validate SKU/giá/danh mục, preview trước import. |
| `D02.31` | Xuất danh sách sản phẩm ra Excel | Xuất theo quyền, loại giá vốn nếu không được xem. |

<a id="d03"></a>

#### D03. Quản lý size, topping và tùy chọn

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** D02, C03

**Quy tắc nghiệp vụ:** Mỗi nhóm quy định min/max, bắt buộc, mặc định; lựa chọn phải khả dụng theo sản phẩm; phụ thu tính server.

**Nghiệm thu module:** Chọn quá max bị từ chối, mặc định đúng; tắt topping khiến không đặt mới nhưng đơn cũ giữ snapshot.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D03.01` | Tạo kích thước sản phẩm | Tạo mã và tên size, gán thứ tự. |
| `D03.02` | Chỉnh sửa kích thước | Đổi tên/trạng thái, giữ biến thể lịch sử. |
| `D03.03` | Thiết lập giá chênh lệch theo size | Chọn mô hình giá và tính nhất quán. |
| `D03.04` | Tạo nhóm topping | Tạo nhóm với giới hạn chọn. |
| `D03.05` | Thêm topping | Tạo mã, tên, trạng thái và nhóm. |
| `D03.06` | Chỉnh sửa topping | Cập nhật thông tin và thời điểm hiệu lực. |
| `D03.07` | Thiết lập giá topping | Giá phụ thu theo lựa chọn/số lượng. |
| `D03.08` | Gán topping theo sản phẩm | Chỉ cho phép topping đã gán. |
| `D03.09` | Thiết lập số lượng topping tối đa | Giới hạn theo nhóm hoặc từng lựa chọn. |
| `D03.10` | Thiết lập tùy chọn lượng đường | Danh sách mức đường và giá/định lượng nếu có. |
| `D03.11` | Thiết lập tùy chọn lượng đá | Danh sách mức đá theo món. |
| `D03.12` | Thiết lập tùy chọn nóng, lạnh | Cho chọn nhiệt độ hợp lệ. |
| `D03.13` | Tạo nhóm tùy chọn riêng | Tạo nhóm sữa, shot, độ ngọt hoặc yêu cầu khác. |
| `D03.14` | Thiết lập tùy chọn bắt buộc | Đặt số lựa chọn tối thiểu và validation. |
| `D03.15` | Thiết lập tùy chọn mặc định | Đặt mặc định nằm trong giới hạn nhóm. |
| `D03.16` | Thiết lập giá phát sinh | Tính phụ thu từng tùy chọn, không cho sửa client. |
| `D03.17` | Liên kết tùy chọn với nguyên liệu | Gắn delta BOM và đơn vị. |
| `D03.18` | Quản lý trạng thái còn hoặc hết topping | Tắt thủ công hoặc theo tồn, đồng bộ kênh. |

<a id="d04"></a>

#### D04. Quản lý combo

**Ưu tiên:** P1 · **Vai trò:** Chủ, quản lý · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** D02, D03, C03

**Quy tắc nghiệp vụ:** Combo lưu cấu phần, giá và phân bổ giảm giá; kho trừ từng thành phần; không bán nếu thành phần bắt buộc hết.

**Nghiệm thu module:** Mua combo có hai món, kiểm tra KDS, kho, phân bổ giá và hoàn một món.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D04.01` | Tạo combo | Tạo mã, tên, mô tả và trạng thái. |
| `D04.02` | Chỉnh sửa combo | Phiên bản hóa thành phần và giá. |
| `D04.03` | Chọn sản phẩm thành phần | Gắn biến thể hợp lệ với combo. |
| `D04.04` | Thiết lập số lượng sản phẩm | Đặt số lượng mỗi thành phần. |
| `D04.05` | Thiết lập giá combo | Đặt giá gói và cách phân bổ doanh thu. |
| `D04.06` | Cho phép khách lựa chọn món trong combo | Định nghĩa nhóm món thay thế và min/max. |
| `D04.07` | Thiết lập thời gian áp dụng | Ngày/giờ hiệu lực, tự hết hạn. |
| `D04.08` | Thiết lập điều kiện bán | Kênh, cơ sở, tồn và điều kiện khác. |
| `D04.09` | Hiển thị combo trên website | Công khai khi hợp lệ, hiện thành phần. |
| `D04.10` | Hiển thị combo trên POS | Cho chọn cấu phần và gửi ticket từng món. |
| `D04.11` | Tính giá vốn combo | Cộng giá vốn thành phần và phụ phí nguyên liệu. |
| `D04.12` | Thống kê doanh thu combo | Tách số gói, doanh thu phân bổ và giá vốn. |

<a id="d05"></a>

#### D05. Quản lý nhân viên

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý, nhân sự · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** F01, F02, D06

**Quy tắc nghiệp vụ:** Hồ sơ nhân viên khác tài khoản; dữ liệu hợp đồng/lương giới hạn quyền; nghỉ việc thu hồi phiên, không xóa lịch sử.

**Nghiệm thu module:** Tạo nhân viên, cấp quyền phục vụ, thử xem lợi nhuận bị chặn; nghỉ việc không đăng nhập lại được.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D05.01` | Thêm nhân viên | Tạo hồ sơ với mã duy nhất và trạng thái. |
| `D05.02` | Chỉnh sửa hồ sơ | Sửa trường được phép, ghi lịch sử. |
| `D05.03` | Quản lý mã nhân viên | Mã ổn định để chấm công và báo cáo. |
| `D05.04` | Quản lý ảnh đại diện | Upload ảnh riêng tư được phép. |
| `D05.05` | Quản lý thông tin liên hệ | Lưu tối thiểu cần thiết, giới hạn truy cập. |
| `D05.06` | Quản lý ngày vào làm | Ngày bắt đầu và lịch sử thay đổi. |
| `D05.07` | Quản lý vị trí công việc | Gán chức danh nghiệp vụ. |
| `D05.08` | Quản lý bộ phận | Gán thu ngân, phục vụ, pha chế, kho. |
| `D05.09` | Quản lý loại hình làm việc | Full-time, part-time hoặc loại phù hợp. |
| `D05.10` | Quản lý hồ sơ và hợp đồng lao động | Lưu tài liệu, hiệu lực và quyền truy cập hạn chế. |
| `D05.11` | Tạo tài khoản nhân viên | Gửi thông tin kích hoạt an toàn, không lưu mật khẩu thô. |
| `D05.12` | Gán vai trò | Gán quyền theo nhiệm vụ, có hiệu lực và nhật ký. |
| `D05.13` | Gán cơ sở làm việc | Giới hạn phạm vi truy cập theo cơ sở. |
| `D05.14` | Khóa tài khoản | Chặn đăng nhập, thu hồi phiên hoạt động. |
| `D05.15` | Khôi phục tài khoản | Mở khóa sau kiểm tra, không tự cấp quyền cũ sai phạm vi. |
| `D05.16` | Ghi nhận nhân viên nghỉ việc | Lưu ngày nghỉ, bàn giao, vô hiệu tài khoản. |
| `D05.17` | Theo dõi lịch sử hoạt động | Tra audit theo nhân viên và quyền. |
| `D05.18` | Thống kê hiệu suất bán hàng | Tổng đơn/món/doanh thu theo vai trò thực hiện. |
| `D05.19` | Thống kê hiệu suất pha chế | Số món, thời gian, remake và lỗi. |
| `D05.20` | Xuất danh sách nhân viên | Xuất trường được phép, không xuất dữ liệu nhạy cảm mặc định. |

<a id="d06"></a>

#### D06. Quản lý lịch làm việc và chấm công

**Ưu tiên:** P1 · **Vai trò:** Nhân viên, quản lý, nhân sự · **Số hạng mục:** 23  
**Phụ thuộc/liên kết:** D05, D07

**Quy tắc nghiệp vụ:** Ca nhân sự tách ca két; hỗ trợ ca qua ngày; chấm công thô không sửa trực tiếp, điều chỉnh có phê duyệt.

**Nghiệm thu module:** Ca 22h–02h tính 4 giờ trước nghỉ; thử trùng ca, quên checkout và điều chỉnh có audit.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D06.01` | Tạo ca làm việc | Tạo mẫu ca với tên, giờ và cơ sở. |
| `D06.02` | Thiết lập giờ bắt đầu và kết thúc | Lưu cả quy tắc qua ngày và thời gian nghỉ. |
| `D06.03` | Phân ca nhân viên | Gán lịch, chặn trùng hoặc cảnh báo xung đột. |
| `D06.04` | Xem lịch làm việc theo ngày | Hiển thị nhân viên/ca trong ngày kinh doanh. |
| `D06.05` | Xem lịch làm việc theo tuần | Lưới tuần theo bộ phận. |
| `D06.06` | Xem lịch làm việc theo tháng | Lịch tháng, lọc cơ sở/nhân viên. |
| `D06.07` | Sao chép lịch làm việc | Tạo lịch nháp từ kỳ trước, kiểm tra xung đột. |
| `D06.08` | Đăng ký ca làm | Nhân viên gửi yêu cầu chọn ca còn khả dụng. |
| `D06.09` | Yêu cầu đổi ca | Chọn ca và nhân viên thay thế nếu cần. |
| `D06.10` | Phê duyệt đổi ca | Quản lý kiểm tra trùng lịch và cập nhật nguyên tử. |
| `D06.11` | Xin nghỉ phép | Nhập thời gian, loại nghỉ, ghi chú tối thiểu. |
| `D06.12` | Phê duyệt nghỉ phép | Duyệt/từ chối, cập nhật lịch và số dư nếu áp dụng. |
| `D06.13` | Chấm công vào ca | Lưu timestamp server và nhân viên, chặn trùng. |
| `D06.14` | Chấm công ra ca | Liên kết lần vào, xử lý ca qua ngày. |
| `D06.15` | Quản lý thời gian nghỉ giữa ca | Ghi khoảng nghỉ, tính giờ công theo chính sách. |
| `D06.16` | Ghi nhận đi muộn | So giờ thực tế với lịch và dung sai. |
| `D06.17` | Ghi nhận về sớm | So giờ ra với lịch được duyệt. |
| `D06.18` | Ghi nhận tăng ca | Tách giờ ngoài ca, yêu cầu xác nhận. |
| `D06.19` | Ghi nhận vắng mặt | Đánh dấu ca thiếu công sau đối chiếu. |
| `D06.20` | Yêu cầu điều chỉnh chấm công | Nhân viên gửi giờ đề xuất và lý do. |
| `D06.21` | Phê duyệt điều chỉnh | Quản lý tạo bản điều chỉnh, giữ bản gốc. |
| `D06.22` | Tổng hợp số giờ làm việc | Tính giờ thường, nghỉ, tăng ca theo kỳ. |
| `D06.23` | Xuất bảng chấm công | Xuất dữ liệu đã duyệt cho bảng lương. |

<a id="d07"></a>

#### D07. Quản lý tiền lương

**Ưu tiên:** P1 · **Vai trò:** Chủ, nhân sự, kế toán · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** B06, D06, D08, D09

**Quy tắc nghiệp vụ:** Quy tắc lương có hiệu lực theo kỳ; chỉ khoản khấu trừ hợp lệ; bảng đã chốt điều chỉnh bằng kỳ bổ sung; không coi tính lương là đã trả.

**Nghiệm thu module:** Tính lương theo giờ, tạm ứng, thưởng; chốt, trả một phần, kiểm tra sổ quỹ đúng một lần.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D07.01` | Thiết lập mức lương theo giờ | Lưu đơn giá và ngày hiệu lực từng nhân viên. |
| `D07.02` | Thiết lập mức lương theo ca | Lưu mức theo loại ca. |
| `D07.03` | Thiết lập mức lương theo tháng | Lưu mức và quy tắc phân bổ kỳ công. |
| `D07.04` | Thiết lập tiền tăng ca | Cấu hình hệ số theo chính sách hợp lệ đã xác nhận. |
| `D07.05` | Quản lý phụ cấp | Loại, số tiền, điều kiện và kỳ áp dụng. |
| `D07.06` | Quản lý tiền thưởng | Ghi khoản thưởng, lý do và người duyệt. |
| `D07.07` | Quản lý khoản khấu trừ hợp lệ | Ghi khoản, căn cứ, giới hạn và phê duyệt. |
| `D07.08` | Quản lý tiền tạm ứng | Ghi khoản đã ứng và số còn phải khấu trừ. |
| `D07.09` | Quản lý tiền tip | Theo dõi tip và quy tắc phân bổ riêng. |
| `D07.10` | Tổng hợp dữ liệu chấm công | Lấy giờ công đã duyệt, cảnh báo dữ liệu thiếu. |
| `D07.11` | Tự động tính lương | Tính lương cơ bản, cộng/trừ và làm tròn theo quy tắc. |
| `D07.12` | Tạo bảng lương | Sinh bảng nháp theo kỳ, tránh trùng nhân viên/kỳ. |
| `D07.13` | Kiểm tra và phê duyệt bảng lương | Duyệt sau đối chiếu, hiển thị chênh lệch. |
| `D07.14` | Chốt bảng lương | Khóa snapshot công thức và dữ liệu. |
| `D07.15` | Ghi nhận thanh toán lương | Ghi khoản chi thực tế, liên kết bảng lương. Trả tiền mặt thì trừ két của ca đang mở (BR-04). |
| `D07.16` | Cung cấp phiếu lương cho nhân viên | Chỉ nhân viên tương ứng và người có quyền xem. |
| `D07.17` | Tra cứu lịch sử trả lương | Lọc kỳ, trạng thái, số đã trả/còn nợ. |
| `D07.18` | Xuất bảng lương Excel | Xuất theo quyền hạn, bảo vệ tệp và dữ liệu. |

<a id="d08"></a>

#### D08. Quản lý thu chi

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý, kế toán · **Số hạng mục:** 23  
**Phụ thuộc/liên kết:** B04, B06, C06, D09

**Quy tắc nghiệp vụ:** Phân loại dòng tiền khác doanh thu/chi phí; nhập kho là tài sản tới khi tiêu hao; góp/rút vốn không là doanh thu/chi phí; tránh ghi trùng nguồn POS.

**Nghiệm thu module:** Nhập hàng, bán hàng, trả lương, góp vốn; kiểm tra báo cáo tiền và lợi nhuận không bị cộng trùng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D08.01` | Tạo danh mục khoản thu | Khai báo mã, nhóm thu, bản chất tài chính. |
| `D08.02` | Tạo danh mục khoản chi | Khai báo nhóm chi và cách phân loại báo cáo. |
| `D08.03` | Tạo phiếu thu | Nhập nguồn, quỹ, số tiền, ngày, chứng từ; post theo quyền. Thu tiền mặt thì cộng két của ca đang mở (BR-04). |
| `D08.04` | Tạo phiếu chi | Nhập mục đích, người nhận, quỹ, số tiền, chứng từ. Chi tiền mặt thì trừ két của ca đang mở (BR-04). |
| `D08.05` | Ghi nhận doanh thu bán hàng | Tự động từ sự kiện hoàn thành nghiệp vụ, không nhập tay trùng. |
| `D08.06` | Ghi nhận thu nhập khác | Phân loại thu ngoài bán hàng, không nhầm góp vốn. |
| `D08.07` | Ghi nhận chi phí nguyên liệu | Lấy giá vốn từ tiêu hao hoặc hao hụt; tiền mua hàng ghi riêng. |
| `D08.08` | Ghi nhận chi phí nhân viên | Ghi chi phí theo kỳ lương và thanh toán tương ứng. |
| `D08.09` | Ghi nhận chi phí mặt bằng | Lưu kỳ chi phí, số tiền và khoản trả thực tế. |
| `D08.10` | Ghi nhận chi phí điện, nước | Lưu kỳ sử dụng, hóa đơn và ngày thanh toán. |
| `D08.11` | Ghi nhận chi phí marketing | Gắn chiến dịch hoặc mục đích chi. |
| `D08.12` | Ghi nhận chi phí bảo trì | Gắn thiết bị, chứng từ và ngày thực hiện. |
| `D08.13` | Ghi nhận chi phí vận chuyển | Phân biệt chi mua hàng, giao khách và chi vận hành. |
| `D08.14` | Ghi nhận chi phí phát sinh | Ghi danh mục, lý do và người phê duyệt. |
| `D08.15` | Ghi nhận chủ quán góp vốn | Tăng quỹ và vốn chủ, không tăng doanh thu. |
| `D08.16` | Ghi nhận chủ quán rút vốn | Giảm quỹ và vốn chủ, không tính chi phí hoạt động. |
| `D08.17` | Quản lý khoản thu chi định kỳ | Tạo lịch nhắc hoặc phiếu nháp; không tự coi là đã thanh toán. |
| `D08.18` | Đính kèm hóa đơn, chứng từ | Upload riêng tư, liên kết nguồn và kiểm tra tệp. |
| `D08.19` | Phê duyệt khoản chi | Áp dụng hạn mức theo vai trò, ghi quyết định. |
| `D08.20` | Điều chỉnh phiếu thu chi | Tạo chứng từ đảo/bù, không sửa phiếu đã post. |
| `D08.21` | Tra cứu lịch sử thu chi | Tìm mã, nguồn, người tạo, trạng thái. |
| `D08.22` | Lọc theo danh mục và thời gian | Lọc theo ngày phát sinh, thanh toán và quỹ. |
| `D08.23` | Xuất báo cáo thu chi | Xuất số liệu đã post, phân biệt dòng tiền và chi phí. |

<a id="d09"></a>

#### D09. Quản lý sổ quỹ và dòng tiền

**Ưu tiên:** P0 · **Vai trò:** Chủ, kế toán, thu ngân giới hạn · **Số hạng mục:** 13  
**Phụ thuộc/liên kết:** B04, B06, D08

**Quy tắc nghiệp vụ:** Mỗi giao dịch post một lần; chuyển nội bộ là hai vế cân bằng, không tính thu/chi toàn quán; đối soát không tự sửa tiền.

**Nghiệm thu module:** Chuyển 1tr từ két sang ngân hàng, tổng quỹ không đổi, tiền dự kiến của két giảm 1tr; hoàn tiền mặt giảm đúng két.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D09.01` | Quản lý quỹ tiền mặt | Tạo quỹ/két, cơ sở, người phụ trách. |
| `D09.02` | Quản lý tài khoản ngân hàng | Lưu tên ngân hàng, tài khoản hiển thị che bớt theo quyền. |
| `D09.03` | Quản lý số dư đầu kỳ | Ghi movement opening có duyệt và thời điểm. |
| `D09.04` | Theo dõi tiền vào | Liệt kê giao dịch thu đã xác nhận theo quỹ. |
| `D09.05` | Theo dõi tiền ra | Liệt kê giao dịch chi/hoàn đã xác nhận. |
| `D09.06` | Chuyển tiền giữa các quỹ | Tạo transfer hai vế liên kết, xử lý phí riêng. Vế tiền mặt phải qua két của ca đang mở (BR-04). |
| `D09.07` | Đối soát tiền mặt | So số dư sổ với tiền thực đếm. |
| `D09.08` | Đối soát chuyển khoản | So giao dịch sổ với sao kê hoặc nguồn tích hợp. |
| `D09.09` | Kiểm tra chênh lệch số dư | Hiện khoản chưa khớp, tạo yêu cầu xử lý. |
| `D09.10` | Theo dõi dòng tiền theo ngày | Tổng thu, chi, đầu/cuối ngày, loại chuyển nội bộ. |
| `D09.11` | Theo dõi dòng tiền theo tháng | Tổng hợp theo tháng, quỹ và danh mục. |
| `D09.12` | Cảnh báo số dư thấp | So số dư khả dụng với ngưỡng đã cấu hình. |
| `D09.13` | Xuất sổ quỹ | Xuất giao dịch, số dư chạy và nguồn tham chiếu. |

<a id="d10"></a>

#### D10. Quản lý công nợ

**Ưu tiên:** P1 · **Vai trò:** Chủ, kế toán · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** B04, B06, C06, D09

**Quy tắc nghiệp vụ:** Công nợ chỉ hình thành từ chứng từ/ngoại lệ được duyệt; không thanh toán vượt dư nợ; không xóa khoản đã phát sinh.

**Nghiệm thu module:** Tạo nợ 1tr, trả 400k rồi 600k, số dư về 0; thử trả vượt bị chặn.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D10.01` | Quản lý khoản phải thu | Theo dõi khách/đối tác, chứng từ, số tiền và kỳ hạn. |
| `D10.02` | Quản lý khoản phải trả | Theo dõi nhà cung cấp, hóa đơn và hạn trả. |
| `D10.03` | Ghi nhận khách hàng mua chịu nếu được phép | Kiểm tra hạn mức, chủ duyệt, liên kết đơn. |
| `D10.04` | Ghi nhận nợ nhà cung cấp | Tạo khoản phải trả từ chứng từ mua hàng. |
| `D10.05` | Ghi nhận thanh toán công nợ | Tạo giao dịch phân bổ vào chứng từ và sổ quỹ. Tiền mặt phải qua két của ca đang mở (BR-04). |
| `D10.06` | Thanh toán công nợ từng phần | Giảm dư nợ theo phần thực trả. |
| `D10.07` | Thiết lập thời hạn thanh toán | Lưu due date theo điều khoản. |
| `D10.08` | Cảnh báo công nợ đến hạn | Thông báo trước số ngày cấu hình. |
| `D10.09` | Cảnh báo công nợ quá hạn | Hiện dư nợ và tuổi nợ quá hạn. |
| `D10.10` | Xem lịch sử công nợ | Tra chứng từ, thanh toán và điều chỉnh. |
| `D10.11` | Đối chiếu công nợ | Tạo bảng đối chiếu theo đối tác/kỳ. |
| `D10.12` | Xuất báo cáo công nợ | Xuất số dư, tuổi nợ và khoản thanh toán. |

<a id="d11"></a>

#### D11. Quản lý tài sản và thiết bị

**Ưu tiên:** P1 · **Vai trò:** Chủ, quản lý, kế toán · **Số hạng mục:** 17  
**Phụ thuộc/liên kết:** D08, F06

**Quy tắc nghiệp vụ:** Tài sản khác nguyên liệu tiêu hao; mua tài sản không mặc nhiên là chi phí toàn bộ kỳ; khấu hao quản trị theo chính sách đã chọn.

**Nghiệm thu module:** Thêm máy pha, đặt bảo trì, ghi chi sửa và thanh lý; giữ lịch sử.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D11.01` | Quản lý danh mục tài sản | Phân loại máy móc, nội thất, thiết bị. |
| `D11.02` | Thêm tài sản | Tạo mã, tên, giá trị, cơ sở, trạng thái. |
| `D11.03` | Quản lý máy pha cà phê | Lưu model, serial, vị trí, lịch bảo trì. |
| `D11.04` | Quản lý máy xay cà phê | Lưu thông số nhận diện, tình trạng và phụ kiện. |
| `D11.05` | Quản lý tủ lạnh, máy làm đá | Lưu thiết bị, bảo hành và lịch vệ sinh/bảo trì. |
| `D11.06` | Quản lý bàn ghế và dụng cụ | Theo dõi số lượng, tình trạng và khu vực. |
| `D11.07` | Quản lý thiết bị POS | Gắn mã thiết bị với trạm/két. |
| `D11.08` | Quản lý giá trị mua | Lưu nguyên giá, chứng từ và chi phí liên quan. |
| `D11.09` | Quản lý ngày mua | Lưu ngày mua và ngày đưa vào sử dụng. |
| `D11.10` | Quản lý thời hạn bảo hành | Lưu nhà cung cấp, hạn và điều kiện. |
| `D11.11` | Theo dõi tình trạng sử dụng | Đang dùng, bảo trì, hỏng, thanh lý. |
| `D11.12` | Lập lịch bảo trì | Tạo lịch và người phụ trách. |
| `D11.13` | Cảnh báo đến hạn bảo trì | Thông báo trước hạn theo cấu hình. |
| `D11.14` | Ghi nhận sửa chữa | Lưu sự cố, công việc, ngày hoàn thành. |
| `D11.15` | Ghi nhận chi phí sửa chữa | Liên kết phiếu chi/chứng từ, tránh trùng. |
| `D11.16` | Theo dõi khấu hao tài sản | Tính theo phương pháp và thời gian được duyệt. |
| `D11.17` | Quản lý thanh lý tài sản | Ghi ngày, giá trị còn lại, tiền thu và lý do. |

<a id="d12"></a>

#### D12. Dashboard tổng quan

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý theo quyền · **Số hạng mục:** 28  
**Phụ thuộc/liên kết:** B03, B04, C04, D08, D13

**Quy tắc nghiệp vụ:** KPI thống nhất định nghĩa và ngày kinh doanh; phân quyền giá vốn/lợi nhuận ở API; đánh dấu số liệu ước tính/chưa chốt.

**Nghiệm thu module:** So dashboard với báo cáo cùng kỳ; đơn hủy, hoàn tiền, góp vốn và chuyển quỹ không làm sai KPI.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D12.01` | Tổng doanh thu hôm nay | Tổng doanh thu thuần được ghi nhận theo ngày kinh doanh. |
| `D12.02` | Tổng doanh thu trong tháng | Tổng theo tháng tại múi giờ cơ sở. |
| `D12.03` | Tổng số đơn hàng | Tách đơn hoàn tất, đang xử lý, hủy. |
| `D12.04` | Tổng số món đã bán | Đếm số lượng bán hợp lệ, trừ dòng hoàn theo chính sách. |
| `D12.05` | Tổng lượt khách | Dùng số khách nhân viên ghi hoặc hồ sơ; nếu không có thì ghi chưa đủ dữ liệu. |
| `D12.06` | Giá trị đơn hàng trung bình | Doanh thu thuần chia số đơn bán hợp lệ. |
| `D12.07` | Tổng giá vốn | Tổng chi phí tiêu hao gắn món đã ghi nhận doanh thu. |
| `D12.08` | Tổng chi phí | Tổng chi phí vận hành theo kỳ, tách hao hụt. |
| `D12.09` | Lợi nhuận gộp | Doanh thu thuần trừ giá vốn hàng bán. |
| `D12.10` | Lợi nhuận hoạt động | Lợi nhuận gộp trừ chi phí hoạt động và hao hụt không nằm trong giá vốn. |
| `D12.11` | Biên lợi nhuận | Chia lợi nhuận cho doanh thu thuần nếu mẫu số dương. |
| `D12.12` | So sánh doanh thu giữa các kỳ | So kỳ tương đương, xử lý kỳ gốc bằng 0. |
| `D12.13` | Biểu đồ doanh thu | Chuỗi thời gian theo giờ/ngày/tháng, điền kỳ không bán bằng 0. |
| `D12.14` | Biểu đồ chi phí | Phân nhóm chi phí, drill-down chứng từ. |
| `D12.15` | Biểu đồ lợi nhuận | Hiện gross và operating theo kỳ. |
| `D12.16` | Top sản phẩm bán chạy | Xếp theo số lượng hợp lệ hoặc doanh thu đã chọn. |
| `D12.17` | Top sản phẩm có lợi nhuận cao | Xếp theo tổng lãi gộp, không nhầm biên phần trăm. |
| `D12.18` | Danh sách sản phẩm bán chậm | Xếp theo kỳ, loại món chưa mở bán. |
| `D12.19` | Thống kê khung giờ đông khách | Dựa trên số đơn/khách thực ghi theo giờ. |
| `D12.20` | Thống kê phương thức thanh toán | Tổng tiền thực thu theo phương thức, trừ hoàn tương ứng. |
| `D12.21` | Thống kê kênh bán hàng | Doanh thu và đơn theo kênh bán chuẩn. |
| `D12.22` | Tình trạng bàn hiện tại | Đếm bàn trống/đang dùng/chờ trả/khóa. |
| `D12.23` | Tình trạng đơn hàng hiện tại | Đếm theo trạng thái nghiệp vụ, có liên kết chi tiết. |
| `D12.24` | Tình trạng nhân viên đang làm việc | Dựa trên chấm công hoặc ca bán, ghi rõ nguồn. |
| `D12.25` | Cảnh báo tồn kho | Liệt kê nguyên liệu dưới ngưỡng và lô sắp hết hạn. |
| `D12.26` | Cảnh báo bất thường trong kinh doanh | Quy tắc định lượng như lệch két, nhiều hủy/hoàn. |
| `D12.27` | Lọc dashboard theo khoảng thời gian | Lọc kỳ, cơ sở, kênh theo quyền. |
| `D12.28` | Theo dõi dashboard từ xa trên điện thoại | Giao diện responsive, bảo mật phiên, cập nhật thời gian dữ liệu. |

<a id="d13"></a>

#### D13. Báo cáo và thống kê

**Ưu tiên:** P0–P1 · **Vai trò:** Chủ, quản lý, kế toán theo quyền · **Số hạng mục:** 45  
**Phụ thuộc/liên kết:** D12, các module nghiệp vụ

**Quy tắc nghiệp vụ:** Dùng chung read model và định nghĩa KPI; báo cáo có kỳ, múi giờ, bộ lọc, nguồn, trạng thái chốt; xuất theo đúng quyền. P0 chỉ báo cáo vận hành cơ bản, còn lại theo module.

**Nghiệm thu module:** Đối chiếu tổng với giao dịch nguồn; export khớp bộ lọc; người không có quyền không xem được giá vốn qua file/API.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `D13.01` | Báo cáo doanh thu theo ngày | Nhóm doanh thu thuần theo ngày kinh doanh. |
| `D13.02` | Báo cáo doanh thu theo tuần | Nhóm tuần theo quy ước bắt đầu tuần. |
| `D13.03` | Báo cáo doanh thu theo tháng | Nhóm tháng, hỗ trợ so kỳ trước. |
| `D13.04` | Báo cáo doanh thu theo quý | Nhóm quý theo năm báo cáo. |
| `D13.05` | Báo cáo doanh thu theo năm | Tổng hợp năm, chi tiết tháng. |
| `D13.06` | Báo cáo doanh thu theo khung giờ | Nhóm thời điểm ghi nhận doanh thu, chỉ rõ mốc dùng. |
| `D13.07` | Báo cáo doanh thu theo nhân viên | Phân bổ theo nhân viên phụ trách, không cộng trùng nhiều vai trò. |
| `D13.08` | Báo cáo doanh thu theo sản phẩm | Tổng số lượng và doanh thu dòng sau phân bổ giảm giá. |
| `D13.09` | Báo cáo doanh thu theo danh mục | Nhóm theo danh mục snapshot tại bán. |
| `D13.10` | Báo cáo doanh thu theo kênh bán | Tách tại bàn, pickup, delivery; nguồn QR/POS là chiều riêng. |
| `D13.11` | Báo cáo doanh thu theo khu vực | Nhóm theo khu vực bàn snapshot, có nhóm không bàn. |
| `D13.12` | Báo cáo doanh thu theo chi nhánh | Tổng từng cơ sở trong phạm vi quyền. |
| `D13.13` | Báo cáo giá vốn | Tổng actual COGS và đối chiếu ước tính nếu thiếu dữ liệu. |
| `D13.14` | Báo cáo lợi nhuận từng sản phẩm | Doanh thu thuần dòng trừ giá vốn dòng. |
| `D13.15` | Báo cáo lợi nhuận toàn quán | Gross, chi phí hoạt động, hao hụt và operating profit. |
| `D13.16` | Báo cáo chi phí | Nhóm theo danh mục, kỳ phát sinh và trạng thái. |
| `D13.17` | Báo cáo dòng tiền | Thu/chi thực, số dư đầu/cuối, chuyển nội bộ. |
| `D13.18` | Báo cáo công nợ | Dư phải thu/trả, tuổi nợ và thanh toán. |
| `D13.19` | Báo cáo tồn kho | Tồn tại thời điểm, reserved, available và giá trị. |
| `D13.20` | Báo cáo nhập xuất tồn | Đầu kỳ, nhập, xuất, điều chỉnh, cuối kỳ. |
| `D13.21` | Báo cáo tiêu hao nguyên liệu | Lượng và giá trị theo nguyên liệu/mục đích. |
| `D13.22` | Báo cáo thất thoát và hao hụt | Tách hủy, hỏng, remake, chênh lệch; không tính trùng. |
| `D13.23` | Báo cáo chênh lệch kiểm kê | So lý thuyết và thực đếm, lý do, phê duyệt. |
| `D13.24` | Báo cáo nhà cung cấp | Giá trị mua, giao đúng hạn, công nợ và chất lượng. |
| `D13.25` | Báo cáo mua hàng | Đơn mua, đã nhận, trả hàng, giá trị. |
| `D13.26` | Báo cáo nhân viên | Danh sách, trạng thái, chỉ số công việc theo quyền. |
| `D13.27` | Báo cáo chấm công | Giờ thường, nghỉ, tăng ca, điều chỉnh. |
| `D13.28` | Báo cáo tiền lương | Tổng lương, đã trả, còn phải trả theo kỳ. |
| `D13.29` | Báo cáo khách hàng mới | Đếm hồ sơ có giao dịch hợp lệ đầu tiên trong kỳ. |
| `D13.30` | Báo cáo khách hàng quay lại | Đếm khách có giao dịch trước kỳ và mua lại trong kỳ. |
| `D13.31` | Báo cáo thành viên | Hạng, điểm phát hành, sử dụng, hết hạn. |
| `D13.32` | Báo cáo khuyến mãi | Doanh thu đơn áp dụng, giá trị giảm và số lượt. |
| `D13.33` | Báo cáo sử dụng voucher | Phát hành, dùng, thu hồi, hết hạn. |
| `D13.34` | Báo cáo đơn hàng bị hủy | Đơn/món hủy, lý do, actor và giá trị. |
| `D13.35` | Báo cáo giao dịch hoàn tiền | Refund theo phương thức, trạng thái và đơn gốc. |
| `D13.36` | Báo cáo chốt ca | Đầu ca, thu/chi, thực đếm, chênh lệch. |
| `D13.37` | Báo cáo phương thức thanh toán | Tiền thực thu ròng theo phương thức. |
| `D13.38` | Báo cáo hiệu suất pha chế | Thời gian chờ, pha, số món và remake. |
| `D13.39` | Báo cáo hiệu suất sử dụng bàn | Tỷ lệ sử dụng, vòng quay bàn và thời gian phục vụ. |
| `D13.40` | Báo cáo đánh giá khách hàng | Điểm trung bình, phân bố, vấn đề thường gặp. |
| `D13.41` | So sánh báo cáo giữa các kỳ | Chọn hai kỳ và hiển thị chênh lệch tuyệt đối/tỷ lệ. |
| `D13.42` | Xuất báo cáo Excel | Xuất dữ liệu theo lọc, tiêu đề, kỳ và định dạng số. |
| `D13.43` | Xuất báo cáo PDF | Xuất bản dễ in, có kỳ và thông tin cơ sở. |
| `D13.44` | In báo cáo | Bản in tối ưu, không thay đổi dữ liệu nguồn. |
| `D13.45` | Gửi báo cáo định kỳ tự động | Cấu hình lịch/người nhận có quyền, log gửi và retry. |


<a id="e-modules"></a>

### PHÂN HỆ E — CRM, MARKETING VÀ QUẢN TRỊ WEBSITE

<a id="e01"></a>

#### E01. Quản lý khách hàng – CRM

**Ưu tiên:** P1 · **Vai trò:** CRM, thu ngân giới hạn, quản lý · **Số hạng mục:** 23  
**Phụ thuộc/liên kết:** A08, B03, E02

**Quy tắc nghiệp vụ:** Dữ liệu tối thiểu, tìm theo liên hệ đã xác minh; hợp nhất không mất giao dịch; marketing cần đồng ý riêng.

**Nghiệm thu module:** Tạo khách trùng điện thoại, hợp nhất, kiểm tra đơn và điểm giữ nguyên; thu ngân không xuất hàng loạt.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E01.01` | Thêm khách hàng | Tạo hồ sơ tối thiểu và mã, kiểm tra trùng. |
| `E01.02` | Chỉnh sửa thông tin khách hàng | Sửa trường có quyền và audit thay đổi. |
| `E01.03` | Quản lý mã khách hàng | Mã duy nhất, ổn định sau hợp nhất. |
| `E01.04` | Quản lý số điện thoại | Chuẩn hóa, xác minh và che bớt theo quyền. |
| `E01.05` | Quản lý email | Chuẩn hóa, xác minh, tránh trùng không hợp lệ. |
| `E01.06` | Quản lý ngày sinh | Tùy chọn, chỉ thu khi có mục đích rõ. |
| `E01.07` | Quản lý lịch sử mua hàng | Liên kết đơn hợp lệ và refund. |
| `E01.08` | Theo dõi tổng chi tiêu | Tổng doanh thu thuần của khách, trừ hoàn theo kỳ. |
| `E01.09` | Theo dõi số lần mua hàng | Đếm đơn hoàn thành hợp lệ. |
| `E01.10` | Theo dõi ngày mua gần nhất | Lấy mốc giao dịch hợp lệ cuối. |
| `E01.11` | Theo dõi món yêu thích | Thống kê tần suất mua hoặc danh sách tự lưu. |
| `E01.12` | Phân loại khách hàng mới | Theo ngày mua hợp lệ đầu tiên. |
| `E01.13` | Phân loại khách hàng thân thiết | Theo ngưỡng tần suất/chi tiêu đã cấu hình. |
| `E01.14` | Phân loại khách hàng VIP | Theo hạng hoặc phân nhóm được duyệt. |
| `E01.15` | Phân loại khách lâu chưa quay lại | Theo số ngày không có giao dịch hợp lệ. |
| `E01.16` | Gắn nhãn khách hàng | Gắn tag nghiệp vụ, tránh thông tin nhạy cảm không cần thiết. |
| `E01.17` | Tạo nhóm khách hàng | Nhóm tĩnh hoặc điều kiện động. |
| `E01.18` | Quản lý ghi chú khách hàng | Ghi chú phục vụ cần thiết, giới hạn quyền. |
| `E01.19` | Tìm kiếm và lọc khách hàng | Lọc tên, mã, liên hệ, nhóm và hạng. |
| `E01.20` | Phát hiện và hợp nhất hồ sơ trùng | Preview, chọn hồ sơ chính, bảo toàn đơn/điểm, audit. |
| `E01.21` | Quản lý sự đồng ý nhận quảng cáo | Lưu kênh, thời điểm, nguồn, phiên bản và thu hồi. |
| `E01.22` | Nhập danh sách khách hàng từ Excel | Validate và preview; không mặc định consent. |
| `E01.23` | Xuất danh sách khách hàng theo quyền | Xuất tối thiểu trường cần, ghi nhật ký. |

<a id="e02"></a>

#### E02. Quản lý thành viên và tích điểm

**Ưu tiên:** P1 · **Vai trò:** CRM, chủ, khách · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** E01, B04, E04

**Quy tắc nghiệp vụ:** Điểm là ledger, không sửa số dư trực tiếp; cộng một lần khi thanh toán/đơn đủ điều kiện; giữ chỗ khi dùng; hoàn tiền thu hồi điểm theo quy tắc.

**Nghiệm thu module:** Đơn 100k được 10 điểm với tỷ lệ 10k/điểm, webhook lặp không cộng lại; hoàn 50k điều chỉnh đúng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E02.01` | Tạo chương trình thành viên | Khai báo tên, ngày hiệu lực và điều khoản. |
| `E02.02` | Tạo các hạng thành viên | Khai báo tên, thứ tự và ngưỡng. |
| `E02.03` | Thiết lập điều kiện lên hạng | Chọn điểm/chi tiêu trong kỳ xét. |
| `E02.04` | Thiết lập điều kiện duy trì hạng | Quy định kỳ xét lại và hạ hạng. |
| `E02.05` | Thiết lập quyền lợi từng hạng | Gắn ưu đãi, điều kiện và giới hạn. |
| `E02.06` | Thiết lập tỷ lệ tích điểm | Cấu hình cơ sở tính, làm tròn, món loại trừ. |
| `E02.07` | Tự động cộng điểm sau thanh toán | Post ledger duy nhất theo đơn đủ điều kiện. |
| `E02.08` | Đổi điểm lấy ưu đãi | Kiểm tra số dư, tạo quyền lợi và giao dịch trừ. |
| `E02.09` | Đổi điểm lấy sản phẩm | Tạo quyền đổi món, kiểm tra tồn khi dùng. |
| `E02.10` | Đổi điểm giảm giá | Tính giá trị quy đổi, giới hạn và giữ điểm. |
| `E02.11` | Thiết lập hạn sử dụng điểm | Cấu hình thời hạn từng lô điểm. |
| `E02.12` | Xử lý điểm hết hạn | Tạo ledger expire theo lô, không xóa lịch sử. |
| `E02.13` | Điều chỉnh điểm có phê duyệt | Cộng/trừ có lý do và người duyệt. |
| `E02.14` | Thu hồi điểm khi hoàn tiền | Tạo reversal theo phần hoàn, xử lý thiếu điểm bằng chính sách. |
| `E02.15` | Xem lịch sử giao dịch điểm | Hiện nguồn, loại, số điểm, số dư. |
| `E02.16` | Tạo thẻ thành viên điện tử | Hiện mã, hạng và trạng thái tài khoản. |
| `E02.17` | Tạo mã QR thành viên | Token định danh giới hạn, không lộ thông tin cá nhân. |
| `E02.18` | Tặng điểm sinh nhật | Chạy theo ngày/kỳ, một lần theo điều kiện. |
| `E02.19` | Tặng điểm theo sự kiện | Tạo chương trình bonus và giới hạn. |
| `E02.20` | Thống kê hiệu quả chương trình | Điểm phát hành, dùng, hết hạn, khách quay lại. |

<a id="e03"></a>

#### E03. Quản lý khuyến mãi

**Ưu tiên:** P1 · **Vai trò:** Chủ, marketing · **Số hạng mục:** 25  
**Phụ thuộc/liên kết:** D02, B03, E02

**Quy tắc nghiệp vụ:** Rule engine xác định ưu tiên/cộng dồn; server tính giá; giới hạn lượt dùng nguyên tử; không giảm dưới 0; lưu snapshot ưu đãi.

**Nghiệm thu module:** Hai khuyến mãi xung đột chọn đúng quy tắc; hết ngân sách hoặc hết giờ không áp dụng; đơn cũ giữ giá.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E03.01` | Tạo chương trình khuyến mãi | Tạo tên, loại, điều kiện, trạng thái nháp. |
| `E03.02` | Chỉnh sửa chương trình | Phiên bản hóa rule đã sử dụng. |
| `E03.03` | Kích hoạt chương trình | Validate điều kiện, ngày, phạm vi trước bật. |
| `E03.04` | Tạm dừng chương trình | Chặn áp dụng mới, giữ lịch sử. |
| `E03.05` | Giảm giá theo phần trăm | Tính trên cơ sở giá hợp lệ, giới hạn trần. |
| `E03.06` | Giảm giá theo số tiền | Giảm số tiền cố định, không vượt cơ sở tính. |
| `E03.07` | Mua X tặng Y | Kiểm tra số lượng, món tặng, tồn và giới hạn. |
| `E03.08` | Khuyến mãi theo combo | Áp dụng rule cho gói đã chọn. |
| `E03.09` | Khuyến mãi Happy Hour | Áp dụng theo giờ địa phương và kênh. |
| `E03.10` | Khuyến mãi theo ngày trong tuần | Chọn ngày áp dụng, xử lý qua ngày. |
| `E03.11` | Khuyến mãi theo dịp lễ | Cấu hình ngày bắt đầu/kết thúc cụ thể. |
| `E03.12` | Khuyến mãi sinh nhật | Kiểm tra ngày sinh, cửa sổ và lượt dùng. |
| `E03.13` | Khuyến mãi khách hàng mới | Xác định chưa có đơn hợp lệ trước đó. |
| `E03.14` | Khuyến mãi theo hạng thành viên | Kiểm tra hạng tại thời điểm tính. |
| `E03.15` | Khuyến mãi theo sản phẩm | Chọn SKU/biến thể đủ điều kiện. |
| `E03.16` | Khuyến mãi theo danh mục | Chọn danh mục hợp lệ tại thời điểm bán. |
| `E03.17` | Khuyến mãi theo giá trị đơn hàng | Đặt ngưỡng trước/sau giảm theo rule. |
| `E03.18` | Khuyến mãi theo cơ sở | Chọn danh sách cơ sở áp dụng. |
| `E03.19` | Khuyến mãi theo kênh bán hàng | Giới hạn tại bàn, mang đi, giao. |
| `E03.20` | Thiết lập thời gian áp dụng | Lưu mốc hiệu lực và múi giờ. |
| `E03.21` | Thiết lập ngân sách khuyến mãi | Theo dõi tổng giá trị giảm, chặn vượt nếu giới hạn cứng. |
| `E03.22` | Thiết lập giới hạn sử dụng | Giới hạn tổng, theo khách và theo đơn. |
| `E03.23` | Thiết lập điều kiện cộng dồn | Quy định loại ưu đãi được kết hợp, thứ tự và ưu tiên. |
| `E03.24` | Tự động áp dụng ưu đãi hợp lệ | Tính giá trên server, trả breakdown và lý do. |
| `E03.25` | Thống kê hiệu quả khuyến mãi | Số đơn, giảm giá, doanh thu và lãi gộp liên quan. |

<a id="e04"></a>

#### E04. Quản lý voucher

**Ưu tiên:** P1 · **Vai trò:** Marketing, chủ, thu ngân · **Số hạng mục:** 17  
**Phụ thuộc/liên kết:** E03, E01, B04

**Quy tắc nghiệp vụ:** Mã duy nhất, trạng thái và số lượt; giữ chỗ trong thanh toán rồi commit/release; kiểm tra đồng thời; voucher không phải tiền mặt.

**Nghiệm thu module:** Hai đơn tranh voucher một lượt chỉ một thành công; thanh toán thất bại giải phóng theo rule.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E04.01` | Tạo mã voucher | Sinh mã duy nhất, gắn rule và trạng thái. |
| `E04.02` | Tạo hàng loạt voucher | Sinh batch mã không trùng, giới hạn số lượng. |
| `E04.03` | Thiết lập giá trị giảm | Chọn phần trăm/số tiền và cơ sở tính. |
| `E04.04` | Thiết lập mức giảm tối đa | Đặt trần giảm theo voucher. |
| `E04.05` | Thiết lập giá trị đơn tối thiểu | Kiểm tra subtotal hợp lệ theo rule. |
| `E04.06` | Thiết lập ngày hết hạn | Lưu thời điểm hết hạn, múi giờ. |
| `E04.07` | Thiết lập số lượt sử dụng | Giới hạn tổng lượt và trạng thái. |
| `E04.08` | Giới hạn số lượt trên mỗi khách | Kiểm tra định danh khách đủ tin cậy. |
| `E04.09` | Gán voucher cho khách hàng | Ràng buộc quyền sử dụng theo hồ sơ. |
| `E04.10` | Gán voucher cho nhóm khách | Gắn rule nhóm, kiểm tra lúc dùng. |
| `E04.11` | Phát hành voucher tự động | Chạy trigger hợp lệ, chống phát trùng. |
| `E04.12` | Kiểm tra tính hợp lệ | Kiểm tra hạn, phạm vi, khách, đơn và lượt dùng. |
| `E04.13` | Thu hồi voucher | Vô hiệu lượt chưa dùng, không sửa hóa đơn cũ. |
| `E04.14` | Xử lý voucher khi hủy, hoàn đơn | Khôi phục hoặc không theo chính sách được lưu. |
| `E04.15` | Theo dõi lịch sử sử dụng | Hiện đơn, khách, giá trị, thời điểm và trạng thái. |
| `E04.16` | Thống kê tỷ lệ sử dụng | Tính lượt dùng trên lượt phát hành đủ điều kiện. |
| `E04.17` | Quản lý voucher chưa sử dụng | Lọc mã khả dụng, sắp hết hạn, thu hồi. |

<a id="e05"></a>

#### E05. Quản lý chiến dịch Marketing

**Ưu tiên:** P2 · **Vai trò:** Marketing, chủ · **Số hạng mục:** 16  
**Phụ thuộc/liên kết:** E01, E04, F06

**Quy tắc nghiệp vụ:** Chỉ gửi người đã đồng ý kênh tương ứng; có unsubscribe; tránh gửi lặp, giờ gửi phù hợp và hạn mức chi phí.

**Nghiệm thu module:** Khách opt-out bị loại khỏi danh sách; retry không gửi trùng; báo cáo phân biệt gửi và tương tác.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E05.01` | Tạo chiến dịch quảng bá | Tạo mục tiêu, nội dung, kênh và trạng thái nháp. |
| `E05.02` | Xác định nhóm khách mục tiêu | Chọn segment và lọc consent. |
| `E05.03` | Thiết lập ngân sách chiến dịch | Đặt trần chi phí, ghi nhận sử dụng. |
| `E05.04` | Gửi email marketing | Qua provider có unsubscribe, log trạng thái. |
| `E05.05` | Gửi SMS | Qua provider hợp lệ, kiểm tra đồng ý và hạn mức. |
| `E05.06` | Tích hợp Zalo OA | Gửi theo quyền API và mẫu được duyệt nếu cần. |
| `E05.07` | Gửi thông báo website | Gửi in-app hoặc push khi người dùng cho phép. |
| `E05.08` | Gửi lời chúc sinh nhật | Trigger theo ngày sinh và chính sách đồng ý. |
| `E05.09` | Gửi ưu đãi cho khách lâu chưa quay lại | Chọn segment theo ngày mua, giới hạn tần suất. |
| `E05.10` | Gửi giới thiệu sản phẩm mới | Gửi nội dung đã duyệt tới nhóm phù hợp. |
| `E05.11` | Lập lịch gửi tự động | Lưu thời gian, múi giờ và trạng thái job. |
| `E05.12` | Quản lý mẫu nội dung | Tạo template, biến hợp lệ, xem trước. |
| `E05.13` | Quản lý danh sách khách từ chối nhận tin | Suppression list theo kênh, áp dụng ngay. |
| `E05.14` | Theo dõi tỷ lệ mở và tương tác | Dùng sự kiện được phép, ghi hạn chế đo lường. |
| `E05.15` | Theo dõi doanh thu từ chiến dịch | Liên kết UTM/voucher, không khẳng định nhân quả. |
| `E05.16` | Đánh giá hiệu quả chiến dịch | Tổng chi phí, lượt dùng, doanh thu liên quan. |

<a id="e06"></a>

#### E06. Quản lý phản hồi và chăm sóc khách hàng

**Ưu tiên:** P1 · **Vai trò:** CRM, quản lý, khách · **Số hạng mục:** 13  
**Phụ thuộc/liên kết:** A09, E01, B03

**Quy tắc nghiệp vụ:** Ẩn spam theo quy tắc không thao túng đánh giá; không công khai liên hệ; khiếu nại có lịch sử và SLA.

**Nghiệm thu module:** Gửi khiếu nại, phân công, phản hồi, đóng; người khác không đọc dữ liệu riêng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E06.01` | Tiếp nhận đánh giá sản phẩm | Lưu điểm, nội dung, sản phẩm, đơn nếu có. |
| `E06.02` | Tiếp nhận đánh giá dịch vụ | Lưu điểm, cơ sở, phiên và phản hồi. |
| `E06.03` | Duyệt đánh giá trước khi hiển thị | Chọn xuất bản/ẩn theo tiêu chí, lưu lý do. |
| `E06.04` | Phản hồi đánh giá | Đăng phản hồi công khai đã kiểm duyệt. |
| `E06.05` | Tiếp nhận khiếu nại | Tạo ticket có mã và thông tin tối thiểu. |
| `E06.06` | Phân loại khiếu nại | Gán nhóm chất lượng, dịch vụ, thanh toán. |
| `E06.07` | Phân công người xử lý | Gán nhân viên, hạn xử lý và thông báo. |
| `E06.08` | Cập nhật trạng thái xử lý | Mới, đang xử lý, chờ khách, đã giải quyết, đóng. |
| `E06.09` | Ghi nhận phương án giải quyết | Lưu hành động, hoàn tiền nếu liên quan qua B04. |
| `E06.10` | Gửi phản hồi cho khách hàng | Gửi qua kênh hỗ trợ đã xác nhận, log kết quả. |
| `E06.11` | Ẩn nội dung vi phạm hoặc spam | Ẩn theo quy tắc, giữ audit. |
| `E06.12` | Thống kê mức độ hài lòng | Tính điểm trung bình và phân bố theo kỳ. |
| `E06.13` | Thống kê vấn đề thường gặp | Nhóm ticket theo loại, số lượng và thời gian xử lý. |

<a id="e07"></a>

#### E07. Quản trị nội dung website – CMS

**Ưu tiên:** P0 · **Vai trò:** Chủ, content editor · **Số hạng mục:** 30  
**Phụ thuộc/liên kết:** A01, A02, A09, F05

**Quy tắc nghiệp vụ:** Draft/published tách riêng; kiểm tra file, làm sạch HTML; preview có quyền; lịch xuất bản dùng múi giờ cơ sở.

**Nghiệm thu module:** Sửa draft không đổi web; publish và rollback phiên bản thành công; script nguy hiểm bị loại.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E07.01` | Quản lý logo | Upload và chọn logo sáng/tối nếu cần. |
| `E07.02` | Quản lý favicon | Cấu hình icon trình duyệt hợp lệ. |
| `E07.03` | Quản lý màu sắc thương hiệu | Lưu token màu, kiểm tra độ tương phản cơ bản. |
| `E07.04` | Quản lý banner trang chủ | Ảnh desktop/mobile, tiêu đề, CTA, lịch. |
| `E07.05` | Quản lý slider | Sắp xếp slide, trạng thái và điều hướng. |
| `E07.06` | Quản lý nội dung giới thiệu | Chỉnh nội dung và ảnh trang giới thiệu. |
| `E07.07` | Quản lý các khối nội dung trang chủ | Bật/tắt, thứ tự và cấu hình từng khối. |
| `E07.08` | Quản lý menu điều hướng | Tạo link nội bộ/ngoài đã kiểm tra. |
| `E07.09` | Quản lý footer | Chỉnh thông tin, liên kết, bản quyền. |
| `E07.10` | Quản lý hình ảnh không gian | Tạo album và sắp xếp ảnh. |
| `E07.11` | Quản lý thư viện media | Upload, tìm, alt text, quản lý tham chiếu. |
| `E07.12` | Quản lý danh mục bài viết | Tạo tên, slug, thứ tự và trạng thái. |
| `E07.13` | Tạo bài viết | Tạo draft với tiêu đề, slug, nội dung. |
| `E07.14` | Chỉnh sửa bài viết | Lưu phiên bản, không sửa bản công khai trước publish. |
| `E07.15` | Lưu bài viết nháp | Lưu tự động/thủ công, ghi người sửa. |
| `E07.16` | Xem trước nội dung | Preview có token ngắn hạn hoặc quyền editor. |
| `E07.17` | Xuất bản bài viết | Validate trường, quyền và cập nhật cache. |
| `E07.18` | Lên lịch xuất bản | Tạo job theo thời điểm, retry chống trùng. |
| `E07.19` | Ẩn bài viết | Gỡ công khai, xử lý URL phù hợp. |
| `E07.20` | Quản lý thông tin sự kiện | Thời gian, mô tả, địa điểm, trạng thái. |
| `E07.21` | Quản lý popup thông báo | Nội dung, lịch, tần suất và nút đóng. |
| `E07.22` | Quản lý thông tin liên hệ | Số điện thoại, email, kênh liên hệ. |
| `E07.23` | Quản lý địa chỉ và bản đồ | Địa chỉ cơ sở và liên kết bản đồ chính xác. |
| `E07.24` | Quản lý giờ mở cửa | Giờ tuần, ca qua ngày và ngoại lệ. |
| `E07.25` | Quản lý lịch nghỉ lễ | Cấu hình ngày nghỉ và thông báo đặt món. |
| `E07.26` | Quản lý mạng xã hội | Lưu URL đã xác thực định dạng. |
| `E07.27` | Quản lý câu hỏi thường gặp | Tạo câu hỏi, trả lời, thứ tự, xuất bản. |
| `E07.28` | Quản lý điều khoản và chính sách | Phiên bản, hiệu lực, lịch sử truy cập. |
| `E07.29` | Quản lý biểu mẫu liên hệ | Cấu hình trường, nơi nhận và chống spam. |
| `E07.30` | Quản lý lịch sử chỉnh sửa nội dung | Tra phiên bản, so sánh và khôi phục có quyền. |

<a id="e08"></a>

#### E08. Quản lý SEO và phân tích website

**Ưu tiên:** P1 · **Vai trò:** Content editor, marketing · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** E07, A01-A09

**Quy tắc nghiệp vụ:** Trang nội bộ/QR riêng tư không lập chỉ mục; analytics không gửi dữ liệu cá nhân hoặc tracking tùy chọn khi chưa đồng ý.

**Nghiệm thu module:** Sitemap chỉ có URL công khai; canonical đúng; từ chối analytics không ghi sự kiện phân tích tùy chọn.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `E08.01` | Quản lý SEO Title | Đặt tiêu đề riêng theo trang, fallback hợp lệ. |
| `E08.02` | Quản lý Meta Description | Đặt mô tả ngắn riêng theo trang. |
| `E08.03` | Quản lý đường dẫn thân thiện | Slug duy nhất, redirect khi đổi. |
| `E08.04` | Quản lý Open Graph | Ảnh, tiêu đề và mô tả chia sẻ. |
| `E08.05` | Quản lý Sitemap | Sinh danh sách URL canonical công khai. |
| `E08.06` | Quản lý robots.txt | Cấu hình chỉ dẫn crawl, không coi là bảo mật. |
| `E08.07` | Quản lý chuyển hướng URL | Tạo redirect 301/302, chặn vòng lặp. |
| `E08.08` | Quản lý văn bản thay thế hình ảnh | Ghi alt phù hợp, ảnh trang trí alt rỗng. |
| `E08.09` | Quản lý dữ liệu có cấu trúc | Sinh schema phù hợp dữ liệu thật của quán. |
| `E08.10` | Tích hợp Google Analytics | Bật theo consent và cấu hình đo lường. |
| `E08.11` | Tích hợp Google Search Console | Xác minh quyền tên miền, theo dõi index. |
| `E08.12` | Theo dõi lượt truy cập | Tổng hợp phiên/lượt xem theo kỳ. |
| `E08.13` | Theo dõi nguồn truy cập | Nhóm nguồn referral, UTM và organic. |
| `E08.14` | Theo dõi lượt xem menu | Đo sự kiện xem menu công khai. |
| `E08.15` | Theo dõi tỷ lệ đặt món | Đo đơn hợp lệ trên phiên đủ điều kiện, ghi mẫu số. |
| `E08.16` | Theo dõi sản phẩm được quan tâm | Đếm lượt xem/chọn món, tách khỏi số bán. |
| `E08.17` | Theo dõi tỷ lệ bỏ giỏ hàng | Đo giỏ có món nhưng không đặt theo cửa sổ đã chọn. |
| `E08.18` | Quản lý sự đồng ý sử dụng cookie phân tích | Cho chọn, đổi và thu hồi consent; lưu phiên bản. |


<a id="f-modules"></a>

### PHÂN HỆ F — QUẢN TRỊ HỆ THỐNG

<a id="f01"></a>

#### F01. Xác thực và quản lý tài khoản

**Ưu tiên:** P0 · **Vai trò:** Tất cả người dùng, quản trị · **Số hạng mục:** 12  
**Phụ thuộc/liên kết:** F02, D05, A08

**Quy tắc nghiệp vụ:** Staff và customer tách phạm vi; mật khẩu băm an toàn; session/token có hạn và thu hồi; MFA bắt buộc cho owner trước go-live.

**Nghiệm thu module:** Sai mật khẩu nhiều lần bị giới hạn; khóa tài khoản thu hồi phiên; nhân viên không truy cập API admin trái quyền.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F01.01` | Đăng nhập hệ thống | Xác minh định danh/mật khẩu và MFA nếu yêu cầu, cấp phiên. |
| `F01.02` | Đăng xuất hệ thống | Thu hồi phiên/token hiện tại và xóa cookie phù hợp. |
| `F01.03` | Đổi mật khẩu | Xác thực lại, kiểm tra độ mạnh, thu hồi phiên khác nếu cần. |
| `F01.04` | Khôi phục mật khẩu | Token một lần, hết hạn, phản hồi không lộ tài khoản. |
| `F01.05` | Xác thực hai lớp | Đăng ký TOTP hoặc phương thức được duyệt, mã khôi phục bảo vệ. |
| `F01.06` | Quản lý phiên đăng nhập | Liệt kê phiên, thời hạn, trạng thái và thu hồi. |
| `F01.07` | Quản lý thiết bị đăng nhập | Hiện tên thiết bị và thời gian hoạt động gần nhất. |
| `F01.08` | Đăng xuất từ xa | Thu hồi phiên được chọn ngay trên server. |
| `F01.09` | Khóa tài khoản khi có dấu hiệu bất thường | Áp dụng khóa có thời hạn hoặc review, chống lạm dụng khóa. |
| `F01.10` | Theo dõi lịch sử đăng nhập | Ghi thành công/thất bại, timestamp, thiết bị và thông tin tối thiểu. |
| `F01.11` | Cập nhật hồ sơ tài khoản | Sửa tên/ảnh/liên hệ hợp lệ, xác minh lại khi cần. |
| `F01.12` | Giới hạn số lần đăng nhập thất bại | Rate limit theo tài khoản và nguồn, backoff phù hợp. |

<a id="f02"></a>

#### F02. Quản lý vai trò và phân quyền

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản trị được ủy quyền · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** F01, D05, F08

**Quy tắc nghiệp vụ:** RBAC kết hợp scope cơ sở và ownership; deny mặc định; kiểm tra ở mọi API; không cho tự nâng quyền hoặc xóa owner cuối cùng.

**Nghiệm thu module:** Thử truy cập trực tiếp API với vai trò phục vụ; từ chối 403; thay quyền có hiệu lực và audit.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F02.01` | Tạo vai trò | Tạo tên, mã và danh sách quyền hợp lệ. |
| `F02.02` | Chỉnh sửa vai trò | Thay quyền theo quyền người cấp, ghi trước/sau. |
| `F02.03` | Ngừng sử dụng vai trò | Xử lý tài khoản còn gán, không xóa lịch sử. |
| `F02.04` | Sao chép nhóm quyền | Tạo vai trò mới từ nhóm mẫu, kiểm tra quyền cấp. |
| `F02.05` | Gán nhiều vai trò cho một tài khoản | Hợp nhất quyền theo scope, không vượt quyền người cấp. |
| `F02.06` | Phân quyền xem dữ liệu | Kiểm tra read theo resource và phạm vi. |
| `F02.07` | Phân quyền tạo dữ liệu | Kiểm tra create theo loại và cơ sở. |
| `F02.08` | Phân quyền chỉnh sửa dữ liệu | Kiểm tra update và trạng thái nghiệp vụ. |
| `F02.09` | Phân quyền xóa dữ liệu được phép | Chỉ xóa bản ghi chưa tham chiếu, audit. |
| `F02.10` | Phân quyền phê duyệt | Tách quyền tạo và duyệt giao dịch nhạy cảm. |
| `F02.11` | Phân quyền xuất báo cáo | Kiểm tra cả quyền export lẫn quyền xem trường dữ liệu. |
| `F02.12` | Phân quyền theo chi nhánh | Lọc mọi truy vấn và hành động theo scope. |
| `F02.13` | Phân quyền xem doanh thu | Cho xem doanh thu toàn quán hoặc ca mình. |
| `F02.14` | Phân quyền xem lợi nhuận | Giới hạn giá vốn, chi phí và số liệu lợi nhuận. |
| `F02.15` | Phân quyền giảm giá | Thiết lập ngưỡng theo vai trò và yêu cầu duyệt. |
| `F02.16` | Phân quyền hủy đơn | Kiểm tra trạng thái, lý do và hạn mức. |
| `F02.17` | Phân quyền hoàn tiền | Kiểm tra số tiền, phương thức và phê duyệt. |
| `F02.18` | Phân quyền điều chỉnh kho | Giới hạn tạo/duyệt/post movement. |
| `F02.19` | Phân quyền xem công thức pha chế | Tách hướng dẫn, định lượng và giá vốn. |
| `F02.20` | Phân quyền quản lý thông tin khách hàng | Tách xem, sửa, xuất, hợp nhất và xử lý yêu cầu riêng tư. |

<a id="f03"></a>

#### F03. Quản lý thông báo

**Ưu tiên:** P0 · **Vai trò:** Nhân viên, quản lý, khách theo quyền · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** B03, C01, C04, D06, D10

**Quy tắc nghiệp vụ:** Sự kiện có ID duy nhất, người nhận theo vai trò/scope; lưu in-app, retry kênh ngoài; không gửi dữ liệu nhạy cảm qua kênh không an toàn.

**Nghiệm thu module:** Đơn mới hiển thị một thông báo; reconnect tải bù; người ở cơ sở khác không nhận thông báo riêng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F03.01` | Thông báo đơn hàng mới | Gửi POS/KDS theo trạng thái chờ xác nhận hoặc đã xác nhận. |
| `F03.02` | Thông báo khách gọi nhân viên | Gửi phục vụ theo bàn, gộp yêu cầu lặp. |
| `F03.03` | Thông báo khách yêu cầu thanh toán | Gửi thu ngân mã bàn/đơn và số dư theo quyền. |
| `F03.04` | Thông báo món đã pha xong | Gửi phục vụ đúng bàn hoặc mã nhận món. |
| `F03.05` | Thông báo món bị hủy | Gửi KDS, phục vụ, quản lý liên quan. |
| `F03.06` | Thông báo thanh toán thành công | Gửi xác nhận sau khi payment đã verified. |
| `F03.07` | Thông báo giao dịch bất thường | Gửi quản lý khi có lệch tiền, callback hoặc refund đáng kiểm tra. |
| `F03.08` | Thông báo nguyên liệu sắp hết | Gửi kho khi available xuống ngưỡng. |
| `F03.09` | Thông báo nguyên liệu hết hạn | Gửi kho danh sách lô cần xử lý. |
| `F03.10` | Thông báo đặt bàn mới | Gửi người phụ trách booking. |
| `F03.11` | Thông báo thay đổi lịch làm việc | Gửi nhân viên bị ảnh hưởng. |
| `F03.12` | Thông báo công nợ đến hạn | Gửi kế toán/chủ theo lịch. |
| `F03.13` | Thông báo chênh lệch chốt ca | Gửi quản lý kèm liên kết báo cáo. |
| `F03.14` | Thông báo yêu cầu phê duyệt | Gửi người có quyền duyệt đúng scope. |
| `F03.15` | Thông báo lỗi hệ thống | Gửi kỹ thuật mức độ, mã sự cố, không lộ secret. |
| `F03.16` | Quản lý thông báo đã đọc | Đánh dấu từng mục hoặc tất cả của chính mình. |
| `F03.17` | Thiết lập loại thông báo theo vai trò | Cấu hình người nhận theo sự kiện và vai trò. |
| `F03.18` | Thiết lập kênh nhận thông báo | Chọn in-app/email/SMS/push theo hỗ trợ và đồng ý. |

<a id="f04"></a>

#### F04. Nhật ký hoạt động – Audit Log

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản lý và kỹ thuật được cấp quyền · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** F01, F02, mọi module ghi dữ liệu

**Quy tắc nghiệp vụ:** Append-only; lưu actor, action, resource, timestamp, scope, request ID, lý do và before/after đã che; không lưu mật khẩu/token/OTP.

**Nghiệm thu module:** Thay giá, hoàn tiền, sửa quyền đều có log; người thường không sửa/xóa log; trường bí mật bị che.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F04.01` | Ghi nhận lịch sử đăng nhập | Lưu kết quả xác thực và metadata tối thiểu. |
| `F04.02` | Ghi nhận thao tác tạo dữ liệu | Ghi resource mới, actor và request ID. |
| `F04.03` | Ghi nhận thao tác chỉnh sửa dữ liệu | Ghi các trường thay đổi, giá trị cũ/mới đã che. |
| `F04.04` | Ghi nhận thao tác xóa dữ liệu | Ghi mã tài nguyên, kiểu xóa và lý do. |
| `F04.05` | Ghi nhận thay đổi giá bán | Lưu giá, phiên bản, ngày hiệu lực, người duyệt. |
| `F04.06` | Ghi nhận thay đổi công thức | Lưu phiên bản, nguyên liệu thay đổi và quyền hạn. |
| `F04.07` | Ghi nhận thao tác giảm giá | Lưu giá trị, rule, lý do và người phê duyệt. |
| `F04.08` | Ghi nhận thao tác hủy món | Lưu item, trạng thái pha và lý do. |
| `F04.09` | Ghi nhận thao tác hủy đơn | Lưu đơn, trạng thái, hậu quả tài chính. |
| `F04.10` | Ghi nhận thao tác hoàn tiền | Lưu refund, số tiền, phương thức và người duyệt. |
| `F04.11` | Ghi nhận điều chỉnh tồn kho | Lưu movement, lượng, lý do và người post. |
| `F04.12` | Ghi nhận thay đổi phân quyền | Lưu role/scope trước/sau, người cấp quyền. |
| `F04.13` | Ghi nhận thay đổi thông tin tài chính | Lưu chứng từ, thay đổi và lý do. |
| `F04.14` | Lưu dữ liệu trước và sau thay đổi | Chỉ lưu trường cần thiết, mask thông tin bí mật. |
| `F04.15` | Tra cứu lịch sử theo nhân viên | Lọc actor và hành động trong scope được phép. |
| `F04.16` | Tra cứu lịch sử theo thời gian | Lọc thời gian, resource, mức độ và phân trang. |
| `F04.17` | Xuất nhật ký hoạt động | Xuất theo quyền, redaction và audit hành động xuất. |
| `F04.18` | Phát hiện các thao tác có dấu hiệu bất thường | Rule như hủy nhiều, giảm vượt ngưỡng, thay quyền liên tục. |

<a id="f05"></a>

#### F05. Cấu hình hệ thống

**Ưu tiên:** P0 · **Vai trò:** Chủ, quản trị được cấp quyền · **Số hạng mục:** 27  
**Phụ thuộc/liên kết:** E07, B04, B05, C04, F08

**Quy tắc nghiệp vụ:** Cấu hình có kiểu, phạm vi, mặc định, ngày hiệu lực; thay đổi tài chính không hồi tố; secret lưu riêng; cấu hình module chưa bật không xuất hiện.

**Nghiệm thu module:** Đổi giờ mở cửa và thông tin quán đồng bộ website/POS; đổi quy tắc giá không sửa đơn cũ.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F05.01` | Cấu hình tên quán | Tên hiển thị, tên ngắn và thương hiệu. |
| `F05.02` | Cấu hình thông tin doanh nghiệp hoặc hộ kinh doanh | Tên pháp lý, mã số thuế và trường chứng từ phù hợp. |
| `F05.03` | Cấu hình logo | Dùng tài sản media chung và biến thể in. |
| `F05.04` | Cấu hình địa chỉ | Thông tin địa chỉ từng cơ sở. |
| `F05.05` | Cấu hình số điện thoại | Thông tin liên hệ công khai và hỗ trợ. |
| `F05.06` | Cấu hình tiền tệ | Mặc định VND; không đổi khi có giao dịch nếu chưa migration. |
| `F05.07` | Cấu hình múi giờ | Mặc định Asia/Ho_Chi_Minh, áp dụng báo cáo và giờ mở. |
| `F05.08` | Cấu hình ngôn ngữ | Mặc định tiếng Việt, tài nguyên dịch nếu mở rộng. |
| `F05.09` | Cấu hình giờ hoạt động | Giờ tuần, ngày nghỉ, thời điểm ngừng nhận đơn. |
| `F05.10` | Cấu hình quy tắc làm tròn tiền | Thống nhất cách làm tròn và phân bổ chênh lệch. |
| `F05.11` | Cấu hình thuế và phụ phí | Quy tắc có hiệu lực sau xác minh nghĩa vụ thực tế. |
| `F05.12` | Cấu hình phương thức thanh toán | Bật/tắt theo kênh, cơ sở và thiết bị. |
| `F05.13` | Cấu hình tài khoản ngân hàng nhận tiền | Chủ xác thực lại khi đổi, audit và kiểm tra QR. |
| `F05.14` | Cấu hình mã đơn hàng | Prefix/counter theo cơ sở, bảo đảm duy nhất. |
| `F05.15` | Cấu hình mã hóa đơn | Mã nội bộ và cấu hình provider pháp lý tách riêng. |
| `F05.16` | Cấu hình máy in | Gán máy, kết nối, trạm và loại phiếu. |
| `F05.17` | Cấu hình khổ giấy in | 58/80 mm hoặc cấu hình phù hợp thiết bị thật. |
| `F05.18` | Cấu hình mẫu phiếu tính tiền | Thiết lập mẫu, xem trước và version. |
| `F05.19` | Cấu hình quy trình pha chế | Quầy, SLA, thứ tự và cơ chế xác nhận. |
| `F05.20` | Cấu hình quy trình trừ kho | Chọn chính sách nhất quán; mặc định reserve khi xác nhận, consume khi pha. |
| `F05.21` | Cấu hình quy trình phê duyệt | Hạn mức, vai trò duyệt và yêu cầu lý do. |
| `F05.22` | Cấu hình quy tắc hủy đơn | Theo trạng thái, quyền và lý do. |
| `F05.23` | Cấu hình quy tắc hoàn tiền | Hạn mức, phương thức, duyệt và chứng từ. |
| `F05.24` | Cấu hình chính sách thành viên | Tỷ lệ điểm, điều kiện, hạn và version. |
| `F05.25` | Cấu hình phạm vi đặt món QR | Phiên bàn, token, thời hạn, rate limit và yêu cầu xác nhận. |
| `F05.26` | Cấu hình chế độ bảo trì website | Hiện thông báo và tạm nhận đơn; không khóa POS ngoài chủ ý. |
| `F05.27` | Cấu hình giờ chốt ngày kinh doanh | Mặc định 00:00; đổi giờ chỉ áp dụng từ ngày sau, không đổi báo cáo cũ. |

<a id="f06"></a>

#### F06. Tích hợp thiết bị và dịch vụ bên ngoài

**Ưu tiên:** P0–P2 · **Vai trò:** Chủ, kỹ thuật, thu ngân giới hạn · **Số hạng mục:** 24  
**Phụ thuộc/liên kết:** B04, B05, E05, F07

**Quy tắc nghiệp vụ:** Chỉ tích hợp nhà cung cấp có API/thiết bị tương thích; secret server-side; adapter, timeout, retry, idempotency và log; test sandbox trước production.

**Nghiệm thu module:** Mô phỏng máy in offline, callback trùng/sai chữ ký, provider timeout; vận hành dự phòng không tạo trùng đơn/tiền.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F06.01` | Kết nối máy in hóa đơn | Chọn driver/agent hoặc giao thức phù hợp, test print. |
| `F06.02` | Kết nối máy in phiếu pha chế | Gán quầy, ticket template, fallback khi lỗi. |
| `F06.03` | Kết nối két đựng tiền | Mở qua thiết bị được hỗ trợ, giới hạn quyền và audit mở thủ công. |
| `F06.04` | Kết nối máy quét mã vạch | Nhận SKU từ scanner tương thích, xử lý mã không tìm thấy. |
| `F06.05` | Kết nối máy quét QR | Đọc mã bàn/thành viên/thanh toán đúng loại và kiểm tra server. |
| `F06.06` | Kết nối máy POS cảm ứng | Tối ưu touch, thiết bị được đăng ký và phiên riêng. |
| `F06.07` | Kết nối màn hình pha chế | Mở KDS theo quầy, reconnect và cảnh báo. |
| `F06.08` | Kết nối màn hình khách hàng | Hiển thị giỏ/tổng tiền công khai, không lộ dữ liệu nội bộ. |
| `F06.09` | Kết nối màn hình số gọi món | Hiện mã pickup đã sẵn sàng, không hiện thông tin cá nhân. |
| `F06.10` | Kết nối màn hình menu điện tử | Đồng bộ menu, giá và trạng thái công khai. |
| `F06.11` | Tích hợp VietQR | Sinh QR theo chuẩn/dịch vụ hỗ trợ; QR không là bằng chứng đã nhận tiền. |
| `F06.12` | Tích hợp cổng thanh toán | Tạo intent, xác thực webhook, xử lý thất bại và refund. |
| `F06.13` | Tích hợp dịch vụ đối soát ngân hàng | Nhận giao dịch được phép, matching theo số tiền/mã, review ngoại lệ. |
| `F06.14` | Tích hợp hóa đơn điện tử | Adapter phát hành, điều chỉnh/tra cứu theo provider và nghĩa vụ thực tế. |
| `F06.15` | Tích hợp phần mềm kế toán | Export/API theo mapping, chống trùng chứng từ. |
| `F06.16` | Tích hợp dịch vụ email | Gửi giao dịch, xác minh và marketing theo consent. |
| `F06.17` | Tích hợp dịch vụ SMS | Gửi OTP/thông báo theo hạn mức và mục đích. |
| `F06.18` | Tích hợp Zalo OA | Dùng API, quyền và mẫu tin hợp lệ. |
| `F06.19` | Tích hợp nền tảng giao đồ ăn có hỗ trợ API | Nhận đơn, mapping SKU, trạng thái và đối soát nếu được cấp quyền. |
| `F06.20` | Tích hợp dịch vụ lưu trữ hình ảnh | Upload qua URL ký, phân biệt public/private, kiểm tra file. |
| `F06.21` | Quản lý API Key và thông tin kết nối | Mã hóa/lưu secret manager, mask và xoay vòng. |
| `F06.22` | Theo dõi trạng thái các kết nối | Hiện health, lần thành công, lỗi gần nhất. |
| `F06.23` | Kiểm tra kết nối thiết bị | Test máy in, KDS, scanner hoặc provider theo quyền. |
| `F06.24` | Quản lý nhật ký lỗi tích hợp | Lưu correlation ID, mã lỗi, retry; không ghi secret. |

<a id="f07"></a>

#### F07. Bảo mật và sao lưu dữ liệu

**Ưu tiên:** P0 · **Vai trò:** Chủ, kỹ thuật, quản trị · **Số hạng mục:** 21  
**Phụ thuộc/liên kết:** F01, F02, F04, toàn hệ thống

**Quy tắc nghiệp vụ:** HTTPS, least privilege, parameterized queries, secret quản lý riêng, backup mã hóa ngoài máy chủ; kiểm thử phục hồi; quy trình riêng tư và retention xác nhận trước go-live.

**Nghiệm thu module:** Thử truy cập chéo scope, XSS, file độc hại, restore môi trường test và đối chiếu số đơn/tồn/tiền.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F07.01` | Băm mật khẩu an toàn | Dùng Argon2id hoặc bcrypt phù hợp, salt và tham số được kiểm tra. |
| `F07.02` | Mã hóa kết nối | HTTPS/TLS, cookie Secure/HttpOnly/SameSite phù hợp. |
| `F07.03` | Kiểm soát quyền truy cập API | Xác thực, kiểm tra quyền, cơ sở và ownership trên server. |
| `F07.04` | Chống tấn công SQL Injection | ORM/parameterized query, kiểm tra input; không nối SQL thô. |
| `F07.05` | Chống tấn công XSS | Escape output, sanitize nội dung CMS, CSP phù hợp. |
| `F07.06` | Chống tấn công CSRF khi áp dụng | Token hoặc origin check cho phiên cookie và request thay đổi. |
| `F07.07` | Giới hạn tần suất truy cập | Rate limit auth, OTP, QR, contact và API nhạy cảm. |
| `F07.08` | Kiểm tra an toàn tệp tải lên | Giới hạn loại/kích thước, magic bytes, scan nếu cần, lưu an toàn. |
| `F07.09` | Bảo vệ thông tin khách hàng | Giảm thu thập, phân quyền, mask và retention. |
| `F07.10` | Bảo vệ thông tin tài chính | Scope, MFA thao tác nhạy cảm, audit, backup mã hóa. |
| `F07.11` | Bảo vệ thông tin xác thực dịch vụ | Secret ngoài source/log, rotate và revoke. |
| `F07.12` | Sao lưu cơ sở dữ liệu tự động | Lịch tối thiểu hằng ngày và theo mục tiêu mất dữ liệu; kiểm tra kết quả. |
| `F07.13` | Sao lưu dữ liệu thủ công | Tạo snapshot có quyền, log và thời hạn. |
| `F07.14` | Sao lưu hình ảnh và tệp | Backup media public/private và metadata tham chiếu. |
| `F07.15` | Lưu bản sao ngoài máy chủ chính | Lưu bản mã hóa ở vùng lưu trữ độc lập, hạn chế quyền. |
| `F07.16` | Quản lý lịch sử bản sao lưu | Hiện thời điểm, kích thước, checksum và retention. |
| `F07.17` | Khôi phục dữ liệu | Restore có phê duyệt, ưu tiên môi trường cô lập trước production. |
| `F07.18` | Kiểm tra định kỳ khả năng khôi phục | Diễn tập restore, đo RPO/RTO, đối chiếu dữ liệu. |
| `F07.19` | Cảnh báo sao lưu thất bại | Thông báo kỹ thuật/chủ, retry và escalation. |
| `F07.20` | Quản lý thời hạn lưu trữ dữ liệu | Phân loại log, PII, chứng từ; không xóa trái nghĩa vụ. |
| `F07.21` | Xử lý yêu cầu truy xuất, chỉnh sửa và xóa dữ liệu cá nhân | Xác minh danh tính, xử lý theo quyền và nghĩa vụ lưu chứng từ. |

<a id="f08"></a>

#### F08. Quản lý nhiều chi nhánh

**Ưu tiên:** P2 · **Vai trò:** Chủ, quản lý chi nhánh · **Số hạng mục:** 18  
**Phụ thuộc/liên kết:** F02, D02, C04, D13

**Quy tắc nghiệp vụ:** Một tổ chức có nhiều cơ sở; dữ liệu nghiệp vụ gắn branch; chuyển kho/tài sản hai vế; quyền tổng hợp riêng. V1 tạo sẵn một branch mặc định.

**Nghiệm thu module:** Hai chi nhánh không đọc chéo nếu không được cấp; giá riêng đúng; chuyển kho bảo toàn số lượng.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F08.01` | Thêm chi nhánh | Tạo mã, tên, địa chỉ, múi giờ và trạng thái. |
| `F08.02` | Chỉnh sửa chi nhánh | Sửa thuộc tính, giữ mã/tham chiếu lịch sử. |
| `F08.03` | Ngừng hoạt động chi nhánh | Chặn đơn mới, xử lý tồn, ca và đơn mở trước đóng. |
| `F08.04` | Quản lý thông tin liên hệ từng cơ sở | Điện thoại, địa chỉ, kênh hỗ trợ. |
| `F08.05` | Quản lý giờ hoạt động từng cơ sở | Giờ bán, ngày nghỉ, ngoại lệ. |
| `F08.06` | Phân bổ nhân viên | Gán cơ sở và thời hạn quyền. |
| `F08.07` | Quản lý menu riêng | Bật/tắt món theo cơ sở, dùng catalog chung. |
| `F08.08` | Quản lý giá bán riêng | Override giá theo cơ sở/kênh, fallback chung. |
| `F08.09` | Quản lý kho riêng | Tồn, lô và movement độc lập từng cơ sở. |
| `F08.10` | Quản lý doanh thu riêng | Tổng doanh thu theo branch nguồn. |
| `F08.11` | Quản lý chi phí riêng | Gắn chi phí trực tiếp hoặc phân bổ theo rule. |
| `F08.12` | Quản lý lợi nhuận riêng | Tính P&L quản trị theo cơ sở. |
| `F08.13` | Điều chuyển nguyên liệu | Xuất, đang chuyển, nhận, xử lý lệch và giá trị. |
| `F08.14` | Điều chuyển tài sản | Cập nhật nơi quản lý, biên bản và lịch sử. |
| `F08.15` | Điều chuyển nhân viên | Thay phạm vi ca/quyền, giữ lịch sử. |
| `F08.16` | Quản lý chương trình thành viên chung | Chính sách điểm dùng chung, phân bổ ưu đãi theo nơi bán. |
| `F08.17` | So sánh hiệu suất các chi nhánh | So KPI cùng kỳ, định nghĩa và quy mô. |
| `F08.18` | Báo cáo tổng hợp toàn hệ thống | Cộng cơ sở, loại chuyển nội bộ, theo quyền owner. |

<a id="f09"></a>

#### F09. Quản lý hoạt động kỹ thuật

**Ưu tiên:** P0 · **Vai trò:** Kỹ thuật, chủ theo phạm vi · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** Toàn hệ thống

**Quy tắc nghiệp vụ:** Database là nguồn sự thật; realtime chỉ báo thay đổi; outbox/retry có idempotency; offline V1 giới hạn nháp và quy trình dự phòng, không tự xác nhận chuyển khoản/giữ kho khi mất mạng.

**Nghiệm thu module:** Ngắt mạng khi gửi order, phục hồi và retry; không trùng đơn, thanh toán, movement; cảnh báo sự cố; kiểm tra phục hồi.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F09.01` | Giám sát trạng thái máy chủ | Theo dõi uptime, CPU, RAM, health và cảnh báo. |
| `F09.02` | Giám sát trạng thái cơ sở dữ liệu | Theo dõi kết nối, dung lượng, query chậm và lỗi. |
| `F09.03` | Theo dõi hiệu năng API | Đo latency p95, lỗi và throughput theo endpoint. |
| `F09.04` | Quản lý nhật ký lỗi | Log cấu trúc, correlation ID, mức độ, che PII/secret. |
| `F09.05` | Cảnh báo máy chủ ngừng hoạt động | Health check độc lập và kênh thông báo. |
| `F09.06` | Cảnh báo dung lượng lưu trữ | Ngưỡng theo DB, media và backup. |
| `F09.07` | Đồng bộ dữ liệu thời gian thực | WebSocket/SSE theo scope, nhận event rồi refetch khi cần. |
| `F09.08` | Tự động kết nối lại khi mất mạng | Backoff, tải bù trạng thái, báo rõ đang offline. |
| `F09.09` | Lưu đơn hàng tạm thời khi mất Internet | Lưu nháp local có client ID; không coi là đơn xác nhận. |
| `F09.10` | Đồng bộ đơn hàng khi có mạng trở lại | Gửi lại nháp có idempotency, kiểm tra giá/tồn và yêu cầu duyệt lệch. |
| `F09.11` | Phát hiện xung đột dữ liệu | Dùng version/optimistic locking, hiển thị dữ liệu mới để xử lý. |
| `F09.12` | Ngăn tạo đơn hàng trùng lặp | Unique key theo nguồn/client request, trả kết quả cũ khi retry. |
| `F09.13` | Ngăn ghi nhận thanh toán trùng | Unique provider ID, khóa và kiểm tra số dư trong transaction. |
| `F09.14` | Ngăn trừ kho trùng | Unique movement source theo item/đợt/sự kiện. |
| `F09.15` | Khôi phục phiên bán hàng sau sự cố | Tải ca, bàn, đơn và giao dịch đang chờ từ server. |
| `F09.16` | Thử lại tác vụ gửi thông báo, in phiếu bị lỗi | Queue retry có backoff, giới hạn, dead-letter và thao tác lại có audit. |
| `F09.17` | Quản lý phiên bản ứng dụng | Ghi build, migration tương thích và release notes. |
| `F09.18` | Quản lý chế độ bảo trì | Thông báo, khóa chức năng cần thiết, giữ đường dẫn hỗ trợ. |
| `F09.19` | Kiểm tra sức khỏe hệ thống | Endpoint liveness/readiness và kiểm tra phụ thuộc. |
| `F09.20` | Quản lý quy trình cập nhật phần mềm | Staging, test, backup, deploy và rollback có kế hoạch. |

<a id="f10"></a>

#### F10. AI và tự động hóa thông minh

**Ưu tiên:** P2 · **Vai trò:** Chủ, quản lý, marketing · **Số hạng mục:** 20  
**Phụ thuộc/liên kết:** D13, C04, D06, E01, F07

**Quy tắc nghiệp vụ:** Chỉ bật khi dữ liệu đủ và đã kiểm tra; gợi ý không tự thay giá, đặt mua, đổi ca hoặc gửi marketing; giới hạn quyền dữ liệu, ẩn PII, giải thích và ghi nguồn.

**Nghiệm thu module:** Dữ liệu thiếu trả không đủ dữ liệu; gợi ý có kỳ/cơ sở/độ tin cậy; không thực hiện hành động nhạy cảm khi chưa duyệt.

| Mã | Chức năng | Mô tả chi tiết / hành vi yêu cầu |
|---|---|---|
| `F10.01` | AI dự báo doanh thu | Dự báo theo lịch sử và yếu tố đã biết, hiển thị khoảng bất định. |
| `F10.02` | AI dự báo lượng khách | Dùng số khách thực ghi, không suy từ đơn nếu thiếu cơ sở. |
| `F10.03` | AI dự báo khung giờ cao điểm | Dự báo tải theo giờ và ngày, so với thực tế. |
| `F10.04` | AI dự báo nhu cầu nguyên liệu | Dự báo món nhân BOM, xét tồn và lead time. |
| `F10.05` | AI đề xuất nhập hàng | Gợi ý lượng mua, lý do và hạn chế; người dùng duyệt. |
| `F10.06` | AI đề xuất số lượng nhân viên theo ca | Gợi ý dựa trên tải, giờ làm và ràng buộc ca. |
| `F10.07` | AI phân tích sản phẩm bán chạy | Tóm tắt xu hướng lượng bán/doanh thu có nguồn. |
| `F10.08` | AI phát hiện sản phẩm kém hiệu quả | Đánh dấu bán chậm hoặc biên thấp, xét mùa và thời gian bán. |
| `F10.09` | AI đề xuất combo | Gợi ý từ các món thường mua cùng, kiểm tra biên và khả dụng. |
| `F10.10` | AI hỗ trợ phân tích giá bán | Mô phỏng giá/biên theo giả định, không tự cập nhật. |
| `F10.11` | AI phát hiện thất thoát nguyên liệu bất thường | So tiêu hao lý thuyết/thực tế, cảnh báo để kiểm tra. |
| `F10.12` | AI phát hiện giao dịch bất thường | Gợi ý ngoại lệ hủy/hoàn/giảm; không tự kết luận gian lận. |
| `F10.13` | AI phân tích phản hồi khách hàng | Nhóm chủ đề, cảm xúc và trích dẫn đã ẩn danh. |
| `F10.14` | AI đề xuất chương trình khuyến mãi | Gợi ý nhóm, ưu đãi và ngân sách dự kiến. |
| `F10.15` | AI hỗ trợ sáng tạo nội dung Marketing | Soạn nháp theo brand, yêu cầu duyệt trước xuất bản. |
| `F10.16` | Chatbot tư vấn khách hàng trên website | Trả lời từ menu, giờ, chính sách đã xuất bản; chuyển người hỗ trợ khi không biết. |
| `F10.17` | Trợ lý AI dành cho chủ quán | Tóm tắt KPI theo quyền, nêu nguồn và thời điểm dữ liệu. |
| `F10.18` | Tra cứu dữ liệu kinh doanh bằng ngôn ngữ tự nhiên | Chỉ truy vấn read-only qua API cho phép, chống lộ scope. |
| `F10.19` | Tự động tổng hợp báo cáo kinh doanh | Tạo bản tóm tắt định kỳ có số liệu đối chiếu và cảnh báo thiếu dữ liệu. |
| `F10.20` | AI đề xuất phương án tối ưu chi phí | Gợi ý theo giá vốn, hao hụt và chi phí; nêu giả định, không tự thực thi. |


## 6. Quy trình tích hợp bắt buộc

### 6.1. Khách tại bàn / QR (A05 → B02 → B03 → C01 → C04 → B04 → D08)

```mermaid
flowchart TD
    A[Khách vào quán] --> B[Mở phiên bàn]
    B --> C[Nhân viên order hoặc khách quét QR]
    C --> D[Kiểm tra quyền phiên, giá, tùy chọn và tồn]
    D --> E{Hợp lệ?}
    E -->|Không| F[Trả lý do và cho chỉnh]
    E -->|Có| G[Xác nhận order và giữ nguyên liệu]
    G --> H[Ticket KDS]
    H --> I[Bắt đầu pha: consume một lần]
    I --> J[Ready và phục vụ]
    J --> K[Thanh toán và đối soát]
    K --> L{Món kết thúc và dư nợ hợp lệ?}
    L -->|Không| M[Giữ đơn mở hoặc xử lý ngoại lệ]
    M --> K
    L -->|Có| N[Đóng đơn, cập nhật doanh thu và báo cáo]
    N --> O[Đóng phiên bàn nếu hết đơn mở]
```

Thanh toán có thể xảy ra trước pha chế hoặc nhiều lần; sơ đồ chỉ là luồng trả sau thông thường. Doanh thu, tồn và tiền có sự kiện ghi nhận độc lập. Gọi thêm tạo batch ticket mới, không gửi lại món đã pha.

### 6.2. Hủy, hoàn tiền, đổi món

1. Nhân viên gửi yêu cầu kèm item/order, số lượng, lý do và version.
2. Backend kiểm tra quyền, trạng thái pha, thanh toán, giới hạn hoàn và liên quan voucher/điểm.
3. Chưa pha: hủy số lượng và release reserve; đã pha: không hoàn kho, ghi phân loại hao hụt. Nếu pha lại: tạo ticket mới và tiêu hao mới.
4. Tính nghĩa vụ thanh toán/credit mới; nếu cần hoàn, tạo refund pending; cập nhật tiền khi refund thành công. Điều chỉnh doanh thu, COGS, điểm và voucher theo snapshot chính sách.
5. Ghi audit và phát event; nếu provider thất bại, giữ trạng thái cần xử lý, không đánh dấu hoàn thành giả.

### 6.3. Nhập hàng, kiểm kê, chốt ca

- Mua hàng: yêu cầu → phê duyệt → đơn mua → nhận thực tế → post phiếu nhập → cập nhật tồn/giá vốn → chứng từ công nợ hoặc thanh toán → báo cáo. Đơn mua không tăng tồn.
- Kiểm kê: chọn phạm vi/thời điểm → chốt snapshot hoặc theo dõi movement trong lúc đếm → nhập thực tế → so lệch → phê duyệt → post điều chỉnh → audit.
- Chốt ca: mở ca và kiểm đếm đầu → giao dịch có nguồn → kiểm đếm cuối → tính chênh lệch → giải trình → chốt → duyệt → bàn giao. Không tự thay đổi ca đã chốt khi phát hiện lệch.

## 7. Mô hình dữ liệu logic đề xuất

Các tên dưới đây là gợi ý, chưa phải migration SQL cuối cùng. PK ổn định (UUID/ULID hoặc tương đương); mã hiển thị riêng. Các bảng nghiệp vụ có `organization_id` hoặc liên kết tổ chức, `branch_id` khi phù hợp, `created_at`, `updated_at`, `created_by`, `version` nếu có cạnh tranh ghi. Timestamp lưu UTC, hiển thị theo múi giờ cơ sở. Bản đang chạy dùng khóa số tự tăng và lưu giờ Asia/Ho_Chi_Minh; cần đổi trước khi có cơ sở ở múi giờ khác. Chứng từ post có `posted_at`, `posted_by`, source reference.

| Nhóm | Entity/bảng gợi ý | Quan hệ/ràng buộc chính |
|---|---|---|
| Tổ chức | organizations, branches, settings | 1 tổ chức N cơ sở; mã branch duy nhất |
| Auth/RBAC | users, roles, permissions, user_roles, role_permissions, sessions | Scope branch, revoke session, unique assignment |
| Nhân viên | employees, employee_branches, shifts, shift_assignments, attendance_events, attendance_adjustments, payroll_runs, payroll_items | User và employee tách; snapshot lương |
| Catalog | categories, products, product_variants, modifier_groups, modifiers, product_modifier_groups, product_prices, combos, combo_items | SKU duy nhất; giá hiệu lực theo scope |
| Bàn | areas, tables, table_sessions, table_session_tables, reservations | Unique active session per table, reservation overlap kiểm tra |
| Order | orders, order_items, order_item_options, order_batches, order_adjustments, order_status_history | FK, snapshot, version, nguồn, mã đơn unique |
| KDS | stations, kitchen_tickets, kitchen_ticket_items, preparation_events | Ticket source unique, theo item/batch |
| Payment | payments, payment_allocations, refunds, refund_allocations, provider_events, receipts, invoices, print_jobs | Unique provider ID, idempotency, amount check |
| Kho | warehouses, ingredients, ingredient_units, inventory_balances, inventory_batches, stock_reservations, stock_movements, stocktakes, stocktake_items | Sổ movement; balance projection, FEFO; source unique |
| BOM | recipes, recipe_versions, recipe_items, modifier_recipe_items | Công thức version, không vòng lặp |
| Mua hàng | suppliers, supplier_items, purchase_requests, purchase_orders, purchase_order_items, goods_receipts, goods_receipt_items, purchase_returns | Nhận từng phần, FK chứng từ |
| Tài chính | cash_registers, cash_register_sessions, accounts, cash_transactions, expenses, receivables, payables, debt_allocations, assets, asset_events | Chứng từ bất biến, chuyển hai vế, không đếm trùng |
| CRM | customers, customer_consents, customer_tags, loyalty_accounts, loyalty_ledger, membership_tiers, customer_addresses | Consent theo kênh; điểm ledger |
| Marketing | promotions, promotion_versions, vouchers, voucher_redemptions, campaigns, campaign_deliveries | Lượt dùng unique/atomic; snapshot rule |
| CMS | pages, page_versions, posts, post_versions, banners, media, navigation_items, feedback, support_tickets | Draft/published; slug duy nhất; private/public media |
| Vận hành | notifications, audit_logs, outbox_events, idempotency_records, integration_configs, job_runs | Append-only audit; event retry/dedup |

### Ràng buộc cần đưa vào schema hoặc transaction

- UNIQUE: mã sản phẩm/biến thể trong tổ chức, mã bàn theo cơ sở, mã đơn/phiếu theo quy tắc, provider transaction ID theo provider, idempotency key theo scope/action.
- FK rõ ràng; restrict xóa dữ liệu đã có giao dịch; index theo `branch_id`, status, business_date, created_at và các cột tìm kiếm.
- CHECK số lượng/số tiền hợp lệ; không để cập nhật trạng thái hoặc số dư vượt quy tắc. Kiểm tra liên bảng trong transaction khi CHECK không đủ.
- Không lưu số dư tài chính, điểm hoặc kho chỉ bằng một trường mutable không có sổ giao dịch. Có thể dùng projection/cache để đọc nhanh nhưng phải đối chiếu được.

## 8. Kiến trúc và API định hướng

**Công nghệ đang dùng (02/01/2027):** PHP 8.4, Laravel 13, Blade và JavaScript thuần, một ứng dụng chung trong thư mục `app/`. Máy quán dùng SQLite, còn `CLAUDE.md` ghi MySQL 8.4; cần chốt một loại trước khi đưa web ra internet (DEC-10). Bản này chưa có `/api/v1`, màn hình gọi thẳng địa chỉ web của từng module. Phần dưới là đề xuất ban đầu, giữ để tham khảo, không phải yêu cầu viết lại.

Đề xuất (chưa bắt buộc): TypeScript, Next.js/React, NestJS modular monolith, PostgreSQL, ORM phù hợp (ví dụ Prisma), WebSocket/SSE, lưu file S3-compatible, Docker, reverse proxy HTTPS. Redis/queue chuyên dụng bổ sung khi cần; outbox DB là lựa chọn ban đầu. Không cần microservices cho một quán.

```text
apps/
  web/        # Website công khai + QR khách hàng
  console/    # POS, Staff, KDS, Admin (có thể tách khi cần)
  api/        # API và domain modules
packages/
  contracts/  # DTO/schema, kiểu dữ liệu chia sẻ, không chứa secret
  ui/         # Component chung và design tokens
  config/     # Lint, TypeScript, build config
infra/       # Docker, backup, deployment
docs/        # SRS, ADR, API, ERD, test, runbook
```

### API lõi gợi ý (prefix `/api/v1`)

| Method + endpoint | Chức năng / điều kiện |
|---|---|
| POST `/auth/login`, `/auth/logout`, `/auth/refresh` | Xác thực, rate limit, thu hồi phiên |
| GET `/public/menu?branch=...&channel=...` | Catalog công khai, không trả giá vốn/BOM |
| POST `/qr/sessions/authorize` | Xác minh token bàn/phiên, cấp quyền giới hạn |
| GET `/tables`, POST `/tables/{id}/sessions` | Sơ đồ bàn, mở phiên đúng scope |
| POST `/table-sessions/{id}/transfer`, `/close` | Chuyển/đóng phiên, version và quyền |
| POST `/orders`, GET `/orders/{id}` | Tạo nháp/đọc đơn, kiểm tra ownership |
| POST `/orders/{id}/confirm`, `/batches` | Xác nhận/gọi thêm; giữ kho, outbox KDS |
| POST `/orders/{id}/items/{itemId}/cancel` | Hủy có lý do, version, kho/tiền liên quan |
| POST `/orders/{id}/split`, `/merge`, `/complete` | Nghiệp vụ trạng thái và bảo toàn tiền |
| GET `/kds/tickets`, POST `/kds/items/{id}/start`, `/ready`, `/serve` | Tiến độ món, consume đúng một lần |
| POST `/orders/{id}/payments`, GET `/payments/{id}` | Tạo/tra payment, idempotency |
| POST `/webhooks/payments/{provider}` | Verify signature, dedup, xử lý mismatch |
| POST `/payments/{id}/refunds` | Quyền, lý do, số tiền còn hoàn được |
| POST `/cash-sessions/open`, `/cash-sessions/{id}/close` | Ca/két, số dư và chốt ca |
| POST `/inventory/receipts`, `/inventory/adjustments`, `/stocktakes` | Chứng từ kho, phê duyệt và post |
| GET `/reports/sales`, `/reports/inventory`, `/reports/profit` | Quyền, kỳ, scope và định nghĩa KPI |
| CRUD `/admin/products`, `/admin/recipes`, `/admin/categories` | Catalog, version, quyền |
| POST `/admin/pages/{id}/publish` | Xuất bản CMS và cache invalidation |

API định hướng không phải hợp đồng hoàn chỉnh; khi làm từng module phải bổ sung OpenAPI, DTO, validation, status code, quyền và test contract. Các đường dẫn shorthand sau dấu phẩy dùng cùng prefix tài nguyên trước đó; chốt route cụ thể trong OpenAPI.

**Chuẩn lỗi:** JSON gồm `code`, `message`, `field_errors` (nếu có), `request_id`; 400 validation, 401 chưa xác thực, 403 không quyền, 404 không thấy/không nên tiết lộ, 409 xung đột version/khả dụng/trùng key khác payload, 422 nghiệp vụ không hợp lệ, 429 rate limit, 503 phụ thuộc không sẵn sàng. Không trả stack trace/secret. Idempotency replay trả kết quả giao dịch ban đầu khi cùng payload và đúng actor/scope.

## 9. Yêu cầu phi chức năng và giao diện

| Mã | Yêu cầu | Mục tiêu đề xuất/điều kiện nghiệm thu |
|---|---|---|
| NFR-01 | Hiệu năng | p95 API đọc thông thường ≤ 500 ms trong môi trường và tải đã thống nhất; đo với dữ liệu thực tế thử nghiệm |
| NFR-02 | Realtime | POS–KDS cập nhật mục tiêu ≤ 2 giây trong mạng ổn định; có fallback khi mất kết nối |
| NFR-03 | Khả năng tải | Baseline thử 10 thiết bị nội bộ + 30 phiên QR đồng thời; chốt lại theo quy mô quán, không coi là giới hạn hệ thống |
| NFR-04 | Chính xác giao dịch | Không mất/nhân đôi order đã commit, payment, movement; chạy test đồng thời và retry |
| NFR-05 | Khả dụng | Có health check, cảnh báo lỗi, runbook và phương án bán dự phòng |
| NFR-06 | Backup | RPO mục tiêu ≤ 24h với backup ngày; ưu tiên PITR/backup thường xuyên để giảm mất dữ liệu bán hàng, chốt RPO thực trước go-live |
| NFR-07 | Recovery | RTO mục tiêu ≤ 2 giờ sau sự cố có backup hợp lệ và hạ tầng sẵn sàng; đo bằng diễn tập, không bảo đảm khi chưa kiểm thử |
| NFR-08 | Bảo mật | HTTPS, MFA owner, RBAC server, secret management, kiểm thử truy cập chéo, rate limit, audit |
| NFR-09 | UX | Mobile 360px trở lên; POS tối ưu cảm ứng, KDS đọc từ xa; nút chính rõ, không chỉ dùng màu để thể hiện trạng thái |
| NFR-10 | Accessibility | Điều hướng bàn phím, focus, label, alt text và độ tương phản phù hợp; mục tiêu WCAG AA cho website công khai |
| NFR-11 | Locale | Tiếng Việt, VND, ngày/giờ địa phương; tìm có dấu/không dấu; không sai ngày kinh doanh qua nửa đêm |
| NFR-12 | Trạng thái UI | Loading, empty, lỗi, mất mạng, stale data, quyền bị từ chối; xác nhận thao tác phá hủy và chống double-click |
| NFR-13 | Tương thích | Kiểm tra trình duyệt/OS và model thiết bị thật; test máy in 58/80 mm nếu dùng |
| NFR-14 | Riêng tư | Consent, truy cập tối thiểu, retention, masking, xử lý yêu cầu dữ liệu cá nhân |
| NFR-15 | Bảo trì | Migration có kế hoạch, staging/production riêng, rollback, log correlation, tài liệu deploy |
| NFR-16 | Tính đúng báo cáo | Tổng hợp đối chiếu với giao dịch nguồn, ghi rõ kỳ và cơ sở tính, phân biệt thực thu/doanh thu |

Các chỉ tiêu tải và phục hồi là mục tiêu để duyệt, chưa phải kết quả benchmark.

**Hiện trạng 02/01/2027:** NFR-02 chưa đạt, màn hình pha chế và phục vụ hỏi dữ liệu mới mỗi 5 giây. NFR-06 có sao lưu tự động mỗi đêm. NFR-07 đã khôi phục được, chưa ghi lại thời gian. NFR-08 còn thiếu HTTPS vì web mới chạy trong mạng quán, phải có trước khi mở ra internet.

## 10. Bộ test nghiệm thu đầu-cuối (bắt buộc trước bật chức năng liên quan)

| Test | Kịch bản | Kết quả kỳ vọng |
|---|---|---|
| E2E-01 | Đổi giá món 35k → 40k sau khi đã xác nhận đơn cũ | Đơn cũ giữ 35k; đơn mới 40k; POS/web cùng kênh khớp |
| E2E-02 | QR bàn 05, khách gửi yêu cầu hai lần cùng key | Một yêu cầu; đúng bàn/phiên; không lộ order phiên khác |
| E2E-03 | Món M 35k, topping 5k, 2 ly | Tổng trước giảm 80k; KDS đúng tùy chọn; server từ chối giá client bị sửa |
| E2E-04 | Tồn cà phê 100g, mỗi ly 25g; xác nhận 2 ly | on_hand 100, reserved 50, available 50 |
| E2E-05 | Từ E2E-04, hủy một trước pha, pha ly còn lại | on_hand 75, reserved 0, available 75; không có consume cho món hủy |
| E2E-06 | Hủy ly đã pha ở E2E-05 | on_hand vẫn 75; 25g đã tiêu hao phân loại hao hụt, không xuất lần hai |
| E2E-07 | Pha lại một ly 25g sau lỗi | Ghi consume mới 25g, linked remake; retry cùng event không giảm thêm |
| E2E-08 | 2 nhân viên đồng thời đặt nguyên liệu chỉ đủ 1 ly | Chỉ một xác nhận hoặc một bị yêu cầu điều chỉnh; không oversell âm |
| E2E-09 | Gọi thêm 1 món khi 2 món cũ đã READY | KDS chỉ nhận món mới, tổng đơn cập nhật |
| E2E-10 | Chuyển bàn A sang B trống | Đơn/tiền/kho giữ nguyên; trạng thái bàn và quyền phiên đúng |
| E2E-11 | Tách đơn 100k gồm hai dòng 60k/40k có giảm 10k | Tổng sau tách 90k, giảm phân bổ 6k/4k, không nhân đôi payment |
| E2E-12 | Đơn 100k, thu 40k tiền mặt + 60k chuyển khoản | Paid, 2 payment; két tăng 40k; không ghi thành công QR khi chưa nhận tiền |
| E2E-13 | Khách chuyển thiếu 10k hoặc callback sai số tiền | Không tự đóng đơn; ghi partial nếu đối chiếu được hoặc review mismatch |
| E2E-14 | Provider gửi webhook thành công lặp 3 lần | Một payment, một ledger tiền, không cộng điểm lặp |
| E2E-15 | Hoàn 20k trên đơn đã trả 100k kèm credit 20k | Thu ròng 80k, nghĩa vụ 80k, số dư 0; refund có audit |
| E2E-16 | Ca đầu 500k, thu mặt 2.5tr, chi 200k, thực đếm 2.78tr | Dự kiến 2.8tr; lệch -20k; cần lý do/duyệt |
| E2E-17 | Nhập 2 kg cà phê với giá 200k/kg | Tồn tăng 2000g, giá trị tăng 400k; không ghi toàn bộ vào COGS ngay |
| E2E-18 | Kiểm kê lệch -100g, duyệt và post hai lần | Tạo một movement -100g; lần lặp không trừ thêm |
| E2E-19 | Chuyển 1tr từ két sang tài khoản | Hai vế sổ quỹ; tổng quỹ không đổi; tiền dự kiến của két giảm 1tr; doanh thu/chi phí không đổi trừ phí nếu có |
| E2E-20 | Góp vốn 5tr | Quỹ tăng 5tr, doanh thu/lãi không tăng |
| E2E-21 | Phục vụ gọi API lợi nhuận trực tiếp | 403 hoặc phản hồi không tiết lộ; không có trường giá vốn trong payload |
| E2E-22 | Đóng phiên bàn và quét QR cũ | Có thể xem menu công khai; không xem/đặt vào phiên cũ |
| E2E-23 | Máy in lỗi sau thanh toán rồi in lại | Cùng phiếu, không phát sinh order/payment mới |
| E2E-24 | Mất mạng khi gửi nháp, online lại retry | Một đơn tối đa, hiển thị xung đột giá/tồn nếu có; không thanh toán giả |
| E2E-25 | Backup, restore môi trường test | Đối chiếu số đơn, tiền, tồn, quyền và tệp; đo RPO/RTO |
| E2E-26 | CMS draft chưa publish, rồi publish | Web không đổi trước publish; sau publish đúng phiên bản, không lộ draft |
| E2E-27 | Voucher còn 1 lượt, hai đơn đồng thời | Chỉ một sử dụng thành công, còn lại nhận lý do |
| E2E-28 | Tích điểm 10k/điểm, đơn 100k rồi hoàn 50k | +10 rồi -5 nếu chính sách theo tiền thuần; ledger không trùng |
| E2E-29 | Khách rút consent marketing | Không gửi chiến dịch mới qua kênh đã rút; log quyết định |
| E2E-30 | Booking trùng bàn/giờ | Chỉ một xác nhận; booking còn lại đề xuất bàn/giờ khác |
| E2E-31 | Nhân viên nghỉ việc nhưng phiên cũ còn mở | Phiên bị thu hồi; không ghi thêm giao dịch |
| E2E-32 | API provider hóa đơn trả timeout | Hiện pending/error và đối soát trước retry; không phát hành trùng |
| E2E-33 | Hai cơ sở có cùng mã bàn, user chỉ có quyền A | Đọc/ghi B bị chặn; mã đơn/branch không nhầm |
| E2E-34 | AI không có lịch sử đủ để dự báo | Báo thiếu dữ liệu; không tạo số giả hoặc tự đặt mua |
| E2E-35 | Ca đang mở, két 500k; phiếu chi 100k, nộp ngân hàng 200k, trả lương 50k, đều bằng tiền mặt | Két dự kiến 150k; quỹ tiền mặt giảm 350k; đếm đủ 150k thì lệch 0; mỗi khoản ghi một lần |
| E2E-36 | Nhập bù hai đơn hôm qua từ sổ giấy rồi gửi lại lần hai | Doanh thu vào ngày hôm qua; không trùng đơn; ca đã chốt không tự đổi |
| E2E-37 | Đơn 45k, khách đưa 50k tiền mặt và cho luôn 5k tiền tip | Doanh thu 45k; két tăng 50k; tip 5k ghi riêng; chốt ca lệch 0 |

Bài kiểm tra tự động phải ghi mã E2E tương ứng để biết kịch bản nào đã đạt.

## 11. Definition of Done cho mỗi mã chức năng

- [ ] Có ticket gắn mã chức năng, mục tiêu, vai trò, scope, dependency và phiên bản đích.
- [ ] Chốt acceptance criteria cụ thể cho dữ liệu hợp lệ, không hợp lệ, không quyền, lỗi phụ thuộc và trường hợp đồng thời nếu liên quan.
- [ ] Có UI/API/DB implementation theo phạm vi; không mock thành công trong production; có migration và rollback nếu đổi dữ liệu.
- [ ] Validation client hỗ trợ UX, server là quyết định cuối; phân quyền server; audit cho thao tác nhạy cảm.
- [ ] Có test unit cho công thức tiền/kho, test integration cho transaction/webhook, E2E cho luồng người dùng; test đã chạy thành công.
- [ ] Giao diện responsive có loading/empty/error, thông báo tiếng Việt rõ; không mất dữ liệu khi lỗi/retry.
- [ ] Cập nhật OpenAPI/ERD/runbook khi thay đổi contract; review không lộ secret/PII; kiểm thử staging với dữ liệu giả lập.
- [ ] Người có trách nhiệm duyệt nghiệp vụ; deploy production chỉ sau cổng nghiệm thu.

### Mẫu ticket sử dụng với AI coding agent

```markdown
# [B03.08] Thêm món vào đơn hiện tại
- Mục tiêu: thêm batch mới vào order đang mở, không gửi lại các món cũ.
- Vai trò: thu ngân/phục vụ có quyền order.write tại branch của order.
- Tiền điều kiện: phiên bàn/order hợp lệ; ca bán nếu nghiệp vụ yêu cầu; giá và tồn được xác thực.
- Input: orderId, items (variant, options, quantity, note), version, idempotencyKey.
- Xử lý: kiểm tra scope/version; tính giá server; snapshot; reserve; tạo batch/item/outbox cùng transaction.
- Output: order/version mới, item IDs, breakdown giá, trạng thái gửi KDS.
- Ngoại lệ: hết món, đơn đã đóng, trùng request, stale version, không quyền, DB rollback.
- Nghiệm thu: thêm 1 món sau khi 2 món cũ đã ready; KDS nhận đúng 1 món; retry không tạo thêm; kho reserve đúng.
- Test: unit pricing, integration transaction/idempotency, E2E-09, E2E-08.
- Không làm ngoài phạm vi: không tự sửa giá món cũ, không tự thanh toán, không tự đổi công thức.
```

### Nguyên tắc giao việc cho AI coding agent

Đọc mục 0–4, module cần làm, dependency và BR liên quan trước khi sửa code. Kiểm tra repo thực tế, không giả định file/table đã tồn tại. Nêu các quyết định chưa có, ưu tiên lát cắt nhỏ end-to-end. Không tái tạo toàn bộ dự án, không xóa dữ liệu, không đưa secret vào repo. Khi gặp xung đột yêu cầu, ghi ADR/đề xuất để chủ dự án duyệt; không âm thầm thay chính sách tiền/kho. Báo cáo sau mỗi ticket: mã, file đổi, migration, test chạy và kết quả, giới hạn còn lại.

## 12. Checklist go-live cho quán gia đình

- [ ] Chốt tên/logo, địa chỉ, giờ, khu vực, bàn, menu, giá, tùy chọn, công thức và tồn đầu kỳ thực tế.
- [ ] Chốt vai trò, quyền, chính sách giảm/hủy/hoàn, quy trình trả trước/sau, chốt ca và bàn giao tiền.
- [ ] Xác minh nghĩa vụ hóa đơn điện tử, thuế, dữ liệu cá nhân và lao động; tích hợp bắt buộc đã thử trên môi trường phù hợp.
- [ ] Thiết bị thật hoạt động: POS, KDS, máy in, QR, mạng; có quy trình dự phòng khi mất điện/mạng.
- [ ] Kiểm tra thanh toán thật giá trị nhỏ có kiểm soát, đối soát và hoàn tiền; không dùng secret sandbox ở production.
- [ ] Chạy thử toàn bộ E2E của V1, đối chiếu kho và tài chính theo ca/ngày; mọi lỗi nghiêm trọng đã xử lý.
- [ ] Backup độc lập, restore thử, tài khoản owner MFA, log cảnh báo và hướng dẫn xử lý sự cố.
- [ ] Đào tạo người nhà và nhân viên trên dữ liệu test; chạy song song quy trình cũ trong kỳ thử được chủ quán duyệt.
- [ ] Chốt thời điểm chuyển đổi, nhập tồn/quỹ đầu kỳ, khóa dữ liệu test; theo dõi và xử lý sai lệch sau khi vận hành.

## 13. Các quyết định còn mở

| ID | Nội dung cần chủ quán xác nhận | Ảnh hưởng | Tình trạng 02/01/2027 |
|---|---|---|---|
| DEC-01 | Tên quán, phong cách, số cơ sở, bàn, khu vực, chỗ ngồi | Website, sơ đồ bàn | Một phần: một cơ sở, tên An Nam Café; bàn và khu vực đã khai trên web |
| DEC-02 | Phục vụ tại bàn hay tại quầy, trả trước/sau, mang đi/giao | POS, KDS, order state | Còn mở |
| DEC-03 | Menu thực tế, biến thể, tùy chọn, combo, bao bì, dị nguyên | Catalog, BOM, kho | Một phần: 8 món cà phê đã có công thức thật; các món khác và dị nguyên còn thiếu |
| DEC-04 | Chính sách định lượng, hao hụt, lô/hạn và tồn đầu | Giá vốn, kho | Còn mở: chưa đếm tồn đầu kỳ |
| DEC-05 | Máy in/model, POS, thiết bị, Internet, phương án offline | F06/F09 | Một phần: máy POS Android, máy in nhiệt có cổng USB và LAN; chưa thử in thật |
| DEC-06 | Tài khoản ngân hàng, cổng/đối soát, hoàn tiền, tiền cọc | B04, D09 | Một phần: nhận tiền mặt và chuyển khoản; chưa chốt cọc và hoàn tiền |
| DEC-07 | Loại hình kinh doanh, nghĩa vụ thuế/hóa đơn, dữ liệu và lương | Pháp lý, triển khai | Còn mở |
| DEC-08 | Nhân viên, ca, lương, quyền xem lợi nhuận, hạn mức duyệt | HR, RBAC | Một phần: lương theo giờ, bảng lương tự lập từ 01/2027, chủ quán duyệt |
| DEC-09 | Điểm, voucher, CRM, chính sách khách hàng | V3 | Một phần: giữ combo và voucher đang chạy; chưa chốt chính sách điểm |
| DEC-10 | Hosting, domain, ngân sách, mục tiêu RPO/RTO, người bảo trì | Hạ tầng | Một phần: web chạy trong mạng quán; chưa có tên miền, chưa chốt RPO/RTO |
| DEC-11 | Thời điểm ghi nhận doanh thu, phân loại chi phí, ngày kinh doanh | Báo cáo và tài chính | Một phần: doanh thu thuộc ngày đơn hoàn thành; ngày kinh doanh tạm theo ngày lịch |
| DEC-12 | Phạm vi V1 thực sự, các chức năng tắt bằng feature flag | Kế hoạch phát triển | Còn mở: bản đầu tiên đang gồm 33/54 module |
| DEC-13 | Có nhận tiền tip không, có bán qua nửa đêm không | B04.25, F05.27 | Còn mở |

**Kết luận:** Ưu tiên hoàn thiện luồng đơn hàng–pha chế–kho–thanh toán–chốt ca–báo cáo trước khi mở rộng. Tài liệu này là cơ sở để xây dựng backlog, ERD vật lý, OpenAPI, UI/UX, test case chi tiết và nghiệm thu. Chưa xác minh thông tin riêng của quán, thiết bị/provider, quy định pháp lý cụ thể hoặc benchmark; cần xác nhận các quyết định mở trước khi triển khai production.

## 14. Lịch sử thay đổi

| Bản | Ngày | Nội dung |
|---|---|---|
| 1.0 | 02/12/2026 | Bản đầu: 54 module, 1.034 hạng mục, 34 kịch bản nghiệm thu |
| 1.1 | 02/01/2027 | Viết rõ mọi khoản tiền mặt phải qua két (BR-04, B06, D07–D10); định nghĩa ngày kinh doanh; thêm B03.30, B04.25, F05.27, E2E-35 đến E2E-37, DEC-13; ghi công nghệ đang dùng, hiện trạng và tình trạng các quyết định. Không đổi hay xóa mã cũ |

## 15. Hiện trạng ngày 02/01/2027

Tổng hợp từ mã nguồn, `docs/reports/` và `docs/technical-debt.md` ở mức module, chưa soát từng mã.

| Phân hệ | Module có thư mục bài kiểm tra riêng | Phần đã biết còn thiếu |
|---|---|---|
| A | A08; phần còn lại nằm trong bài kiểm tra chung | Chưa có bài riêng cho từng module |
| B | B01, B02, B04, B05, B06 | B03.30, B04.25 mới thêm; hóa đơn điện tử B05.13–14 chờ nhà cung cấp |
| C | C01–C08 | C01.01 cập nhật 5 giây một lần |
| D | D01–D13 | D02.16 và D13.45 hoãn |
| E | E01–E04 | E05–E08 chưa có bài riêng |
| F | F01–F05, F07, F09, F10 | F03.18, F04.17–18 chưa làm; F05.27 mới thêm; F07.18 chưa có lịch tự diễn tập |
