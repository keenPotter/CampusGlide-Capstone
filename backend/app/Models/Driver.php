<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * A driver profile: the fleet details of a Driver account (license, address, on-leave flag).
 * The driver's name, contact number and active state are stored once, on the linked user
 * account, and read here through accessors.
 */
class Driver extends Model
{
    protected $fillable = [
        'license_number',
        'license_expiry_date',
        'address',
        // Set by hand when the driver is on leave; trips do not change it.
        'is_available',
    ];

    protected function casts(): array
    {
        return [
            'license_expiry_date' => 'date:Y-m-d',
            'is_available' => 'boolean',
        ];
    }

    public function user()
    {
        return $this->hasOne(User::class, 'driver_id');
    }

    protected function firstName(): Attribute
    {
        return Attribute::make(get: fn () => $this->user?->first_name);
    }

    protected function lastName(): Attribute
    {
        return Attribute::make(get: fn () => $this->user?->last_name);
    }

    // "First Last". Used by the allocation module instead of rebuilding the name in many places.
    protected function fullName(): Attribute
    {
        return Attribute::make(get: fn () => trim("{$this->first_name} {$this->last_name}"));
    }

    protected function contactNumber(): Attribute
    {
        return Attribute::make(get: fn () => $this->user?->phone_number);
    }

    /** A driver can be assigned only while their Driver account is active. */
    protected function isActive(): Attribute
    {
        return Attribute::make(get: fn () => (bool) $this->user?->is_active);
    }

    /** Drivers whose Driver account is active. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereHas('user', fn (Builder $user) => $user->where('is_active', true));
    }

    /** Orders by the account's last and first name. */
    public function scopeOrderByName(Builder $query): Builder
    {
        return $query
            ->select('drivers.*')
            ->leftJoin('users as driver_accounts', 'driver_accounts.driver_id', '=', 'drivers.id')
            ->orderBy('driver_accounts.last_name')
            ->orderBy('driver_accounts.first_name');
    }

    /** Matches a search term against the driver's name or contact number. */
    public function scopeMatching(Builder $query, string $pattern): Builder
    {
        return $query->whereHas('user', fn (Builder $user) => $user
            ->where('first_name', 'like', $pattern)
            ->orWhere('last_name', 'like', $pattern)
            ->orWhere('phone_number', 'like', $pattern));
    }
}
