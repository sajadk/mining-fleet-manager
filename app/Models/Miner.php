<?php

namespace App\Models;

use Database\Factories\MinerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Miner extends Model
{
    /** @use HasFactory<MinerFactory> */
    use HasFactory;

    /**
     * user_id is deliberately NOT fillable: ownership is set server-side
     * from the authenticated user, never from request input.
     */
    protected $fillable = [
        'name',
        'ip_address',
        'pool_url',
        'worker_name',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PoolChangeLog, $this> */
    public function poolChanges(): HasMany
    {
        return $this->hasMany(PoolChangeLog::class);
    }
}
