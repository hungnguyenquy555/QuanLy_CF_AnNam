<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * New accounts can sign in until the owner locks them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'active' => true,
    ];

    /**
     * Kept in lower case, the way sign-in and "forgotten password" look an account up.
     *
     * @return Attribute<string, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $email): ?string => $email === null ? null : Str::lower(trim($email)));
    }

    /**
     * Address of the signed-in person's own photo, or null without one. It changes with every new photo, so browsers
     * may keep the picture.
     */
    public function ownAvatarUrl(): ?string
    {
        if (! $this->avatar_path || ! Storage::disk('local')->exists($this->avatar_path)) {
            return null;
        }

        return route('f01.profile.avatar', ['v' => substr(md5($this->avatar_path), 0, 12)]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_email_verified_at' => 'datetime',
        ];
    }
}
