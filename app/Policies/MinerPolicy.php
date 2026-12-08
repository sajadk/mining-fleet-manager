<?php

namespace App\Policies;

use App\Models\Miner;
use App\Models\User;

class MinerPolicy
{
    /**
     * Only the owner may change a miner (including its pool URL).
     * Auto-discovered by Laravel: App\Models\Miner -> App\Policies\MinerPolicy.
     */
    public function update(User $user, Miner $miner): bool
    {
        return $miner->user_id === $user->id;
    }
}
