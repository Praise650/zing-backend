<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/v1/_test')->group(function () {
        Route::get('private', fn () => 'secret')->middleware('auth:sanctum');
        Route::get('forbidden', fn () => throw new AuthorizationException('internal reason'));
        Route::get('missing-model', fn () => throw new ModelNotFoundException('App\Models\Secret'));
        Route::get('status/{status}', fn (int $status) => abort($status, 'internal detail'));
        Route::get('crash', fn () => throw new RuntimeException('SQLSTATE secret detail'));
        Route::post('validate', fn (Request $request) => $request->validate([
            'email' => ['required', 'email'],
            'name' => ['required'],
        ]));
    });
});

it('reports health under the versioned prefix', function () {
    $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['data' => ['status' => 'ok']]);
});

it('returns a readable message and field errors for invalid input', function () {
    $this->postJson('/api/v1/_test/validate')
        ->assertStatus(422)
        ->assertExactJson([
            'message' => 'The email field is required.',
            'code' => 'validation_failed',
            'errors' => [
                'email' => ['The email field is required.'],
                'name' => ['The name field is required.'],
            ],
        ]);
});

it('uses one error shape without leaking details', function (string $url, int $status, string $code) {
    config(['app.debug' => true]);

    $response = $this->getJson($url)->assertStatus($status)->assertJsonPath('code', $code);

    expect(array_keys($response->json()))->toBe(['message', 'code'])
        ->and($response->getContent())->not->toContain('internal', 'secret', 'SQLSTATE', 'Models');
})->with([
    'guest' => ['/api/v1/_test/private', 401, 'unauthenticated'],
    'forbidden' => ['/api/v1/_test/forbidden', 403, 'forbidden'],
    'missing model' => ['/api/v1/_test/missing-model', 404, 'not_found'],
    'unknown route' => ['/api/v1/nope', 404, 'not_found'],
    'conflict' => ['/api/v1/_test/status/409', 409, 'conflict'],
    'too large' => ['/api/v1/_test/status/413', 413, 'payload_too_large'],
    'unsupported type' => ['/api/v1/_test/status/415', 415, 'unsupported_media_type'],
    'unlisted client error' => ['/api/v1/_test/status/418', 418, 'request_failed'],
    'unavailable' => ['/api/v1/_test/status/503', 503, 'service_unavailable'],
    'crash' => ['/api/v1/_test/crash', 500, 'server_error'],
]);

it('answers in JSON even without an Accept header', function () {
    $this->get('/api/v1/_test/private')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
});

it('rejects the wrong method', function () {
    $this->postJson('/api/v1/health')
        ->assertStatus(405)
        ->assertJsonPath('code', 'method_not_allowed')
        ->assertHeader('Allow');
});

it('rate limits the API and says when to retry', function () {
    foreach (range(1, 60) as $ignored) {
        $this->getJson('/api/v1/health')->assertOk();
    }

    $this->getJson('/api/v1/health')
        ->assertStatus(429)
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

it('leaves non-API pages alone', function () {
    $this->get('/nope')->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');
});
