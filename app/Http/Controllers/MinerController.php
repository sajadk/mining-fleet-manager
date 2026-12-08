<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMinerRequest;
use App\Http\Requests\UpdateMinerPoolRequest;
use App\Models\Miner;
use App\Models\PoolChangeLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MinerController extends Controller
{
    /** Audit times are stored in UTC and shown in Dubai time (UTC+4, no DST). */
    private const DISPLAY_TIMEZONE = 'Asia/Dubai';

    public function index(Request $request): Response
    {
        $miners = Miner::query()
            ->whereBelongsTo($request->user())
            ->with(['poolChanges' => fn ($q) => $q->latest('created_at')->latest('id')->limit(5)])
            ->orderBy('name')
            ->get();

        return Inertia::render('miners/Index', [
            'miners' => $miners->map(fn (Miner $miner) => [
                'id' => $miner->id,
                'name' => $miner->name,
                'ip_address' => $miner->ip_address,
                'pool_url' => $miner->pool_url,
                'worker_name' => $miner->worker_name,
                'pool_changes' => $miner->poolChanges->map(fn (PoolChangeLog $log) => [
                    'id' => $log->id,
                    'old_pool_url' => $log->old_pool_url,
                    'new_pool_url' => $log->new_pool_url,
                    'ip_address' => $log->ip_address,
                    'changed_at' => $log->created_at->timezone(self::DISPLAY_TIMEZONE)->format('d M Y, H:i').' GST',
                ]),
            ]),
        ]);
    }

    public function store(StoreMinerRequest $request): RedirectResponse
    {
        $miner = new Miner($request->validated());
        $miner->user()->associate($request->user()); // owner comes from the session, never from input
        $miner->save();

        return to_route('miners.index');
    }

    /**
     * Ownership: UpdateMinerPoolRequest::authorize() -> MinerPolicy::update (403).
     * Rate limit: "pool-updates" limiter on the route (429).
     * Audit:      one immutable row per actual change, written in the same
     *             transaction as the update so neither can exist without the other.
     */
    public function updatePool(UpdateMinerPoolRequest $request, Miner $miner): RedirectResponse
    {
        $newPoolUrl = $request->validated('pool_url');

        DB::transaction(function () use ($request, $miner, $newPoolUrl) {
            // Lock the row so two concurrent changes can't both record the same "old" value.
            $locked = Miner::query()->whereKey($miner->getKey())->lockForUpdate()->firstOrFail();
            $oldPoolUrl = $locked->pool_url;

            if ($oldPoolUrl === $newPoolUrl) {
                return; // no-op: nothing changed, nothing to audit
            }

            $locked->update(['pool_url' => $newPoolUrl]);

            PoolChangeLog::create([
                'miner_id' => $locked->id,
                'user_id' => $request->user()->id,
                'old_pool_url' => $oldPoolUrl,
                'new_pool_url' => $newPoolUrl,
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);
        });

        return to_route('miners.index');
    }
}
