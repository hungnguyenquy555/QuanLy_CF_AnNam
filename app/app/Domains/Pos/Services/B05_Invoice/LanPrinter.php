<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use App\Support\ShopNetwork;
use App\Support\ShopSettings;

/**
 * Sends ESC/POS data straight to the shop's thermal printer over the local network (raw printing, usually port 9100).
 */
class LanPrinter
{
    private const CONNECT_SECONDS = 2;

    private const WRITE_SECONDS = 5;

    private const STATUS_MICROSECONDS = 400_000;

    /** Pulse on drawer pin 2: 50 ms on, 500 ms off. */
    private const OPEN_DRAWER = "\x1Bp\x00\x19\xFA";

    public static function enabled(): bool
    {
        return ShopSettings::get('printer_enabled') === '1' && self::validHost(ShopSettings::get('printer_host'));
    }

    /**
     * Only a private address is accepted, so the server can never be pointed at a machine outside the shop.
     */
    public static function validHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && ShopNetwork::isLanHost($host);
    }

    /**
     * Open the cash drawer and/or print one document. The drawer goes first: it must open even when paper has run out.
     *
     * @throws PrinterException
     */
    public function send(bool $openDrawer, ?string $document): void
    {
        $host = ShopSettings::get('printer_host');
        if (! self::validHost($host)) {
            throw new PrinterException('Chưa nhập địa chỉ máy in trong Cấu hình quán.');
        }
        $socket = $this->connect($host, ShopSettings::int('printer_port') ?: 9100);
        try {
            if ($openDrawer) {
                $this->write($socket, self::OPEN_DRAWER);
            }
            if ($document !== null) {
                $this->assertReady($socket);
                $this->write($socket, $document);
            }
            $this->finish($socket);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @return resource
     */
    private function connect(string $host, int $port)
    {
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errorCode, $errorMessage, self::CONNECT_SECONDS);
        if ($socket === false) {
            throw new PrinterException("Không kết nối được máy in {$host}. Kiểm tra máy in đã bật và dây mạng đã cắm.");
        }
        stream_set_blocking($socket, false);

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private function write($socket, string $data): void
    {
        $length = strlen($data);
        for ($sent = 0; $sent < $length; $sent += $written) {
            // A printer that is out of paper stops reading: wait a few seconds for room, never forever.
            $none = null;
            $ready = [$socket];
            $written = @stream_select($none, $ready, $none, self::WRITE_SECONDS) ? @fwrite($socket, substr($data, $sent, 8192)) : false;
            if ($written === false || $written === 0) {
                throw new PrinterException('Máy in ngừng nhận dữ liệu giữa chừng. Kiểm tra giấy và nắp máy in rồi in lại.');
            }
        }
    }

    /**
     * Say nothing more is coming and read away late answers: closing with unread data would cut off the print.
     *
     * @param  resource  $socket
     */
    private function finish($socket): void
    {
        stream_socket_shutdown($socket, STREAM_SHUT_WR);
        $none = null;
        $read = [$socket];
        while (@stream_select($read, $none, $none, 0, self::STATUS_MICROSECONDS)) {
            if ((string) fread($socket, 256) === '') {
                return;
            }
            $read = [$socket];
        }
    }

    /**
     * Ask for the offline cause and the paper sensor (DLE EOT 2 and 4). Printers that never answer are assumed ready.
     *
     * @param  resource  $socket
     */
    private function assertReady($socket): void
    {
        $offline = $this->status($socket, 2);
        if ($offline === null) {
            return;
        }
        if (($offline & 0x04) !== 0) {
            throw new PrinterException('Nắp máy in đang mở. Đóng nắp rồi in lại.');
        }
        $paper = $this->status($socket, 4);
        if (($offline & 0x20) !== 0 || ($paper !== null && ($paper & 0x60) !== 0)) {
            throw new PrinterException('Máy in hết giấy. Thay giấy rồi in lại.');
        }
    }

    /**
     * @param  resource  $socket
     */
    private function status($socket, int $kind): ?int
    {
        $this->write($socket, "\x10\x04".chr($kind));
        $read = [$socket];
        $none = null;
        if (! @stream_select($read, $none, $none, 0, self::STATUS_MICROSECONDS)) {
            return null;
        }
        $answer = (string) fread($socket, 1);
        // Every genuine status byte has bits 1 and 4 set and bits 0 and 7 clear.
        if ($answer === '' || (ord($answer) & 0x93) !== 0x12) {
            return null;
        }

        return ord($answer);
    }
}
