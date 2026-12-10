<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    // Account role identifiers used by authentication and route authorization.
    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_ADMINISTRATOR = 'administrator';
    public const ROLE_FACULTY = 'faculty';
    public const ROLE_STAFF = 'staff';
    public const ROLE_DRIVER = 'driver';

    /** Usernames such as "tony.basatan": lowercase letters and digits joined by single . _ or - */
    public const USERNAME_PATTERN = '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/';

    protected $fillable = [
        'username',
        'password',
        'first_name',
        'last_name',
        'position',
        'phone_number',
        'role',
        'driver_id',
        'is_active',
        'deletion_requested_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'password' => 'hashed',
            'deletion_requested_at' => 'datetime',
        ];
    }

    // "First Last". Added because many resources repeated the same code.
    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->last_name}"),
        );
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function scopeActiveAdministrators(Builder $query): Builder
    {
        return $query
            ->where('role', self::ROLE_ADMINISTRATOR)
            ->where('is_active', true);
    }

    public function vehicleRequests()
    {
        return $this->hasMany(VehicleRequest::class, 'requester_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }
}