<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Generation */
class GenerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status === GenerationStatus::Completed && ($this->result === null || $this->expires_at?->isPast())
            ? GenerationStatus::Expired
            : $this->status;

        return [
            'id' => $this->id,
            'status' => $status->value,
            'content' => $status === GenerationStatus::Completed ? $this->result : null,
            'error' => $status === GenerationStatus::Failed
                ? ['code' => $this->error_code->value, 'message' => $this->error_code->message()]
                : null,
        ];
    }
}
