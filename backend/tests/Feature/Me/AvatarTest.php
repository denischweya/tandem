<?php

declare(strict_types=1);

use App\Http\Requests\Api\V1\UploadAvatarRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\post;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
});

it('stores the upload on the avatar disk and publishes its URL', function (): void {
    [$user, $access] = authenticatedUser();

    $response = uploadAvatar($access, uploadOf(pngBytes(256, 256)))->assertOk();

    $path = $user->refresh()->profile->avatar_path;

    expect($path)->toBeString()->toStartWith('avatars/')->toEndWith('.png');
    Storage::disk('public')->assertExists((string) $path);
    $response->assertJsonPath('data.avatar_url', Storage::disk('public')->url((string) $path));

    withToken($access)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.avatar_url', Storage::disk('public')->url((string) $path));
});

it('publishes a null avatar_url for a user with no photo', function (): void {
    [, $access] = authenticatedUser();

    withToken($access)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_url', null);
});

it('names the stored file from its detected type, never from the name the client sent', function (string $bytes, string $extension): void {
    [$user, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf($bytes, 'holiday.exe', 'application/octet-stream'))->assertOk();

    expect($user->refresh()->profile->avatar_path)->toEndWith('.'.$extension);
})->with([
    'png' => [fn () => pngBytes(64, 64), 'png'],
    'jpeg' => [fn () => jpegBytes(640, 480), 'jpg'],
    'webp' => [fn () => webpBytes(512, 512), 'webp'],
]);

it('deletes the previous file when a new one replaces it', function (): void {
    [$user, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf(pngBytes(128, 128)))->assertOk();
    $first = (string) $user->refresh()->profile->avatar_path;

    uploadAvatar($access, uploadOf(jpegBytes(128, 128)))->assertOk();
    $second = (string) $user->refresh()->profile->avatar_path;

    expect($second)->not->toBe($first);
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);
    expect(Storage::disk('public')->allFiles())->toHaveCount(1);
});

