<?php

namespace App\Models;

use App\Enums\GenerationError;
use App\Enums\GenerationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Generation extends Model
{
    use HasUuids;

    // Only server code writes these; request data is never mass assigned.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'error_code' => GenerationError::class,
            'input' => 'encrypted:array',
            'result' => 'encrypted:array',
            'queued_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Ends a run that will never report back. It may still have been billed. */
    public function abandon(): void
    {
        if (! in_array($this->status, [GenerationStatus::Queued, GenerationStatus::Processing], true)) {
            return;
        }

        $started = $this->status === GenerationStatus::Processing;

        $this->fill([
            'status' => GenerationStatus::Failed,
            'error_code' => GenerationError::Abandoned,
            'input' => null,
            'cost_microusd' => $this->cost_microusd + ($started ? $this->reserved_microusd : 0),
            'reserved_microusd' => 0,
        ])->save();
    }
}
