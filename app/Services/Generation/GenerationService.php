<?php

namespace App\Services\Generation;

use App\Enums\GenerationStatus;
use App\Exceptions\ApiException;
use App\Jobs\GenerateStudySet;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class GenerationService
{
    public function __construct(private StudyModel $model) {}

    /**
     * Queues a generation, or returns the one already made for this key.
     *
     * @param  array{type: string, file_name: string, text: string}  $input
     */
    public function start(User $user, string $key, array $input): Generation
    {
        // One at a time, so concurrent requests cannot slip past the limits.
        return Cache::lock('generations:start', 10)->block(5, function () use ($user, $key, $input) {
            $hash = hash_hmac('sha256', json_encode($input), config('app.key'));
            $generation = Generation::where('user_id', $user->id)->where('idempotency_key', $key)->first();

            if ($generation) {
                if ($generation->input_hash !== $hash) {
                    throw new ApiException(409, 'idempotency_conflict', 'That request was already used for different material.');
                }

                if ($generation->status !== GenerationStatus::Failed) {
                    return $generation;
                }
            }

            if (! $this->model->configured()) {
                throw new ApiException(503, 'generation_unavailable', 'Study generation is not available right now.');
            }

            $reserve = $this->worstCaseCost($input['text']);
            $this->enforceLimits($user, $reserve);

            $generation ??= new Generation(['user_id' => $user->id, 'idempotency_key' => $key, 'input_hash' => $hash]);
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

    /** US$ per million tokens is the same number as microdollars per token. */
    public function cost(int $inputTokens, int $outputTokens): int
    {
        return (int) ceil($inputTokens * config('ai.price.input') + $outputTokens * config('ai.price.output'));
    }

    /** At most one token per character, plus the prompt, with every attempt's output used. */
    private function worstCaseCost(string $text): int
    {
        return $this->cost(mb_strlen($text) + 1000, config('ai.huggingface.max_output_tokens'));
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
