<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use Endroid\QrCode\Bacon\MatrixFactory;
use Endroid\QrCode\QrCode;
use GdImage;
use Normalizer;

/**
 * Draws a receipt as a black and white picture and turns it into ESC/POS raster data. Printing a picture keeps
 * Vietnamese accents right on every thermal printer, whatever code pages it has built in.
 */
final class ReceiptImage
{
    /** Rows sent per raster command; small printers cannot hold a whole receipt at once. */
    private const BAND_ROWS = 128;

    private const FONTS = [
        'regular' => ['C:/Windows/Fonts/tahoma.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'],
        'bold' => ['C:/Windows/Fonts/tahomabd.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
    ];

    private readonly int $width;

    private readonly int $size;

    /** @var list<array{height: int, draw: callable(GdImage, int): void}> */
    private array $rows = [];

    public function __construct(int $paperMm)
    {
        if (! self::supported()) {
            throw new PrinterException('Máy chủ chưa bật phần vẽ chữ (GD). Tắt cửa sổ web rồi chạy lại chay-web.ps1.');
        }
        $this->width = $paperMm === 58 ? 384 : 576;
        $this->size = $paperMm === 58 ? 21 : 24;
    }

    public static function supported(): bool
    {
        return function_exists('imagettftext');
    }

    public function text(string $text, bool $bold = false, bool $center = false, float $scale = 1.0): self
    {
        $size = (int) round($this->size * $scale);
        foreach ($this->wrap($text, $size, $bold, $this->width) as $line) {
            $left = $center ? intdiv($this->width - $this->measure($line, $size, $bold), 2) : 0;
            $this->line($size, fn (GdImage $image, int $baseline) => $this->put($image, $line, $size, $bold, $left, $baseline));
        }

        return $this;
    }

    /**
     * A label on the left (wrapped when long) and an amount on the right of its first line.
     */
    public function pair(string $label, string $amount, bool $bold = false, float $scale = 1.0, bool $boldAmount = false): self
    {
        $size = (int) round($this->size * $scale);
        $amountBold = $bold || $boldAmount;
        $amountWidth = $this->measure($amount, $size, $amountBold);
        foreach ($this->wrap($label, $size, $bold, $this->width - $amountWidth - $size) as $index => $line) {
            $this->line($size, function (GdImage $image, int $baseline) use ($line, $index, $amount, $amountWidth, $size, $bold, $amountBold): void {
                $this->put($image, $line, $size, $bold, 0, $baseline);
                if ($index === 0) {
                    $this->put($image, $amount, $size, $amountBold, $this->width - $amountWidth, $baseline);
                }
            });
        }

        return $this;
    }

    public function rule(): self
    {
        $this->rows[] = ['height' => 20, 'draw' => function (GdImage $image, int $top): void {
            for ($x = 0; $x < $this->width; $x += 12) {
                imagefilledrectangle($image, $x, $top + 9, min($x + 6, $this->width - 1), $top + 10, 0);
            }
        }];

        return $this;
    }

    public function gap(int $height): self
    {
        $this->rows[] = ['height' => $height, 'draw' => static function (): void {}];

        return $this;
    }

    public function qr(string $data): self
    {
        $matrix = (new MatrixFactory)->create(new QrCode(data: $data, size: 200, margin: 0));
        $count = $matrix->getBlockCount();
        $dot = max(3, intdiv((int) ($this->width * 0.5), $count));
        $left = intdiv($this->width - $count * $dot, 2);
        $this->rows[] = ['height' => $count * $dot + 4 * $dot, 'draw' => static function (GdImage $image, int $top) use ($matrix, $count, $dot, $left): void {
            for ($row = 0; $row < $count; $row++) {
                for ($column = 0; $column < $count; $column++) {
                    if ($matrix->getBlockValue($row, $column) === 1) {
                        $x = $left + $column * $dot;
                        $y = $top + (2 + $row) * $dot;
                        imagefilledrectangle($image, $x, $y, $x + $dot - 1, $y + $dot - 1, 0);
                    }
                }
            }
        }];

        return $this;
    }

    public function draw(): GdImage
    {
        $image = imagecreatetruecolor($this->width, max(1, array_sum(array_column($this->rows, 'height'))));
        imagefill($image, 0, 0, 0xFFFFFF);
        $top = 0;
        foreach ($this->rows as $row) {
            ($row['draw'])($image, $top);
            $top += $row['height'];
        }

        return $image;
    }

    /**
     * The whole print job: reset, picture, paper feed, cut.
     */
    public function toEscPos(): string
    {
        $image = $this->draw();
        $height = imagesy($image);
        $bytesPerRow = intdiv($this->width, 8);
        $data = "\x1B@";
        for ($top = 0; $top < $height; $top += self::BAND_ROWS) {
            $rows = min(self::BAND_ROWS, $height - $top);
            $data .= "\x1Dv0\x00".pack('vv', $bytesPerRow, $rows);
            for ($y = $top; $y < $top + $rows; $y++) {
                for ($x = 0; $x < $this->width; $x += 8) {
                    $byte = 0;
                    for ($bit = 0; $bit < 8; $bit++) {
                        // Text is grey-scale black on white, so one colour channel is enough to decide.
                        $byte = ($byte << 1) | ((imagecolorat($image, $x + $bit, $y) & 0xFF) < 150 ? 1 : 0);
                    }
                    $data .= chr($byte);
                }
            }
        }

        return $data."\x1Bd\x04\x1DVB\x00";
    }

    /**
     * @param  callable(GdImage, int): void  $draw  receives the picture and the text baseline
     */
    private function line(int $size, callable $draw): void
    {
        $this->rows[] = ['height' => (int) round($size * 1.4), 'draw' => static fn (GdImage $image, int $top) => $draw($image, $top + (int) round($size * 1.08))];
    }

    private function put(GdImage $image, string $text, int $size, bool $bold, int $left, int $baseline): void
    {
        imagettftext($image, $size * 0.75, 0, $left, $baseline, 0, $this->font($bold), $text);
    }

    private function measure(string $text, int $size, bool $bold): int
    {
        $box = imagettfbbox($size * 0.75, 0, $this->font($bold), $text);

        return $box === false ? 0 : (int) max($box[2], $box[4]) + 1;
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, int $size, bool $bold, int $width): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', Normalizer::normalize($text, Normalizer::FORM_C) ?: $text));
        $lines = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;
            if ($this->measure($candidate, $size, $bold) <= $width) {
                $current = $candidate;

                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
            $current = '';
            foreach (mb_str_split($word) as $letter) {
                if ($current !== '' && $this->measure($current.$letter, $size, $bold) > $width) {
                    $lines[] = $current;
                    $current = '';
                }
                $current .= $letter;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private function font(bool $bold): string
    {
        foreach (self::FONTS[$bold ? 'bold' : 'regular'] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return base_path('vendor/endroid/qr-code/assets/open_sans.ttf');
    }
}
