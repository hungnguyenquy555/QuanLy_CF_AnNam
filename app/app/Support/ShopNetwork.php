<?php

namespace App\Support;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\Request;

/**
 * Decides which address phones should open for table QR codes and staff links.
 *
 * Order: the address the owner typed on the settings page, then APP_URL when it is a real domain, then this machine's
 * LAN IP while the app runs locally (so a phone on the shop Wi-Fi can open it), and finally APP_URL as it is.
 */
class ShopNetwork
{
    public const SOURCE_CUSTOM = 'custom';

    public const SOURCE_DOMAIN = 'domain';

    public const SOURCE_LAN_IP = 'lan_ip';

    public const SOURCE_APP_URL = 'app_url';

    /**
     * The base address used for guest QR codes and staff links, with where it came from.
     *
     * @return array{url: string, source: string, reachable: bool}
     */
    public static function guestBase(): array
    {
        $settings = ShopSettings::all();
        if ($settings['qr_base_mode'] === 'custom' && $settings['qr_base_url'] !== '') {
            $url = rtrim($settings['qr_base_url'], '/');

            return ['url' => $url, 'source' => self::SOURCE_CUSTOM, 'reachable' => ! self::isLoopback(self::host($url))];
        }

        $appUrl = self::appUrl();
        $appHost = self::host($appUrl);
        if (! self::isLoopback($appHost) && ! self::isLanHost($appHost)) {
            return ['url' => $appUrl, 'source' => self::SOURCE_DOMAIN, 'reachable' => true];
        }

        $lanIp = self::lanIp();
        if ($lanIp !== null) {
            return ['url' => self::urlFor($lanIp), 'source' => self::SOURCE_LAN_IP, 'reachable' => true];
        }

        return ['url' => $appUrl, 'source' => self::SOURCE_APP_URL, 'reachable' => ! self::isLoopback($appHost)];
    }

    /**
     * Absolute link built on the guest base address, e.g. url('/qr/abc') for a table card.
     */
    public static function url(string $path): string
    {
        return self::guestBase()['url'].'/'.ltrim($path, '/');
    }

    /**
     * This machine's address on the shop network: the one scripts/start-lan.sh saved, else one detected here.
     */
    public static function lanIp(): ?string
    {
        $saved = trim((string) config('app.lan_ip'));
        if ($saved !== '' && self::isLanHost($saved)) {
            return $saved;
        }

        return self::detectedIp();
    }

    /**
     * LAN address found by asking the operating system which interface reaches the private network.
     * Inside Docker this would only be the container's own address, so nothing is detected there.
     */
    public static function detectedIp(): ?string
    {
        if (self::inDocker()) {
            return null;
        }

        return once(function (): ?string {
            $socket = @stream_socket_client('udp://10.255.255.255:1', $errorCode, $errorMessage, 1);
            if ($socket === false) {
                return null;
            }
            $name = (string) stream_socket_get_name($socket, false);
            fclose($socket);
            $ip = substr($name, 0, (int) strrpos($name, ':'));

            return self::isLanHost($ip) ? $ip : null;
        });
    }

    public static function inDocker(): bool
    {
        return is_file('/.dockerenv');
    }

    /**
     * Port phones use to reach the app. Run straight on this machine, it is the port the server is serving this page
     * on (chay-web.ps1 serves 8001 while APP_URL may say 8000). Inside Docker the container port differs from the one
     * published on the machine, so APP_URL's port is used there, as it is outside a web request.
     */
    public static function port(): int
    {
        if (! app()->runningInConsole() && ! self::inDocker()) {
            $port = (int) request()->getPort();
            if ($port > 0) {
                return $port;
            }
        }

        return (int) (parse_url(self::appUrl(), PHP_URL_PORT) ?: 80);
    }

    public static function appUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /**
     * The address this page was opened on, offered as a suggestion when it is a LAN address phones can reach.
     *
     * @return array{url: string, host: string, is_lan: bool}
     */
    public static function current(Request $request): array
    {
        $host = $request->getHost();

        return ['url' => rtrim($request->getSchemeAndHttpHost(), '/'), 'host' => $host, 'is_lan' => self::isLanHost($host)];
    }

    public static function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['', 'localhost', '::1', '0.0.0.0'], true) || str_starts_with($host, '127.') || str_ends_with($host, '.localhost');
    }

    /**
     * Private IPv4 address or a .local name: reachable from phones on the same Wi-Fi, not from the internet.
     */
    public static function isLanHost(string $host): bool
    {
        if (str_ends_with(strtolower($host), '.local')) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && ! self::isLoopback($host)
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false;
    }

    /**
     * A small QR code image (SVG markup) for the given link.
     */
    public static function qrSvg(string $data): string
    {
        return (new SvgWriter)->write(new QrCode(data: $data, size: 220, margin: 8))->getString();
    }

    private static function urlFor(string $host): string
    {
        $port = self::port();

        return 'http://'.$host.($port === 80 ? '' : ':'.$port);
    }

    private static function host(string $url): string
    {
        return (string) parse_url($url, PHP_URL_HOST);
    }
}
