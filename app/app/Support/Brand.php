<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The shop's own look, chosen on the settings page: short name, logo, browser icon and colours.
 *
 * Until the owner chooses something, every page keeps the look its stylesheet already has. The owner picks one main
 * colour; the darker and lighter shades of buttons, links and menus are worked out from it.
 */
class Brand
{
    public const DEFAULT_LOGO = 'logo-mac-dinh.svg';

    public const DEFAULT_COLOR = '#7a4428';

    public const DEFAULT_ACCENT = '#e09a3e';

    /**
     * WCAG AA for normal text: buttons put white text on the main colour.
     */
    private const MIN_CONTRAST = 4.5;

    public static function name(): string
    {
        return ShopSettings::get('shop_name');
    }

    /**
     * The name for narrow places such as the side menu.
     */
    public static function shortName(): string
    {
        return ShopSettings::get('brand_short_name') ?: self::name();
    }

    public static function logoUrl(): string
    {
        return asset(ShopSettings::get('brand_logo') ?: self::DEFAULT_LOGO);
    }

    /**
     * The logo for dark backgrounds such as the website's header: a light picture with a clear background, if the shop has one.
     */
    public static function lightLogoUrl(): string
    {
        return ($light = ShopSettings::get('brand_logo_light')) !== '' ? asset($light) : self::logoUrl();
    }

    /**
     * The shop's name in two parts for the website's wordmark: "Quán Mẫu Café" becomes "Quán Mẫu" above a small "Café".
     *
     * @return array{0: string, 1: string|null}
     */
    public static function nameParts(): array
    {
        return preg_match('/^(\S.*?)\s+(cà phê|café|cafe|coffee|trà|tea|bistro|bakery)$/iu', trim(self::name()), $parts) === 1
            ? [$parts[1], $parts[2]]
            : [self::name(), null];
    }

    public static function faviconUrl(): string
    {
        return asset(ShopSettings::get('brand_favicon') ?: ShopSettings::get('brand_logo') ?: self::DEFAULT_LOGO);
    }

    public static function color(): string
    {
        return self::hex(ShopSettings::get('brand_color')) ?? self::DEFAULT_COLOR;
    }

    public static function accent(): string
    {
        return self::hex(ShopSettings::get('brand_accent')) ?? self::DEFAULT_ACCENT;
    }

    public static function hasOwnColors(): bool
    {
        return self::hex(ShopSettings::get('brand_color')) !== null || self::hex(ShopSettings::get('brand_accent')) !== null;
    }

    public static function isCustomized(): bool
    {
        return self::hasOwnColors() || ShopSettings::get('brand_logo') !== '';
    }

    /**
     * The darker shade of the main colour, for hover states and gradients.
     */
    public static function darkColor(): string
    {
        return self::color() === self::DEFAULT_COLOR ? '#5e321c' : self::mix(self::color(), '#000000', .25);
    }

    /**
     * Colour of the phone's address bar on guest pages; $default is the one the page had before.
     */
    public static function barColor(string $default): string
    {
        return self::hasOwnColors() ? self::nightColor() : $default;
    }

