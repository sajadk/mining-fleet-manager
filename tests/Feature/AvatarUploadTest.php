<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const PHP_PAYLOAD = '<?php system($_GET["c"]); ?>';

/**
 * Build a REAL UploadedFile from raw bytes.
 *
 * Why not UploadedFile::fake()->createWithContent()? The fake reports its
 * MIME type from the FILENAME (Illuminate\Http\Testing\MimeType::from), so a
 * PHP script called shell.jpg claims to be image/jpeg and the content-sniffing
 * rules are never exercised. A real UploadedFile uses finfo on the bytes, the
 * same as production. The last test in this file pins that difference down.
 */
function uploadFromBytes(string $bytes, string $clientName): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upl');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $clientName, null, null, true);
}

function realJpegBytes(int $width = 300, int $height = 200): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

beforeEach(function () {
    Storage::fake('local');
});

it('rejects a PHP script renamed to .jpg', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('avatar.store'), ['avatar' => uploadFromBytes(PHP_PAYLOAD, 'shell.jpg')])
        ->assertSessionHasErrors('avatar');

    expect(Storage::disk('local')->allFiles())->toBeEmpty()
        ->and($user->fresh()->avatar_path)->toBeNull();
});

it('neutralises a real JPEG with PHP appended (polyglot) by re-encoding it', function () {
    $user = User::factory()->create();
    $polyglot = realJpegBytes().PHP_PAYLOAD;

    // Precondition: this file genuinely passes as a JPEG and carries the payload.
    expect((new finfo(FILEINFO_MIME_TYPE))->buffer($polyglot))->toBe('image/jpeg')
        ->and($polyglot)->toContain('<?php');

    $this->actingAs($user)
        ->post(route('avatar.store'), ['avatar' => uploadFromBytes($polyglot, 'cat.jpg')])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('avatar.edit'));

    $path = $user->fresh()->avatar_path;
    $stored = Storage::disk('local')->get($path);

    expect($path)->toMatch('#^avatars/[0-9a-f-]{36}\.jpg$#')   // our name + our extension, not the client's
        ->and($stored)->not->toContain('<?php')                 // payload gone
        ->and(getimagesizefromstring($stored)[0])->toBe(256);   // and it is still a valid image
});

it('rejects a real image whose filename ends in .php', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('avatar.store'), ['avatar' => uploadFromBytes(realJpegBytes(), 'shell.php')])
        ->assertSessionHasErrors('avatar');

    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('rejects SVG (scriptable) uploads', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    $this->actingAs(User::factory()->create())
        ->post(route('avatar.store'), ['avatar' => uploadFromBytes($svg, 'avatar.svg')])
        ->assertSessionHasErrors('avatar');
});

it('serves the avatar only through the controller with safe headers', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('avatar.store'), ['avatar' => uploadFromBytes(realJpegBytes(), 'me.jpg')]);

    $this->actingAs($user)
        ->get(route('avatar.show'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('deletes the previous avatar file when a new one is uploaded', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('avatar.store'), ['avatar' => uploadFromBytes(realJpegBytes(), 'a.jpg')]);
    $first = $user->fresh()->avatar_path;

    $this->actingAs($user)->post(route('avatar.store'), ['avatar' => uploadFromBytes(realJpegBytes(400, 400), 'b.jpg')]);

    expect(Storage::disk('local')->exists($first))->toBeFalse()
        ->and(Storage::disk('local')->allFiles('avatars'))->toHaveCount(1);
});

it('documents why these tests avoid UploadedFile::fake() for content checks', function () {
    $fake = UploadedFile::fake()->createWithContent('shell.jpg', PHP_PAYLOAD);
    $real = uploadFromBytes(PHP_PAYLOAD, 'shell.jpg');

    expect($fake->getMimeType())->toBe('image/jpeg')     // trusts the filename
        ->and($real->getMimeType())->toBe('text/x-php'); // sniffs the bytes
});
