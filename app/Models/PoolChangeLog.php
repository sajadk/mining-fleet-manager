<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only audit record of a pool URL change.
 *
 * The model refuses updates and deletes so application code cannot rewrite
 * history by accident. In production the DB user should also lack
 * UPDATE/DELETE on this table (see README), so this is not the only guard.
 */
class PoolChangeLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'miner_id',
        'user_id',
        'old_pool_url',
        'new_pool_url',
        'ip_address',
        'user_agent',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit log entries cannot be deleted.'));
    }

    /** @return BelongsTo<Miner, $this> */
    public function miner(): BelongsTo
    {
        return $this->belongsTo(Miner::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
