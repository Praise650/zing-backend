<?php

namespace App\Services\Generation;

use App\Enums\GenerationStatus;
use App\Exceptions\ApiException;
use App\Jobs\GenerateStudySet;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

class GenerationService
{
    public function __construct(private StudyModel $model, private DocumentReader $reader) {}

    /**
     * Queues a generation, or returns the one already made for this key.
     *
     * @param  array{type: string, file_name: string, text?: string}  $input
     */
    public function start(User $user, string $key, array $input, ?UploadedFile $file = null): Generation
    {
        $hash = hash_hmac('sha256', json_encode(
            $file ? [...$input, 'file' => hash_file('sha256', $file->getRealPath())] : $input,
        ), config('app.key'));

        // Checked before reading a file, so a repeat or a refusal costs nothing.
        if ($existing = $this->existing($user, $key, $hash)) {
            return $existing;
        }

        $this->ensureAvailable();
        $this->enforceLimits($user, 0);

        // Outside the lock: reading a document can take seconds.
        if ($file) {
            $input = [...$input, ...$this->reader->read($file)];
        }

        // One at a time, so concurrent requests cannot slip past the limits.
        return Cache::lock('generations:start', 10)->block(5, function () use ($user, $key, $hash, $input) {
            if ($existing = $this->existing($user, $key, $hash)) {
                return $existing;
            }

            $reserve = $this->worstCaseCost($input);
            $this->enforceLimits($user, $reserve);

            $generation = Generation::where('user_id', $user->id)->where('idempotency_key', $key)->first()
                ?? new Generation(['user_id' => $user->id, 'idempotency_key' => $key, 'input_hash' => $hash]);
            $generation->fill([
                'status' => GenerationStatus::Queued,
                'input' => $input,
                'error_code' => null,
                'model' => $this->model->name(),
                'reserved_microusd' => $reserve,
                'queued_at' => now(),
                'expires_at' => now()->addHours(config('ai.keep_at_most_hours')),
            ])->save();

            GenerateStudySet::dispatch($generation->id);

            return $generation;
        });
    }

    /** The generation this key already stands for, unless it failed and may run again. */
    private function existing(User $user, string $key, string $hash): ?Generation
    {
        $generation = Generation::where('user_id', $user->id)->where('idempotency_key', $key)->first();

        if ($generation && $generation->input_hash !== $hash) {
            throw new ApiException(409, 'idempotency_conflict', 'That request was already used for different material.');
        }

        return $generation?->status === GenerationStatus::Failed ? null : $generation;
    }

    private function ensureAvailable(): void
    {
        if (! $this->model->configured()) {
            throw new ApiException(503, 'generation_unavailable', 'Study generation is not available right now.');
        }
    }

    /** US$ per million tokens is the same number as microdollars per token. */
    public function cost(int $inputTokens, int $outputTokens): int
    {
        return (int) ceil($inputTokens * config('ai.price.input') + $outputTokens * config('ai.price.output'));
    }

    /** At most one token per character, plus the prompt, with every attempt's output used. */
    private function worstCaseCost(array $input): int
    {
        $tokens = mb_strlen($input['text'] ?? '') + count($input['images'] ?? []) * config('ai.files.tokens_per_image');

        return $this->cost($tokens + 1000, config('ai.huggingface.max_output_tokens'));
    }

    private function enforceLimits(User $user, int $reserve): void
    {
        $today = Generation::where('queued_at', '>=', now()->utc()->startOfDay());

        // D16: failures do not use up the user's allowance.
        $used = (clone $today)->where('user_id', $user->id)->where('status', '!=', GenerationStatus::Failed)->count();

        if ($used >= config('ai.daily_user_limit')) {
            throw new ApiException(429, 'quota_exceeded', 'You have used all of today\'s generations. Please try again tomorrow.', [
                'Retry-After' => (int) ceil(now()->diffInSeconds(now()->utc()->endOfDay())),
            ]);
        }

        // Their cost still counts toward everyone's cap.
        $spent = (int) (clone $today)->sum('cost_microusd') + (int) (clone $today)->sum('reserved_microusd');

        if ($spent + $reserve > config('ai.daily_spend_cap_usd') * 1_000_000) {
            throw new ApiException(503, 'generation_unavailable', 'Study generation is paused for today. Please try again tomorrow.');
        }
    }
}
