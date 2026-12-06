<?php

namespace App\Models;

use App\Notifications\CustomerResetPassword;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A guest account on the public website (SRS A08). Separate from staff users and their roles: it signs in with
 * the "customer" guard and never passes the staff "web" guard.
 */
#[Fillable(['name', 'email', 'phone', 'password', 'marketing_email', 'marketing_sms', 'marketing_consent_at', 'terms_accepted_at'])]
#[Hidden(['password', 'remember_token'])]
class Customer extends Authenticatable
{
    use Notifiable;

    /**
     * Marketing messages stay off until the customer says yes (SRS A08.19).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'marketing_email' => false,
        'marketing_sms' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'marketing_email' => 'boolean',
            'marketing_sms' => 'boolean',
            'marketing_consent_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'email_verification_sent_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
        ];
    }

    /**
     * A website account cannot be locked the way a staff account can: it is active for as long as it exists.
     * EnsureUserIsActive reads `active` from the request's default guard, which is this customer on the
     * account pages, so this must answer true or the customer would be signed out there.
     */
    protected function active(): Attribute
    {
        return Attribute::get(fn (): bool => true);
    }

    /**
     * Send the one-time password reset link to the customer's own email.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new CustomerResetPassword($token));
    }
}
