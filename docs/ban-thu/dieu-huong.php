<?php

/** Cửa vào của bản thử (php -S localhost:8123 -t app/public docs/ban-thu/dieu-huong.php): ảnh lấy trong kho riêng, còn lại giống web thật. */
require __DIR__.'/chung.php';
if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Bản thử chỉ mở trên máy tính này.');
}
datMoiTruongThu(choThu('du-lieu/thu.sqlite'));
$duong = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if (str_starts_with($duong, '/storage/')) {
    $goc = realpath(choThu('du-lieu/kho/app/public'));
    $tep = realpath($goc.substr($duong, 8));
    if ($tep === false || ! str_starts_with($tep, $goc.DIRECTORY_SEPARATOR) || ! is_file($tep)) {
        http_response_code(404);

        return true;
    }
    header('Content-Type: '.(mime_content_type($tep) ?: 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    readfile($tep);

    return true;
}

return require maNguonThu().'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
