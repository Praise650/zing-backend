<?php

namespace App\Http\Controllers\Api;

use App\Enums\GenerationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Models\Generation;
use App\Services\Generation\GenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GenerationController extends Controller
{
    public function store(StoreGenerationRequest $request, GenerationService $service): JsonResponse
    {
        $generation = $service->start(
            $request->user(),
            $request->validated('idempotency_key'),
            $request->safe()->only(['type', 'file_name', 'text']),
            $request->file('file'),
        );

        return (new GenerationResource($generation->refresh()))->response()
            ->setStatusCode(202)->header('Retry-After', '3');
    }

    public function show(Request $request, string $id): GenerationResource
    {
        // Someone else's id looks exactly like one that does not exist.
        $generation = Generation::where('user_id', $request->user()->id)->findOrFail($id);

        // D19: the first delivery starts the countdown to purging.
        if ($generation->status === GenerationStatus::Completed) {
            $until = now()->addMinutes(config('ai.keep_after_fetch_minutes'));

            if ($generation->expires_at?->isAfter($until)) {
                $generation->update(['expires_at' => $until]);
            }
        }

        return new GenerationResource($generation);
    }
}
