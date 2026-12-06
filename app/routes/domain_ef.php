<?php

// Phân hệ E & F — CRM, Marketing, CMS & Hệ thống (E01..E08, F01..F10).
// Các module có thể chứa cả route công khai (ví dụ F01 login/recovery, E08 sitemap/robots, F09 health)
// lẫn route nội bộ (bọc auth:web + EnsureOwnerTwoFactor ngay trong từng file proposal).

foreach ([
    'E01', 'E02', 'E03', 'E04', 'E05', 'E06', 'E07', 'E08',
    'F01', 'F02', 'F03', 'F04', 'F05', 'F06', 'F07', 'F08', 'F09', 'F10',
] as $moduleCode) {
    $proposalFile = base_path('../docs/routes-proposals/'.$moduleCode.'.php');
    if (is_file($proposalFile)) {
        require $proposalFile;
    }
}
