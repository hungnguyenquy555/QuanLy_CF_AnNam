<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * VietQR (NAPAS 247) payment codes that any Vietnamese banking app can scan, built locally from the shop's bank settings.
 */
class VietQr
{
    /**
     * Banks offered on the settings page, keyed by their NAPAS BIN.
     *
     * @var array<string, string>
     */
    public const BANKS = [
        '970436' => 'Vietcombank',
        '970415' => 'VietinBank',
        '970418' => 'BIDV',
        '970405' => 'Agribank',
        '970407' => 'Techcombank',
        '970422' => 'MB Bank',
        '970416' => 'ACB',
        '970432' => 'VPBank',
        '970423' => 'TPBank',
        '970403' => 'Sacombank',
        '970437' => 'HDBank',
        '970441' => 'VIB',
        '970443' => 'SHB',
        '970431' => 'Eximbank',
        '970426' => 'MSB',
        '970448' => 'OCB',
        '970440' => 'SeABank',
        '970449' => 'LPBank',
        '970428' => 'Nam A Bank',
        '970409' => 'Bac A Bank',
        '970425' => 'ABBANK',
        '970454' => 'Bản Việt (BVBank)',
        '970412' => 'PVcomBank',
        '970452' => 'KienlongBank',
        '970419' => 'NCB',
    ];

    /**
     * Whether the shop has filled in what a transfer QR needs.
     */
    public static function isConfigured(): bool
    {
        return isset(self::BANKS[ShopSettings::get('bank_bin')]) && self::accountNumber() !== '';
    }

    public static function accountNumber(): string
    {
        return preg_replace('/\D/', '', ShopSettings::get('bank_account_number')) ?? '';
    }

    /**
     * EMVCo payload for a fixed-amount transfer to the shop account, with a short ASCII transfer note.
     */
    public static function payload(int $amount, string $note): string
    {
        $merchant = self::field('00', 'A000000727')
            .self::field('01', self::field('00', ShopSettings::get('bank_bin')).self::field('01', self::accountNumber()))
            .self::field('02', 'QRIBFTTA');
        $note = self::cleanNote($note);
        $body = self::field('00', '01')
            .self::field('01', '12')
            .self::field('38', $merchant)
            .self::field('53', '704')
            .self::field('54', (string) max(0, $amount))
            .self::field('58', 'VN')
            .($note !== '' ? self::field('62', self::field('08', $note)) : '')
            .'6304';

        return $body.self::crc16($body);
    }

    /**
     * Transfer note that lets the cashier match the incoming payment to the order, e.g. "DH42 QUAN CUA TOI".
     */
    public static function note(object $order): string
    {
        return self::cleanNote('DH'.$order->id.' '.ShopSettings::get('shop_name'));
    }

    /**
     * Banking apps accept only short plain-ASCII notes.
     */
    public static function cleanNote(string $note): string
    {
        $ascii = preg_replace('/[^A-Z0-9 ]/', '', Str::upper(Str::ascii($note))) ?? '';

        return trim(substr(preg_replace('/ +/', ' ', $ascii) ?? '', 0, 25));
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /**
     * CRC-16/CCITT-FALSE as required by the EMVCo QR specification.
     */
    private static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        foreach (str_split($data) as $char) {
            $crc ^= ord($char) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
