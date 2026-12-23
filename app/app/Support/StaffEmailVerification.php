<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Email verification for staff accounts: a signed, expiring link sent through the shop mailbox.
 */
class StaffEmailVerification
{
    public const LINK_HOURS = 48;

    /**
     * Ties the link to the current email, so a link sent before an email change stops working.
     */
    public static function hashFor(User $user): string
    {
        return sha1(strtolower((string) $user->email));
    }

    /**
     * A link that also opens on a phone on the shop network. The signature covers only the path,
     * so it stays valid whichever address of this server the phone uses.
     */
    public static function link(User $user): string
    {
        $path = URL::temporarySignedRoute(
            'account.verify-email',
            now()->addHours(self::LINK_HOURS),
            ['id' => $user->id, 'hash' => self::hashFor($user)],
            absolute: false,
        );

        return ShopNetwork::url($path);
    }

    public static function send(User $user): bool
    {
        $shop = ShopSettings::get('shop_name') ?: 'An Nam Café';
        $hours = self::LINK_HOURS;

        return ShopMailbox::sendText(
            (string) $user->email,
            "Xác thực email tài khoản {$shop}",
            "Chào {$user->name},\n\nBấm vào link dưới đây để xác thực email tài khoản {$shop} của bạn:\n".self::link($user)
                ."\n\nLink có hiệu lực {$hours} giờ. Nếu bạn không làm việc tại {$shop}, hãy bỏ qua thư này."
        );
    }

    /**
     * Whether the owner requires staff to verify their email before signing in, and sending is possible.
     */
    public static function required(): bool
    {
        return ShopSettings::get('require_staff_email_verification') === '1' && ShopMailbox::configured();
    }
}
