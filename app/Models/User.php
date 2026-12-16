<?php

namespace App\Models;

use App\Notifications\VerifyEmailAddress;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
    * Guard name for spatie/laravel-permission
    * Must match 'web' in Role::firstOrCreate(['guard_name' => 'web'])
    */
    protected $guard_name = 'web';
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable =
     [ 
        'name', 
        'email', 
        'phone', 
        'password', 
        'avatar', 
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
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
            'is_active' => 'boolean',
            'telegram_linked_at' => 'datetime',
        ];
    }

    /**
     * Find an account by email, whatever the letter case ("Sam@x.com" = "sam@x.com";
     * PostgreSQL compares exactly). The exact spelling wins if old data has both.
     */
    public static function findByEmail(string $email): ?self
    {
        return static::where('email', $email)->first()
            ?? static::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->orderBy('id')->first();
    }

    /** Saved delivery addresses, default first. */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class)->orderByDesc('is_default')->orderBy('id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** The "confirm your email" message: queued, the link opens the React page. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailAddress());
    }

    /** Products this user marked with the heart. Pivot table: favorites */
    public function favoriteProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'favorites')->withTimestamps();
    }
}
