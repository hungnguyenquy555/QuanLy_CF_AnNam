<?php

// Phân hệ A — Website khách hàng & QR (A01..A09).
// Tự động nạp đề xuất route của từng module phân hệ A để Feature test chạy độc lập;
// Chief/Lead kiểm định chuẩn Claude sau mỗi đợt.

foreach (['A01', 'A02', 'A03', 'A04', 'A05', 'A06', 'A07', 'A08', 'A09'] as $moduleCode) {
    $proposalFile = base_path('../docs/routes-proposals/'.$moduleCode.'.php');
    if (is_file($proposalFile)) {
        require $proposalFile;
    }
}
