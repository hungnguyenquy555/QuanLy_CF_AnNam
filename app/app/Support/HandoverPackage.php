<?php

namespace App\Support;

/**
 * What goes into the package given to a new shop: a list of what is allowed, so anything new stays out until it is added.
 */
class HandoverPackage
{
    /**
     * Folders and files of the repository a shop needs to run the software.
     *
     * @var array<int, string>
     */
    public const INCLUDED = [
        'app/app', 'app/bootstrap', 'app/config', 'app/database/migrations', 'app/lang', 'app/public', 'app/resources', 'app/routes', 'app/storage',
        'app/artisan', 'app/composer.json', 'app/composer.lock', 'app/.env.example', 'chay-web.bat', 'chay-web.ps1',
    ];

    /**
     * Files inside those folders that are only for the seller, or belong to the shop the software was first made for.
     */
    private const LEFT_OUT = [
        '#^app/app/Console/Commands/Cafe(?:MakeCleanDemo|FillCleanDemo|OpenDemo|Package)\.php$#',
        '#^app/app/Support/(?:CleanDemo|CleanDemoShop|HandoverPackage)\.php$#',
        '#^app/public/menu-images/(?:.+/)?provided-[^/]+$#',
    ];

    /**
     * Never in a package, wherever it is: data, keys, backups, logs and papers.
     */
    private const FORBIDDEN = '#(?:^|/)(?:\.env(?!\.example$)[^/]*|[^/]+\.(?:sqlite3?|db|sql|zip|enc|gz|log|bak|key|pem|p12|mp4|pdf|docx?|xlsx?))(?:-(?:wal|shm|journal))?$|(?:^|/)\.git(?:/|$)|^app/storage/.+(?<!/\.gitignore)$|^app/public/(?:storage|build)(?:/|$)#i';

    /**
     * Whether a file of the repository goes into the package. Folders come by themselves with the files in them.
     */
    public static function allows(string $path): bool
    {
        if (str_ends_with($path, '/')) {
            return false;
        }
        foreach (self::INCLUDED as $included) {
            if ($path === $included || str_starts_with($path, $included.'/')) {
                foreach (self::LEFT_OUT as $pattern) {
                    if (preg_match($pattern, $path) === 1) {
                        return false;
                    }
                }

                return ! self::isForbidden($path);
            }
        }

        return false;
    }

    public static function isForbidden(string $path): bool
    {
        return preg_match(self::FORBIDDEN, $path) === 1;
    }

    /**
     * The paper that goes with the package, at its top level.
     */
    public static function instructions(): string
    {
        $support = collect([config('product.support_phone'), config('product.support_url')])->filter()->implode(' · ');
        $lines = [
            self::name().', bản '.config('product.version'),
            '',
            'CÀI LẦN ĐẦU (máy Windows 10 hoặc 11)',
            '1. Cài PHP 8.4: mở PowerShell rồi chạy lệnh',
            '       winget install --id PHP.PHP.8.4 -e',
            '2. Giải nén gói này vào một thư mục dễ nhớ, ví dụ D:\PhanMemQuan.',
            '3. Bấm đúp chay-web.bat. Lần đầu, cửa sổ này hỏi tên quán, địa chỉ, tài khoản nhận chuyển khoản,',
            '   email và mật khẩu của chủ quán. Mật khẩu do chủ quán tự gõ, người cài không cần biết.',
            '4. Mở http://127.0.0.1:8001/login và đăng nhập.',
            '5. Vào Cài đặt để chọn logo và màu của quán, rồi nhập thực đơn, tạo bàn và in mã QR.',
            '',
            'CẤT KHÓA SAO LƯU',
            'Mở tệp app\.env, chép hai dòng APP_KEY và CAFE_BACKUP_KEY vào ứng dụng giữ mật khẩu hoặc ra giấy.',
            'Mất hai khóa này thì không mở lại được bản sao lưu.',
            'Nên đặt thêm nơi cất thứ hai (USB hoặc Google Drive) ở dòng CAFE_BACKUP_OFFSITE_PATH trong cùng tệp.',
            '',
            'HẰNG NGÀY',
            'Bấm đúp chay-web.bat để mở, đóng cửa sổ đó để tắt. Máy tự sao lưu mỗi ngày khi web đang mở.',
            '',
            'LƯU Ý',
            'Phần mềm này không thay hóa đơn điện tử: quán vẫn xuất hóa đơn theo quy định của cơ quan thuế.',
            'Chưa có tên miền HTTPS thì chỉ dùng trong mạng Wi-Fi của quán, đừng mở ra internet.',
        ];

        return implode("\r\n", [...$lines, ...($support === '' ? [] : ['', 'HỖ TRỢ: '.$support]), '']);
    }

    public static function name(): string
    {
        return trim((string) config('product.name')) ?: 'Phần mềm quán cà phê';
    }
}
