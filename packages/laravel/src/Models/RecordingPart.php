<?php

namespace Ditactic\Dictation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecordingPart extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'index' => 'integer',
        'offset_ms' => 'integer',
        'duration_ms' => 'integer',
        'size_bytes' => 'integer',
        'segments' => 'array',
        'warnings' => 'array',
        'engine_ms' => 'integer',
        'attempts' => 'integer',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'attempts' => 0,
    ];

    public function getTable(): string
    {
        return $this->table ?? config('dictation.parts_table', 'dictation_recording_parts');
    }

    public function recording(): BelongsTo
    {
        return $this->belongsTo(config('dictation.model', Recording::class), 'recording_id');
    }

    public function isDone(): bool
    {
        return $this->status === self::STATUS_DONE;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
