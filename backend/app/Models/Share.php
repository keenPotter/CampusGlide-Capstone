<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

abstract class Share extends Model
{
    protected $table = 'shares';

    protected static function booted(): void
    {
        $shareType = static::TYPE;

        static::addGlobalScope('share_type', function (Builder $query) use ($shareType): void {
            $query->where($query->getModel()->qualifyColumn('share_type'), $shareType);
        });

        static::creating(function (self $share) use ($shareType): void {
            $share->share_type = $shareType;
        });
    }

    public const TYPE = '';

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
