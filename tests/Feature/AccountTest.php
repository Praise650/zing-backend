<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->withoutDefer();
});

/** A real bearer token, so revocation is tested as the app would see it. */
function tokenFor(User $user): string
{
    return $user->createToken('test', ['*'], now()->addDay())->plainTextToken;
}

function asToken(string $token)
{
    // Guards cache the user between requests in one test.
    app('auth')->forgetGuards();

    return test()->withToken($token);
}

$registration = ['name' => 'Alex Morgan', 'email' => ' Alex@Uni.EDU ', 'password' => 'correct-horse'];

it('registers, signs in and sends a verification email', function () use ($registration) {
    $this->freezeSecond();

    $response = $this->postJson('/api/v1/auth/register', $registration)
        ->assertCreated()
        ->assertJsonPath('data.user.email', 'alex@uni.edu')
        ->assertJsonPath('data.user.email_verified', false)
        ->assertJsonPath('data.expires_at', now()->addDays(90)->toIso8601String());

    $user = User::sole();
    expect(Hash::check('correct-horse', $user->password))->toBeTrue()
        ->and($response->getContent())->not->toContain('password');
    Notification::assertSentTo($user, VerifyEmail::class);
    asToken($response->json('data.token'))->getJson('/api/v1/me')->assertOk();
});

it('rejects invalid registrations', function (array $change, string $field) use ($registration) {
    User::factory()->create(['email' => 'taken@uni.edu']);

    $this->postJson('/api/v1/auth/register', [...$registration, ...$change])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor($field);
})->with([
    'short name' => [['name' => 'A'], 'name'],
    'bad email' => [['email' => 'nope'], 'email'],
    'taken email in another case' => [['email' => 'TAKEN@uni.edu'], 'email'],
    'short password' => [['password' => 'seven77'], 'password'],
    'password past the bcrypt limit' => [['password' => str_repeat('a', 73)], 'password'],
]);

it('signs in with the right password only, without saying which part was wrong', function () {
    User::factory()->create(['email' => 'alex@uni.edu']);

    $this->postJson('/api/v1/auth/login', ['email' => 'ALEX@uni.edu', 'password' => 'password'])
        ->assertOk()->assertJsonStructure(['data' => ['user', 'token', 'expires_at']]);

    $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'alex@uni.edu', 'password' => 'wrong-one'])->assertStatus(422);
    $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'who@uni.edu', 'password' => 'wrong-one'])->assertStatus(422);
    expect($wrong->json())->toBe($unknown->json());
});

it('throttles repeated sign-in attempts', function () {
    $attempt = fn () => $this->postJson('/api/v1/auth/login', ['email' => 'a@uni.edu', 'password' => 'wrong-one']);

    foreach (range(1, 5) as $ignored) {
        $attempt()->assertStatus(422);
    }

    $attempt()->assertStatus(429)->assertHeader('Retry-After');
});

it('signs out only the current device', function () {
    $user = User::factory()->create();
    [$phone, $tablet] = [tokenFor($user), tokenFor($user)];

    asToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();

    asToken($phone)->getJson('/api/v1/me')->assertUnauthorized();
    asToken($tablet)->getJson('/api/v1/me')->assertOk();
});

it('rejects an expired token', function () {
    $token = tokenFor(User::factory()->create());

    $this->travel(2)->days();

    asToken($token)->getJson('/api/v1/me')->assertUnauthorized();
});

it('requires sign-in', function (string $method, string $url) {
    $this->json($method, "/api/v1/{$url}")->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
})->with([
    ['GET', 'me'], ['PATCH', 'me'], ['DELETE', 'me'], ['POST', 'auth/logout'], ['POST', 'auth/email/resend'],
]);

it('updates the name without a password', function () {
    $user = User::factory()->create();

    asToken(tokenFor($user))->patchJson('/api/v1/me', ['name' => 'New Name', 'email' => $user->email])
        ->assertOk()->assertJsonPath('data.name', 'New Name')->assertJsonPath('data.email_verified', true);
});

it('needs the password to change the email, then asks for verification again', function () {
    $user = User::factory()->create();
    $token = tokenFor($user);
    $reset = Password::createToken($user);
    $oldEmail = $user->email;

    asToken($token)->patchJson('/api/v1/me', ['email' => 'new@uni.edu'])->assertStatus(422);
    asToken($token)->patchJson('/api/v1/me', ['email' => 'new@uni.edu', 'current_password' => 'wrong-one'])->assertStatus(422);
    expect($user->refresh()->email)->toBe($oldEmail);

    asToken($token)->patchJson('/api/v1/me', ['email' => 'new@uni.edu', 'current_password' => 'password'])
        ->assertOk()->assertJsonPath('data.email_verified', false);

    Notification::assertSentTo($user, VerifyEmail::class);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
});

it('deletes the account and its data, and nobody else\'s', function () {
    [$user, $other] = User::factory(2)->create();
    [$token, $otherToken] = [tokenFor($user), tokenFor($other)];
    Password::createToken($user);

    asToken($token)->deleteJson('/api/v1/me', ['password' => 'wrong-one'])->assertStatus(422);
    $this->assertModelExists($user);

    asToken($token)->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();

    $this->assertModelMissing($user);
    $this->assertDatabaseCount('personal_access_tokens', 1);
    $this->assertDatabaseCount('password_reset_tokens', 0);
    asToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    asToken($otherToken)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', $other->email);
});

it('verifies an email through the signed link only', function () {
    $user = User::factory()->unverified()->create();
    asToken(tokenFor($user))->postJson('/api/v1/auth/email/resend')->assertOk();

    $url = null;
    Notification::assertSentTo($user, VerifyEmail::class, function ($notification) use ($user, &$url) {
        $url = $notification->toMail($user)->actionUrl;

        return true;
    });

    $this->get($url.'x')->assertForbidden();
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();

    $this->get($url)->assertOk()->assertSee('Email verified');
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('blocks unverified users from routes that require verification', function () {
    Route::middleware(['api', 'auth:sanctum', 'verified.api'])->get('api/v1/_test/verified', fn () => 'ok');

    asToken(tokenFor(User::factory()->unverified()->create()))->getJson('/api/v1/_test/verified')
        ->assertForbidden()->assertJsonPath('code', 'email_not_verified');
    asToken(tokenFor(User::factory()->create()))->getJson('/api/v1/_test/verified')->assertOk();
});

it('answers forgot-password identically for unknown emails', function () {
    $user = User::factory()->create();

    $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
    $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'who@uni.edu'])->assertOk();

    expect($known->json())->toBe($unknown->json());
    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertCount(1);
});

it('builds emailed links from APP_URL, not the request host', function () {
    $user = User::factory()->create();

    $this->postJson('http://evil.example/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

    Notification::assertSentTo($user, ResetPassword::class, fn ($notification) => str_starts_with(
        $notification->toMail($user)->actionUrl,
        rtrim(config('app.url'), '/').'/reset-password/',
    ));
});

it('resets the password once and signs out every device', function () {
    $user = User::factory()->create();
    $apiToken = tokenFor($user);
    $input = [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ];

    $this->get("/reset-password/{$input['token']}?email={$user->email}")->assertOk()->assertSee($user->email);
    $this->post('/reset-password', $input)->assertOk()->assertSee('Password changed');

    expect(Hash::check('brand-new-password', $user->refresh()->password))->toBeTrue();
    asToken($apiToken)->getJson('/api/v1/me')->assertUnauthorized();
    $this->post('/reset-password', $input)->assertRedirect()->assertSessionHasErrors('email');
});
