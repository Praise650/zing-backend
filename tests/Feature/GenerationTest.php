<?php

use App\Enums\GenerationStatus;
use App\Jobs\GenerateStudySet;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['ai.huggingface.token' => 'test-token']);
    Sleep::fake();
});

function studySet(array $change = []): string
{
    return json_encode([
        'title' => 'Cells',
        'summaryText' => 'Cells are the unit of life.',
        'keyConcepts' => ['Cell', 7, ''],
        'takeaways' => ['All living things are made of cells.'],
        'flashcards' => [
            ['question' => 'Unit of life?', 'answer' => 'The cell', 'explanation' => ''],
            ['question' => 'No answer'],
            'junk',
        ],
        'questions' => [
            ['question' => 'Unit of life?', 'options' => ['Cell', 'Atom'], 'correctOptionIndex' => 0, 'explanation' => 'Cell theory.'],
            ['question' => 'Bad index', 'options' => ['a', 'b'], 'correctOptionIndex' => 2],
            ['question' => 'Blank option', 'options' => ['a', ''], 'correctOptionIndex' => 0],
            ['question' => 'Text index', 'options' => ['a', 'b'], 'correctOptionIndex' => '1'],
        ],
        ...$change,
    ]);
}

/** What the router returns, faked at the HTTP layer so the real client runs. */
function fakeProvider(?string $content = null, string $finish = 'stop', int $status = 200): void
{
    Http::fake(['router.huggingface.co/*' => Http::response([
        'choices' => [['finish_reason' => $finish, 'message' => ['content' => $content ?? studySet()]]],
        'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500],
    ], $status)]);
}

function generate(User $user, array $change = [], string $key = 'key-00000001')
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('t')->plainTextToken)->postJson('/api/v1/generations', [
        'type' => 'pastedText',
        'file_name' => 'Cells',
        'text' => 'Cells are the unit of life. SECRET-NOTES',
        ...$change,
    ], ['Idempotency-Key' => $key]);
}

function fetchGeneration(User $user, string $id)
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('t')->plainTextToken)->getJson("/api/v1/generations/{$id}");
}

it('produces a study set in the shape the app expects', function () {
    fakeProvider();
    $user = User::factory()->create();

    $id = generate($user)->assertStatus(202)->assertHeader('Retry-After')->json('data.id');

    $content = fetchGeneration($user, $id)->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.error', null)
        ->json('data.content');

    expect($content['keyConcepts'])->toBe(['Cell'])
        ->and($content['flashcards'])->toHaveCount(1)
        ->and($content['flashcards'][0]['id'])->toBeString()
        ->and($content['flashcards'][0]['explanation'])->toBeNull()
        ->and($content['questions'])->toHaveCount(1)
        ->and($content['questions'][0]['correctOptionIndex'])->toBe(0);

    Http::assertSent(fn ($request) => $request['model'] === 'deepseek-ai/DeepSeek-V4.1-Flash:deepinfra'
        && $request['response_format']['json_schema']['strict'] === true
        && $request->hasHeader('Authorization', 'Bearer test-token'));

    $row = Generation::sole();
    expect($row->cost_microusd)->toBe(350)->and($row->reserved_microusd)->toBe(0)->and($row->input)->toBeNull();
});

it('stores content encrypted and queues only the id', function () {
    Queue::fake();
    generate(User::factory()->create())->assertStatus(202)->assertJsonPath('data.status', 'queued');

    expect(DB::table('generations')->value('input'))->not->toContain('SECRET');
    Queue::assertPushed(GenerateStudySet::class, fn ($job) => ! str_contains(serialize($job), 'SECRET'));
});

it('reports each provider failure with a readable message', function (Closure $fake, string $code, bool $billed) {
    $fake();
    $user = User::factory()->create();

    $id = generate($user)->assertStatus(202)->json('data.id');

    fetchGeneration($user, $id)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.content', null)
        ->assertJsonPath('data.error.code', $code);
    expect(Generation::sole()->cost_microusd > 0)->toBe($billed)
        ->and(Generation::sole()->input)->toBeNull();
})->with([
    'timeout' => [fn () => Http::fake(fn () => throw new ConnectionException('timed out')), 'timeout', true],
    'rate limited' => [fn () => fakeProvider(status: 429), 'provider_busy', false],
    'out of credit' => [fn () => fakeProvider(status: 402), 'provider_error', false],
    'filtered' => [fn () => fakeProvider(finish: 'content_filter'), 'refused', true],
    'cut off' => [fn () => fakeProvider(finish: 'length'), 'output_too_long', true],
    'not JSON' => [fn () => fakeProvider('I cannot help with that.'), 'invalid_output', true],
    'no summary' => [fn () => fakeProvider(studySet(['summaryText' => ' '])), 'invalid_output', true],
]);

