@php
    $code = $exception->getStatusCode();
    $titles = [
        403 => 'Bạn không có quyền vào trang này',
        404 => 'Không tìm thấy trang',
        410 => 'Phiên bàn đã kết thúc',
        419 => 'Phiên làm việc đã hết hạn',
        429 => 'Thao tác quá nhanh',
    ];
    $messages = [
        403 => 'Trang này dành cho vai trò khác. Hãy liên hệ chủ quán nếu bạn cần quyền.',
        404 => 'Đường dẫn không đúng, hoặc bàn/món này đã bị xóa hay tạm ngừng.',
        410 => 'Lượt gọi này thuộc phiên bàn đã thanh toán. Quét lại mã QR trên bàn để gọi món mới.',
        419 => 'Hãy tải lại trang rồi thử lại.',
        429 => 'Hãy chờ một chút rồi thử lại.',
    ];
@endphp
@include('errors.layout', [
    'code' => $code,
    'title' => $titles[$code] ?? 'Không thực hiện được yêu cầu',
    'message' => $messages[$code] ?? 'Hãy quay lại trang trước và thử lại.',
])
