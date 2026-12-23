<?php

namespace App\Notifications;

use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email with a single-use link to choose a new website password.
 */
class CustomerResetPassword extends Notification
{
    public function __construct(#[\SensitiveParameter] public string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The shop's own address, never the one in the request: anyone can ask for a reset under a made-up host name.
        $url = ShopNetwork::url(route('customer.password.reset', ['token' => $this->token, 'email' => $notifiable->email], false));
        $minutes = (int) config('auth.passwords.customers.expire', 30);
        $shop = ShopSettings::get('shop_name');

        return (new MailMessage)
            ->subject('Đặt lại mật khẩu · '.$shop)
            ->greeting('Xin chào '.$notifiable->name.',')
            ->line('Bạn (hoặc ai đó) vừa yêu cầu đặt lại mật khẩu tài khoản khách hàng.')
            ->action('Đặt mật khẩu mới', $url)
            ->line('Liên kết chỉ dùng được một lần và hết hạn sau '.$minutes.' phút. Nếu bạn không yêu cầu, hãy bỏ qua email này.')
            ->salutation('Trân trọng, '.$shop);
    }
}