it('rejects bad input before spending anything', function (array $change, string $field) {
    config(['ai.max_characters' => 100]);

    generate(User::factory()->create(), $change)->assertStatus(422)->assertJsonValidationErrorFor($field);

    $this->assertDatabaseCount('generations', 0);
})->with([
    'no text' => [['text' => null], 'text'],
    'blank text' => [['text' => '   '], 'text'],
    'too long' => [['text' => str_repeat('a', 101)], 'text'],
    'unknown type' => [['type' => 'video'], 'type'],
]);

it('requires an idempotency key and a verified email', function () {
    generate(User::factory()->create(), key: '')->assertStatus(422)->assertJsonValidationErrorFor('idempotency_key');
    generate(User::factory()->unverified()->create())->assertForbidden()->assertJsonPath('code', 'email_not_verified');
});

it('does not bill a repeated request twice', function () {
    fakeProvider();
    $user = User::factory()->create();

    $first = generate($user)->json('data.id');
    generate($user)->assertStatus(202)->assertJsonPath('data.id', $first);
    generate($user, ['text' => 'Different'])->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');

    Http::assertSentCount(1);
});

it('retries a failed generation under the same key', function () {
    Http::fakeSequence()->push([], 500)->push([
        'choices' => [['finish_reason' => 'stop', 'message' => ['content' => studySet()]]],
    ]);
    $user = User::factory()->create();

    $id = generate($user)->assertJsonPath('data.status', 'failed')->json('data.id');
    generate($user)->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'completed');
});

it('limits each user per day without counting failures', function () {
    config(['ai.daily_user_limit' => 1]);
    Http::fakeSequence()->push([], 500)->push([
        'choices' => [['finish_reason' => 'stop', 'message' => ['content' => studySet()]]],
    ]);
    $user = User::factory()->create();

    generate($user, key: 'key-failed-01')->assertStatus(202);
    generate($user, key: 'key-worked-01')->assertStatus(202);
    generate($user, key: 'key-over-0001')->assertStatus(429)
        ->assertJsonPath('code', 'quota_exceeded')->assertHeader('Retry-After');

    $this->travel(1)->days();
    Queue::fake();
    generate($user, key: 'key-nextday-1')->assertStatus(202);
});

it('stops everyone at the daily spend cap, counting work still queued', function () {
    Queue::fake();
    // Room for one worst-case reservation (about 3,500 microdollars), not two.
    config(['ai.daily_spend_cap_usd' => 0.005]);

    generate(User::factory()->create())->assertStatus(202);
    generate(User::factory()->create())->assertStatus(503)->assertJsonPath('code', 'generation_unavailable');
});

it('says so when no provider token is configured', function () {
    config(['ai.huggingface.token' => null]);

    generate(User::factory()->create())->assertStatus(503)->assertJsonPath('code', 'generation_unavailable');
});

it('hides other users\' generations', function () {
    fakeProvider();
    [$owner, $other] = User::factory(2)->create();
    $id = generate($owner)->json('data.id');

    fetchGeneration($other, $id)->assertNotFound();
    fetchGeneration($owner, (string) Str::uuid())->assertNotFound();
});

it('purges content an hour after delivery', function () {
    fakeProvider();
    $user = User::factory()->create();
    $id = generate($user)->json('data.id');
    fetchGeneration($user, $id)->assertJsonPath('data.status', 'completed');

    $this->travel(61)->minutes();
    $this->artisan('generations:purge')->assertSuccessful();

    expect(Generation::sole()->result)->toBeNull();
    fetchGeneration($user, $id)->assertJsonPath('data.status', 'expired')->assertJsonPath('data.content', null);
});

it('closes generations that never finished', function () {
    Queue::fake();
    generate(User::factory()->create());

    $this->travel(16)->minutes();
    $this->artisan('generations:purge')->assertSuccessful();

    $row = Generation::sole();
    expect($row->status)->toBe(GenerationStatus::Failed)->and($row->input)->toBeNull()->and($row->reserved_microusd)->toBe(0);
});

it('keeps only anonymous usage figures after account deletion', function () {
    fakeProvider();
    $user = User::factory()->create();
    generate($user);

    app('auth')->forgetGuards();
    $this->withToken($user->createToken('t')->plainTextToken)
        ->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();

    $row = Generation::sole();
    expect([$row->user_id, $row->idempotency_key, $row->input_hash, $row->input, $row->result])->each->toBeNull()
        ->and($row->cost_microusd)->toBe(350);
});

it('does not call the provider for a deleted account', function () {
    Queue::fake();
    $user = User::factory()->create();
    $id = generate($user)->json('data.id');
    Generation::query()->update(['user_id' => null]);

    app()->call([new GenerateStudySet($id), 'handle']);

    Http::assertNothingSent();
});
