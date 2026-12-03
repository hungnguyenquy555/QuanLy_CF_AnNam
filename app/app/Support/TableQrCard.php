<?php

namespace App\Support;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Printable table card (63 × 88 mm, playing-card size) with the table's ordering QR code, drawn as one SVG.
 */
class TableQrCard
{
    /**
     * Card size in tenths of a millimetre.
     */
    public const WIDTH = 630;

    public const HEIGHT = 880;

    /**
     * Guest menu link printed in the QR code. It never depends on the host the owner happens to browse on, so a card
     * downloaded from http://127.0.0.1 still opens on phones in the shop's network (see ShopNetwork).
     */
    public static function menuUrl(string $token): string
    {
        return ShopNetwork::url(route('qr.menu', $token, false));
    }

    /**
     * Whether the QR code points at this machine only, so phones scanning it could not open it.
     */
    public static function isLocalOnly(): bool
    {
        return ! ShopNetwork::guestBase()['reachable'];
    }

    /**
     * The card as a standalone SVG document.
     */
    public static function svg(object $table, ?string $areaName): string
    {
        $qr = self::modules(self::menuUrl($table->qr_token));

        return view('admin.qr-card', [
            'table' => $table,
            'areaName' => $areaName,
            'qr' => $qr,
            'shop' => ShopSettings::all(),
        ])->render();
    }

    /**
     * QR modules as one SVG path in module units, leaving the three finder squares and a centre gap for the logo.
     *
     * @return array{count: int, path: string, logo: int}
     */
    public static function modules(string $data): array
    {
        $matrix = (new SvgWriter)->write(new QrCode(data: $data, errorCorrectionLevel: ErrorCorrectionLevel::High, margin: 0))->getMatrix();
        $count = $matrix->getBlockCount();
        $logo = (int) round($count * 0.22);
        $logo += $logo % 2 === $count % 2 ? 0 : 1;
        $logoStart = intdiv($count - $logo, 2);
        $isFinder = fn (int $row, int $column): bool => ($row < 7 && $column < 7) || ($row < 7 && $column >= $count - 7) || ($row >= $count - 7 && $column < 7);
        $isLogo = fn (int $row, int $column): bool => $row >= $logoStart && $row < $logoStart + $logo && $column >= $logoStart && $column < $logoStart + $logo;
        $path = '';
        for ($row = 0; $row < $count; $row++) {
            for ($column = 0; $column < $count; $column++) {
                if ($matrix->getBlockValue($row, $column) === 1 && ! $isFinder($row, $column) && ! $isLogo($row, $column)) {
                    $path .= 'M'.$column.' '.$row.'h1v1h-1z';
                }
            }
        }

        return ['count' => $count, 'path' => $path, 'logo' => $logo];
    }
}
