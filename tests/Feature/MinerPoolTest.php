<?php

use App\Models\Miner;
use App\Models\PoolChangeLog;
use App\Models\User;
use App\Providers\RateLimitServiceProvider;
use Inertia\Testing\AssertableInertia as Assert;

const OLD_POOL = 'stratum+tcp://pool.example.com:3333';
const NEW_POOL = 'stratum+ssl://btc.pool.example.com:443';

// --- Ownership --------------------------------------------------------------

it('forbids changing the pool of another user\'s miner', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();
    $miner = Miner::factory()->for($owner)->create(['pool_url' => OLD_POOL]);

    $this->actingAs($attacker)
        ->patch(route('miners.pool.update', $miner), ['pool_url' => 'stratum+tcp://attacker.example.net:3333'])
        ->assertForbidden();

    expect($miner->fresh()->pool_url)->toBe(OLD_POOL)
        ->and(PoolChangeLog::count())->toBe(0);
});

it('returns 403 before validation, so invalid input does not reveal anything', function () {
    $miner = Miner::factory()->create();

    $this->actingAs(User::factory()->create())
        ->patch(route('miners.pool.update', $miner), ['pool_url' => 'not-a-url'])
        ->assertForbidden();
});

it('redirects guests to login', function () {
    $miner = Miner::factory()->create();

    $this->patch(route('miners.pool.update', $miner), ['pool_url' => NEW_POOL])
        ->assertRedirect(route('login'));
});

it('only lists the current user\'s miners', function () {
    $user = User::factory()->create();
    Miner::factory()->for($user)->create();
    Miner::factory()->create(); // someone else's

    $this->withoutVite()->actingAs($user)
        ->get(route('miners.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('miners/Index')->has('miners', 1));
});

// --- Happy path + audit -----------------------------------------------------

it('lets an owner change the pool and writes an audit row', function () {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create(['pool_url' => OLD_POOL]);

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'PestTest/1.0')
        ->patch(route('miners.pool.update', $miner), ['pool_url' => NEW_POOL])
        ->assertRedirect(route('miners.index'));

    expect($miner->fresh()->pool_url)->toBe(NEW_POOL);

    $log = PoolChangeLog::sole();
    expect($log->user_id)->toBe($user->id)
        ->and($log->miner_id)->toBe($miner->id)
        ->and($log->old_pool_url)->toBe(OLD_POOL)
        ->and($log->new_pool_url)->toBe(NEW_POOL)
        ->and($log->ip_address)->toBe('203.0.113.7')
        ->and($log->user_agent)->toBe('PestTest/1.0')
        ->and($log->created_at)->not->toBeNull();
});

it('does not write an audit row when the pool URL is unchanged', function () {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create(['pool_url' => OLD_POOL]);

    $this->actingAs($user)->patch(route('miners.pool.update', $miner), ['pool_url' => OLD_POOL]);

    expect(PoolChangeLog::count())->toBe(0);
});

it('keeps audit rows immutable', function () {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create(['pool_url' => OLD_POOL]);
    $this->actingAs($user)->patch(route('miners.pool.update', $miner), ['pool_url' => NEW_POOL]);

    $log = PoolChangeLog::sole();

    expect(fn () => $log->update(['new_pool_url' => 'stratum+tcp://forged.example.com:1']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
});

// --- Validation -------------------------------------------------------------

it('rejects pool URLs that are not stratum+tcp or stratum+ssl', function (string $badUrl) {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create(['pool_url' => OLD_POOL]);

    $this->actingAs($user)
        ->patch(route('miners.pool.update', $miner), ['pool_url' => $badUrl])
        ->assertSessionHasErrors('pool_url');

    expect($miner->fresh()->pool_url)->toBe(OLD_POOL);
})->with([
    'http scheme' => 'http://pool.example.com:3333',
    'unknown stratum transport' => 'stratum+udp://pool.example.com:3333',
    'missing port' => 'stratum+tcp://pool.example.com',
    'credentials in URL' => 'stratum+tcp://user:pass@pool.example.com:3333',
    'path/query' => 'stratum+tcp://pool.example.com:3333/x?y=1',
    'port out of range' => 'stratum+tcp://pool.example.com:70000',
    'empty' => '',
]);

it('accepts valid stratum URLs', function (string $goodUrl) {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create(['pool_url' => OLD_POOL]);

    $this->actingAs($user)
        ->patch(route('miners.pool.update', $miner), ['pool_url' => $goodUrl])
        ->assertSessionHasNoErrors();

    expect($miner->fresh()->pool_url)->toBe($goodUrl);
})->with([
    'tcp + hostname' => 'stratum+tcp://eu.pool.example.com:3333',
    'ssl + hostname' => 'stratum+ssl://btc.pool.example.com:443',
    'tcp + IPv4' => 'stratum+tcp://10.0.0.5:3333',
]);

it('creates a miner owned by the current user, ignoring any user_id in the input', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($user)->post(route('miners.store'), [
        'name' => 'Rig 1',
        'ip_address' => '192.168.1.20',
        'pool_url' => OLD_POOL,
        'worker_name' => 'acct.rig01',
        'user_id' => $other->id,
    ])->assertRedirect(route('miners.index'));

    expect(Miner::sole()->user_id)->toBe($user->id);
});

// --- Rate limiting ----------------------------------------------------------

it('rate-limits pool changes per user', function () {
    $user = User::factory()->create();
    $miner = Miner::factory()->for($user)->create();
    $limit = RateLimitServiceProvider::POOL_UPDATES_PER_MINUTE;

    foreach (range(1, $limit) as $i) {
        $this->actingAs($user)
            ->patch(route('miners.pool.update', $miner), ['pool_url' => "stratum+tcp://pool{$i}.example.com:3333"])
            ->assertRedirect();
    }

    $this->actingAs($user)
        ->patch(route('miners.pool.update', $miner), ['pool_url' => NEW_POOL])
        ->assertTooManyRequests();

    expect(PoolChangeLog::count())->toBe($limit);
});
