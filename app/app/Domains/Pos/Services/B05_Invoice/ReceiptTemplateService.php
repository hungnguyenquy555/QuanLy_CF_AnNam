<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Domains\Shared\AuditService;
use App\Support\ShopSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * B05.08–B05.11: mẫu phiếu, logo, thông tin quán, nội dung cuối phiếu. Lưu trong bảng settings (khóa receipt_tpl_*).
 */
final class ReceiptTemplateService
{
    private const KEYS = [
        'legal_name' => '',
        'tax_code' => '',
        'footer' => '',
        'policy' => '',
        'qr_url' => '',
        'logo' => '',
        'paper_mm' => '80',
        'show_logo' => '1',
        'show_table' => '1',
        'show_payment_detail' => '1',
    ];

    /**
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $stored = DB::table('settings')->where('key', 'like', 'receipt_tpl_%')->pluck('value', 'key')->all();
        $tpl = [];
        foreach (self::KEYS as $key => $default) {
            $tpl[$key] = (string) ($stored['receipt_tpl_'.$key] ?? $default);
        }
        $shop = ShopSettings::all();
        $tpl['shop_name'] = $shop['shop_name'];
        $tpl['shop_address'] = $shop['shop_address'];
        $tpl['shop_phone'] = $shop['shop_phone'];
        if ($tpl['footer'] === '') {
            $tpl['footer'] = $shop['receipt_footer'];
        }
        $tpl['paper_mm'] = (int) $tpl['paper_mm'] === 58 ? 58 : 80;
        $tpl['logo_url'] = $tpl['logo'] !== '' ? Storage::disk('public')->url($tpl['logo']) : null;

        return $tpl;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function save(array $data, ?UploadedFile $logo = null, bool $removeLogo = false): array
    {
        $before = $this->current();
        $values = [
            'legal_name' => trim((string) ($data['legal_name'] ?? '')),
            'tax_code' => trim((string) ($data['tax_code'] ?? '')),
            'footer' => trim((string) ($data['footer'] ?? '')),
            'policy' => trim((string) ($data['policy'] ?? '')),
            'qr_url' => trim((string) ($data['qr_url'] ?? '')),
            'paper_mm' => (string) ((int) ($data['paper_mm'] ?? 80) === 58 ? 58 : 80),
            'show_logo' => ! empty($data['show_logo']) ? '1' : '0',
            'show_table' => ! empty($data['show_table']) ? '1' : '0',
            'show_payment_detail' => ! empty($data['show_payment_detail']) ? '1' : '0',
        ];
        if ($logo) {
            $values['logo'] = (string) Storage::disk('public')->putFile('receipt-logos', $logo);
        } elseif ($removeLogo) {
            $values['logo'] = '';
        }

        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                DB::table('settings')->updateOrInsert(
                    ['key' => 'receipt_tpl_'.$key],
                    ['value' => $value, 'updated_at' => now(), 'created_at' => now()]
                );
            }
        });

        $after = $this->current();
        $changes = AuditService::diff(
            array_intersect_key($before, $values),
            array_intersect_key($after, $values)
        );
        if ($changes !== []) {
            AuditService::record('receipt_template.updated', 'receipt_template', 0, ['changes' => $changes]);
        }

        return $changes;
    }

    /**
     * Bản chụp mẫu tại thời điểm phát hành phiếu (bất biến sau đó).
     *
     * @return array<string, mixed>
     */
    public function snapshotForIssue(): array
    {
        return $this->current();
    }
}