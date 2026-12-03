@include('errors.layout', [
    'code' => $exception->getStatusCode(),
    'title' => 'Hệ thống đang gặp sự cố',
    'message' => 'Hãy thử lại sau ít phút. Nếu vẫn lỗi, báo chủ quán hoặc người quản trị hệ thống.',
])
