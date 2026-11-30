<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * password_card is NOT here on purpose: it is only ever set with forceFill()
     * by the code that creates or changes an Employee's password.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * password_card is hidden so it can never travel through auth.user (HandleInertiaRequests)
     * or any other toArray() / toJson(). Only the login page controller reads it, by hand.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'password_card',
        'remember_token',
    ];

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
            // Stored encrypted (APP_KEY), read back as the plain text. Used only by the login page card.
            'password_card' => 'encrypted',
        ];
    }

    /** Same rule as everywhere else: the role is compared in lower case. */
    public function isEmployee(): bool
    {
        return strtolower((string) $this->role) === 'employee';
    }
}
