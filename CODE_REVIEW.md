# Part 2: Code review

## `updatePool()`

| #   | Problem                                                                                                               | Impact                                                                                                                                                                                |
| --- | --------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | **No authorisation check.** Any logged-in user can change any miner by changing the ID (IDOR).                        | Critical. An attacker points other people's miners at their own pool and collects the hash rate. In this domain that's direct theft.                                                  |
| 2   | `Miner::find()` returns `null` for an unknown ID, then `->pool_url` on `null` throws.                                 | A 500 error instead of a 404. With `APP_DEBUG=true` it also leaks a stack trace. It also lets someone probe which IDs exist.                                                          |
| 3   | **No validation.** `pool_url` can be any string, any scheme, or missing.                                              | Junk or hostile values get stored (`javascript:`, `http://`, 10 KB strings). If the field is missing, the column is set to `null`, which either wipes the value or causes a DB error. |
| 4   | `$request->pool_url` reads **any** input source (body _and_ query string), unvalidated.                               | It bypasses the validated-data boundary. Values can come from the URL and end up in logs or referrers.                                                                                |
| 5   | `$miner->worker` doesn't match the spec field `worker_name`.                                                          | Either an "unknown column" SQL error on every call, or a write to a different column than intended.                                                                                   |
| 6   | It also overwrites the worker name although the endpoint is for the pool. If `worker` isn't sent, it's set to `null`. | Unexpected side effects. A pool change silently erases the worker name.                                                                                                               |
| 7   | **No audit log.**                                                                                                     | No record of who redirected a miner, from where, or what the old value was. That's required, and it's essential when investigating hash-rate theft.                                   |
| 8   | **No rate limiting** (nothing on the method or, presumably, the route).                                               | Lets an attacker hit many miner IDs quickly (combined with #1), or flip pools back and forth.                                                                                         |
| 9   | No transaction or locking around read → write (→ audit).                                                              | Two concurrent changes can record the wrong "old" value, or the update can succeed while the audit write fails.                                                                       |
| 10  | No change detection. Saving an identical value is treated as a change.                                                | Audit noise, once an audit log exists.                                                                                                                                                |
| 11  | `$minerId` is untyped, and there are no return types. `back()` depends on the `Referer` header.                       | Minor: weaker static analysis, and an odd redirect when there's no referer.                                                                                                           |

## `avatar()`

| #   | Problem                                                                                    | Impact                                                                                                                                                                                                                                                     |
| --- | ------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | **The client controls the filename and extension**, and the file is saved under `public/`. | Critical: remote code execution. Uploading `shell.php` gives `https://site/uploads/shell.php`, which Nginx/Apache hands to PHP.                                                                                                                            |
| 2   | **No validation at all**: type, size and dimensions are unchecked.                         | Any file type, including `.php`, `.phtml`, `.phar`, `.htaccess` (on Apache it can make the whole folder executable), and `.html`/`.svg` (stored XSS on the app's own domain, which allows session riding). There's no size cap, so the disk can be filled. |
| 3   | Even a "real" `.jpg` stored in the web root is risky.                                      | A polyglot (a valid JPEG with PHP appended or in EXIF) can run if the server is ever misconfigured (`cgi.fix_pathinfo`, Apache `AddHandler` matching `x.php.jpg`). Old PHP-FPM setups also allowed `/uploads/a.jpg/x.php` path tricks.                     |
| 4   | The original name is used as is, so files collide.                                         | User B uploading `me.jpg` overwrites user A's `me.jpg`. Filenames with Unicode, control characters or very long names cause problems too. (Symfony's `move()` strips directory parts, so `../` traversal is blocked, but only by accident.)                |
| 5   | `$request->file('avatar')` may be `null`.                                                  | A 500 error when the field is missing.                                                                                                                                                                                                                     |
| 6   | The file is never linked to the user.                                                      | The avatar never shows, files pile up as orphans, and nothing ever deletes old files.                                                                                                                                                                      |
| 7   | Public, guessable URL with the original filename.                                          | Information leak. Filenames often contain real names, and anyone can list or guess other users' pictures.                                                                                                                                                  |
| 8   | Metadata is kept.                                                                          | EXIF GPS coordinates in phone photos expose where users live.                                                                                                                                                                                              |
| 9   | No rate limit.                                                                             | Upload flooding.                                                                                                                                                                                                                                           |

## Fixed version

These are the controller methods actually used in this repo. The supporting classes are linked below.

```php
// routes/miners.php
Route::patch('miners/{miner}/pool', [MinerController::class, 'updatePool'])
    ->middleware(['auth', 'throttle:pool-updates'])   // limiter in RateLimitServiceProvider
    ->name('miners.pool.update');
Route::post('profile/avatar', [AvatarController::class, 'store'])
    ->middleware(['auth', 'throttle:avatar-uploads'])
    ->name('avatar.store');
```

```php
// MinerController
public function updatePool(UpdateMinerPoolRequest $request, Miner $miner): RedirectResponse
{
    // UpdateMinerPoolRequest::authorize() -> MinerPolicy::update (owner only, 403 otherwise)
    // UpdateMinerPoolRequest::rules()     -> ['pool_url' => ['required', 'string', new StratumUrl]]
    $newPoolUrl = $request->validated('pool_url');

    DB::transaction(function () use ($request, $miner, $newPoolUrl) {
        $locked = Miner::query()->whereKey($miner->getKey())->lockForUpdate()->firstOrFail();
        $oldPoolUrl = $locked->pool_url;

        if ($oldPoolUrl === $newPoolUrl) {
            return;
        }

        $locked->update(['pool_url' => $newPoolUrl]);

        PoolChangeLog::create([
            'miner_id'     => $locked->id,
            'user_id'      => $request->user()->id,
            'old_pool_url' => $oldPoolUrl,
            'new_pool_url' => $newPoolUrl,
            'ip_address'   => $request->ip(),
            'user_agent'   => Str::limit((string) $request->userAgent(), 500, ''),
        ]);
    });

    return to_route('miners.index');
}
```

The worker name is deliberately **not** changed here. This endpoint does one thing, so its audit trail stays exact. Changing the worker name would be a separate, validated update (`worker_name`, `regex:/^[A-Za-z0-9._-]+$/`).

```php
// AvatarController
public function store(UpdateAvatarRequest $request, AvatarProcessor $avatars): RedirectResponse
{
    // UpdateAvatarRequest: required|file|image|mimes:jpg,jpeg,png,webp|extensions:jpg,jpeg,png,webp
    //                      |max:2048|dimensions:min_width=64,...,max_width=4000,max_height=4000
    $user = $request->user();

    $newPath = $avatars->store($request->file('avatar')); // GD decode -> new canvas -> fresh JPEG
                                                          // -> avatars/<uuid>.jpg on the PRIVATE disk
    $oldPath = $user->avatar_path;
    $user->forceFill(['avatar_path' => $newPath])->save();
    $avatars->delete($oldPath);

    return to_route('avatar.edit');
}
```

Supporting code: [`UpdateMinerPoolRequest`](app/Http/Requests/UpdateMinerPoolRequest.php), [`MinerPolicy`](app/Policies/MinerPolicy.php), [`StratumUrl`](app/Rules/StratumUrl.php), [`PoolChangeLog`](app/Models/PoolChangeLog.php), [`UpdateAvatarRequest`](app/Http/Requests/UpdateAvatarRequest.php), [`AvatarProcessor`](app/Services/AvatarProcessor.php), [`AvatarController@show`](app/Http/Controllers/AvatarController.php).
