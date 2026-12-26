<?php

namespace App\Jobs;

use App\Enums\GenerationError;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Generation\GenerationFailed;
use App\Services\Generation\GenerationService;
use App\Services\Generation\StudyModel;
use App\Services\Generation\StudyPrompt;
use App\Services\Generation\StudySetParser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateStudySet implements ShouldQueue
{
    use Queueable;

    // Never run twice: each run is billed. Must stay below the queue's retry_after.
    public int $tries = 1;

    public int $timeout = 270;

    /** Only the id goes on the queue, never study content. */
    public function __construct(public string $generationId) {}

    public function handle(StudyModel $model, StudyPrompt $prompt, StudySetParser $parser, GenerationService $service): void
    {
        $claimed = Generation::whereKey($this->generationId)
            ->where('status', GenerationStatus::Queued)
            ->whereNotNull('user_id')
            ->update(['status' => GenerationStatus::Processing]);

        if (! $claimed) {
            return;
        }

        $generation = Generation::findOrFail($this->generationId);
        $reply = null;

        try {
            $reply = $model->complete(
                $prompt->messages($generation->input['file_name'], $generation->input['text']),
                $prompt->schema(),
            );

            $result = match ($reply->finishReason) {
                'length' => throw new GenerationFailed(GenerationError::TooLong),
                'content_filter' => throw new GenerationFailed(GenerationError::Refused),
                default => $parser->parse($reply->content),
            };

            $this->finish($generation, $service, $reply, ['status' => GenerationStatus::Completed, 'result' => $result]);
        } catch (GenerationFailed $e) {
            $this->finish($generation, $service, $reply, [
                'status' => GenerationStatus::Failed,
                'error_code' => $e->error,
            ], $e->mayBeBilled);
        } catch (Throwable $e) {
            report($e);
            $this->finish($generation, $service, $reply, [
                'status' => GenerationStatus::Failed,
                'error_code' => GenerationError::Provider,
            ]);
        }
    }

    /** The worker killed the job, for example on timeout. */
    public function failed(?Throwable $e): void
    {
        Generation::whereKey($this->generationId)->first()?->abandon();
    }

    private function finish(Generation $generation, GenerationService $service, $reply, array $changes, bool $mayBeBilled = true): void
    {
        // Gone if the account was deleted or the run was abandoned meanwhile.
        $current = Generation::whereKey($generation->id)
            ->where('status', GenerationStatus::Processing)
            ->whereNotNull('user_id')
            ->first();

        if (! $current) {
            return;
        }

        // Without a usage report, assume the worst unless nothing was charged.
        $cost = $reply
            ? $service->cost($reply->inputTokens, $reply->outputTokens)
            : ($mayBeBilled ? $current->reserved_microusd : 0);

        $current->fill([
            ...$changes,
            'input' => null,
            'input_tokens' => $current->input_tokens + ($reply->inputTokens ?? 0),
            'output_tokens' => $current->output_tokens + ($reply->outputTokens ?? 0),
            'cost_microusd' => $current->cost_microusd + $cost,
            'reserved_microusd' => 0,
        ])->save();
    }
}