    /**
     * CSS variables that override the ones in cafe-metis.css, site.css and guest-app.css; empty when no colour was chosen.
     */
    public static function css(): string
    {
        if (! self::hasOwnColors()) {
            return '';
        }
        $color = self::color();
        $dark = self::darkColor();
        $soft = self::mix($color, '#ffffff', .88);
        $night = self::nightColor();
        $accent = self::accent();
        // On the dark theme the main colour becomes text and links, so it is lightened until it can be read there.
        $light = $color;
        for ($step = 1; $step <= 9 && self::contrast($light, '#1e1a17') < self::MIN_CONTRAST + 1; $step++) {
            $light = self::mix($color, '#ffffff', $step / 10);
        }

        return ':root,[data-bs-theme="light"]{'.self::declarations([
            '--brand' => $color, '--brand-dark' => $dark, '--brand-soft' => $soft, '--accent' => $accent, '--brand-night' => $night,
            '--bs-primary-rgb' => self::rgb($color), '--bs-primary-border-subtle' => self::mix($color, '#ffffff', .7),
            '--bs-link-color-rgb' => self::rgb($color), '--bs-link-hover-color-rgb' => self::rgb($dark),
            '--bs-focus-ring-color' => 'rgba('.self::rgb($color).', .2)',
            '--s-espresso' => $night, '--s-brown' => $color, '--s-accent' => $color, '--s-sand' => $soft,
            '--s-caramel' => $accent, '--s-caramel-dark' => self::readableOnWhite($accent),
            '--g-espresso' => $night, '--g-brown' => $color, '--g-brown-dark' => $dark, '--g-caramel' => $accent,
        ]).'}[data-bs-theme="dark"]{'.self::declarations([
            '--brand' => $light, '--brand-dark' => self::mix($light, '#ffffff', .25), '--brand-soft' => 'rgba('.self::rgb($light).', .14)',
            '--bs-primary-rgb' => self::rgb($light), '--bs-primary-border-subtle' => self::mix($light, '#000000', .5),
            '--bs-link-color-rgb' => self::rgb($light), '--bs-link-hover-color-rgb' => self::rgb(self::mix($light, '#ffffff', .25)),
        ]).'}';
    }

    /**
     * Whether white text on this colour can be read.
     */
    public static function carriesWhiteText(string $color): bool
    {
        return self::contrast($color, '#ffffff') >= self::MIN_CONTRAST;
    }

    /**
     * The colour itself, or the nearest darker shade that can be read next to white.
     */
    public static function readableOnWhite(string $color): string
    {
        $shade = $color;
        for ($step = 1; $step <= 19 && ! self::carriesWhiteText($shade); $step++) {
            $shade = self::mix($color, '#000000', $step / 20);
        }

        return $shade;
    }

    /**
     * Store an uploaded picture and return the path to save in the settings.
     */
    public static function store(UploadedFile $file): string
    {
        return 'storage/'.Storage::disk('public')->putFile('brand', $file);
    }

    /**
     * Delete a picture uploaded earlier; the bundled default logo is never deleted.
     */
    public static function forget(string $path): void
    {
        if (str_starts_with($path, 'storage/brand/')) {
            Storage::disk('public')->delete(substr($path, strlen('storage/')));
        }
    }

    /**
     * The almost black shade behind the side menu and the website header.
     */
    private static function nightColor(): string
    {
        return self::mix(self::color(), '#0b0b0b', .66);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private static function declarations(array $variables): string
    {
        return implode(';', array_map(fn (string $name, string $value): string => $name.':'.$value, array_keys($variables), $variables));
    }

    /**
     * The colour in lower case, or null when the text is not a #rrggbb colour.
     */
    private static function hex(string $value): ?string
    {
        return preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? strtolower($value) : null;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function channels(string $hex): array
    {
        return array_map(hexdec(...), str_split(substr($hex, 1), 2));
    }

    private static function rgb(string $hex): string
    {
        return implode(', ', self::channels($hex));
    }

    private static function mix(string $from, string $to, float $share): string
    {
        [$a, $b] = [self::channels($from), self::channels($to)];

        return '#'.implode('', array_map(fn (int $i): string => sprintf('%02x', (int) round($a[$i] + ($b[$i] - $a[$i]) * $share)), [0, 1, 2]));
    }

    private static function contrast(string $first, string $second): float
    {
        $lights = array_map(function (string $hex): float {
            [$r, $g, $b] = array_map(function (int $channel): float {
                $part = $channel / 255;

                return $part <= .04045 ? $part / 12.92 : (($part + .055) / 1.055) ** 2.4;
            }, self::channels($hex));

            return .2126 * $r + .7152 * $g + .0722 * $b;
        }, [$first, $second]);

        return (max($lights) + .05) / (min($lights) + .05);
    }
}
