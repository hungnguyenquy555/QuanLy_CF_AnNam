# Kiểm tra video hướng dẫn An Nam Café

## Nguồn và mục tiêu

Nguồn `Luồng Nghiệp Vụ An Nam Cafe.mp4`, dài 362,112 giây. File xuất `C:\Users\ADMIN\Downloads\AnNamCafe_HuongDanNghiepVu.mp4`. Bản biên tập giữ hình và âm thanh nguồn, cải thiện cảnh quầy xác nhận từ 93,5 đến 103,5 giây.

## Đối chiếu yêu cầu

File xuất đã được giải mã toàn bộ bằng FFmpeg, mã kết thúc 0, không có lỗi giải mã. Thời lượng thực tế 6 phút 02,20 giây, H.264 1920 × 1080, 30 FPS và AAC stereo 48 kHz. Đã xem ảnh cảnh phóng to tại giây 96 để sửa lỗi chữ phía sau bị che một phần. File cuối khoảng 35,7 MB. Chưa xem và nghe lại liên tục toàn bộ bản xuất bằng người đánh giá.

| Yêu cầu | Kết quả hiện tại |
|---|---|
| MP4, H.264, 1920 × 1080, 30 FPS | Đã cấu hình trong lệnh xuất |
| AAC 48 kHz, khoảng 6 phút | Giữ thời lượng nguồn, âm thanh được chuẩn hóa mức âm và mã hóa AAC 48 kHz |
| 7 chương, nhận diện nâu và kem | Giữ từ nguồn |
| Bàn 102 và tổng 113.000 đồng | Giữ số liệu trong nguồn, chưa dựng lại đơn đó trên cơ sở dữ liệu hiện tại |
| Tăng diện tích giao diện | Cảnh xác nhận dùng vùng giao diện nguồn rộng 1.680/1.920 pixel, bằng 87,5% khung hình |
| Rõ nút xác nhận | Viền vàng cam quanh vùng nút trong cảnh phóng to |
| Chuyển cảnh | Có fade vào/ra vùng phóng to |
| Quay lại giao diện đang chạy | Chưa thực hiện |
| Smooth zoom và chuyển khung theo mọi thao tác | Chưa thực hiện đầy đủ |
| Con trỏ, vòng click, âm click, nhập từng ký tự | Giữ những gì có trong nguồn, chưa bổ sung và kiểm chứng từng thao tác |
| Lời đọc mới, phụ đề hai dòng và từ khóa vàng | Chưa thu lại. Phụ đề cũ vẫn nằm trong hình nguồn |
| Phong cách StudentMS | Chưa đối chiếu vì không có file tham chiếu |
| Nghiệm thu nội dung toàn bộ chức năng | Đã xem hình mẫu trên toàn bộ thời lượng, chưa xác minh mọi hành vi trong video bằng thao tác trên ứng dụng |

Đây là bản biên tập nguồn có giới hạn. Không được mô tả như bản quay lại toàn bộ hoặc video đã đạt tất cả yêu cầu. Script có thể chạy lại để dựng các phiên bản sau. Kịch bản đầy đủ theo từng chương và kế hoạch nâng cấp sản phẩm nằm trong `docs/prototype-qr-upgrade-plan.md`.