it('removes the photo, and removing it again is still a success', function (): void {
    [$user, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf(pngBytes(128, 128)))->assertOk();
    $path = (string) $user->refresh()->profile->avatar_path;

    withToken($access)->deleteJson('/api/v1/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);

    expect($user->refresh()->profile->avatar_path)->toBeNull();
    Storage::disk('public')->assertMissing($path);

    withToken($access)->deleteJson('/api/v1/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);
});

it('refuses anything that is not a JPEG, PNG or WebP by content', function (string $bytes, string $name, string $clientMimeType): void {
    [$user, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf($bytes, $name, $clientMimeType))
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('avatar');

    expect($user->refresh()->profile->avatar_path)->toBeNull();
    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'a script named like a PNG' => ["<?php echo 'hello';", 'avatar.png', 'image/png'],
    'plain text claiming to be a JPEG' => ['not an image at all', 'avatar.jpg', 'image/jpeg'],
    'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><script>alert(1)</script></svg>', 'avatar.svg', 'image/svg+xml'],
    'a GIF' => ["GIF89a\x80\x00\x80\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF,\x00\x00\x00\x00\x80\x00\x80\x00\x00\x02\x02D\x01\x00;", 'avatar.gif', 'image/gif'],
    'a PNG signature with nothing behind it' => ["\x89PNG\r\n\x1a\n".'garbage that is not a header', 'avatar.png', 'image/png'],
]);

it('refuses an image outside the size limits', function (Closure $bytes): void {
    [, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf($bytes()))
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('avatar');

    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'too narrow' => [fn () => pngBytes(UploadAvatarRequest::MIN_DIMENSION - 1, 256)],
    'too short' => [fn () => pngBytes(256, UploadAvatarRequest::MIN_DIMENSION - 1)],
    'too wide' => [fn () => pngBytes(UploadAvatarRequest::MAX_DIMENSION + 1, 256)],
    'too tall' => [fn () => pngBytes(256, UploadAvatarRequest::MAX_DIMENSION + 1)],
    // A valid PNG with bytes after its last chunk: still image/png, still 256x256, too heavy.
    'too many bytes' => [fn () => pngBytes(256, 256).str_repeat("\x00", UploadAvatarRequest::MAX_KILOBYTES * 1024 + 1)],
]);

it('accepts an image exactly at the limits', function (int $side): void {
    [, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf(pngBytes($side, $side)))->assertOk();
})->with([UploadAvatarRequest::MIN_DIMENSION, UploadAvatarRequest::MAX_DIMENSION]);

it('refuses a request with no file, and one where avatar is not a file', function (): void {
    [, $access] = authenticatedUser();

    withToken($access)->postJson('/api/v1/me/avatar', [])->assertStatus(422)->assertJsonValidationErrorFor('avatar');
    withToken($access)->postJson('/api/v1/me/avatar', ['avatar' => 'https://example.test/me.png'])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('avatar');
});

it('requires authentication to upload and to remove', function (): void {
    post('/api/v1/me/avatar', ['avatar' => uploadOf(pngBytes(128, 128))], ['Accept' => 'application/json'])
        ->assertUnauthorized();
    deleteJson('/api/v1/me/avatar')->assertUnauthorized();

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('writes to whichever disk config names', function (): void {
    Storage::fake('s3');
    config(['avatars.disk' => 's3']);

    [$user, $access] = authenticatedUser();

    $response = uploadAvatar($access, uploadOf(pngBytes(128, 128)))->assertOk();
    $path = (string) $user->refresh()->profile->avatar_path;

    Storage::disk('s3')->assertExists($path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
    $response->assertJsonPath('data.avatar_url', Storage::disk('s3')->url($path));
});

it('deletes the photo when the account is deleted', function (): void {
    [$user, $access] = authenticatedUser();

    uploadAvatar($access, uploadOf(pngBytes(128, 128)))->assertOk();
    $path = (string) $user->refresh()->profile->avatar_path;

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();

    Storage::disk('public')->assertMissing($path);
    expect(User::withTrashed()->findOrFail($user->id)->profile->avatar_path)->toBeNull();
});

it('shows a member\'s photo wherever other people see them', function (): void {
    [$ada, $adaAccess] = signedInPerson('Ada');
    [$grace, $graceAccess] = signedInPerson('Grace');
    $invitee = personNamed('Katherine');
    $invitee->profile->forceFill(['avatar_path' => 'avatars/katherine.png'])->save();

    $plan = sharedPlan($ada, $grace);
    pendingInvitation($plan, $invitee);

    uploadAvatar($graceAccess, uploadOf(pngBytes(128, 128)))->assertOk();
    $url = Storage::disk('public')->url((string) $grace->refresh()->profile->avatar_path);
    forgetAuthenticatedUser();

    // Plan members: Grace has a photo, Ada does not.
    $members = withToken($adaAccess)->getJson("/api/v1/plans/{$plan->id}/members")->assertOk();
    expect(pluckJson($members, 'data', 'user_id'))->toBe([$ada->id, $grace->id]);
    expect(pluckJson($members, 'data', 'avatar_url'))->toBe([null, $url]);

    // People.
    withToken($adaAccess)->getJson('/api/v1/people')->assertOk()
        ->assertJsonPath('data.0.user_id', $grace->id)
        ->assertJsonPath('data.0.avatar_url', $url);

    // Group members.
    $group = withToken($adaAccess)->postJson('/api/v1/groups', ['name' => 'Climbing', 'user_ids' => [$grace->id]])
        ->assertCreated();
    $group->assertJsonPath('data.members.0.avatar_url', $url);

    // People a plan is still waiting on.
    withToken($adaAccess)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk()
        ->assertJsonPath('data.0.user_id', $invitee->id)
        ->assertJsonPath('data.0.avatar_url', Storage::disk('public')->url('avatars/katherine.png'));

    // Chat: on the message as sent, and in the list.
    forgetAuthenticatedUser();
    withToken($graceAccess)->postJson("/api/v1/plans/{$plan->id}/messages", ['body' => 'hello'])
        ->assertCreated()
        ->assertJsonPath('data.user_avatar_url', $url);
    forgetAuthenticatedUser();
    withToken($adaAccess)->postJson("/api/v1/plans/{$plan->id}/messages", ['body' => 'hi'])
        ->assertCreated()
        ->assertJsonPath('data.user_avatar_url', null);

    $messages = withToken($adaAccess)->getJson("/api/v1/plans/{$plan->id}/messages")->assertOk();
    expect(pluckJson($messages, 'data', 'user_id'))->toBe([$ada->id, $grace->id]);
    expect(pluckJson($messages, 'data', 'user_avatar_url'))->toBe([null, $url]);
});
