<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAvatarRequest;
use App\Services\AvatarProcessor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AvatarController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('profile/Avatar', [
            'avatarUrl' => $user->avatar_path
                ? route('avatar.show', ['v' => substr(md5($user->avatar_path), 0, 8)])
                : null,
        ]);
    }

    public function store(UpdateAvatarRequest $request, AvatarProcessor $avatars): RedirectResponse
    {
        $user = $request->user();

        $newPath = $avatars->store($request->file('avatar'));   // validate -> re-encode -> private disk
        $oldPath = $user->avatar_path;

        $user->forceFill(['avatar_path' => $newPath])->save();
        $avatars->delete($oldPath);

        return to_route('avatar.edit');
    }

    /**
     * The only way an avatar leaves the server. Content-Type is fixed by us,
     * nosniff stops browsers second-guessing it, and the CSP neutralises the
     * response if it is ever opened as a document.
     */
    public function show(Request $request): StreamedResponse
    {
        $path = $request->user()->avatar_path;

        abort_unless($path && Storage::disk(AvatarProcessor::DISK)->exists($path), 404);

        return Storage::disk(AvatarProcessor::DISK)->response($path, 'avatar.jpg', [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Cache-Control' => 'private, max-age=300',
        ], 'inline');
    }
}
