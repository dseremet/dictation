<?php

namespace Ditactic\Dictation\Jobs;

use Ditactic\Dictation\DictationService;
use Ditactic\Dictation\Exceptions\TranscriptionException;
use Ditactic\Dictation\Models\RecordingPart;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class TranscribeRecordingPart implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public int $timeout;

    public int|array $backoff;

    public int $uniqueFor;

    public function __construct(public int|string $partId)
    {
        $this->tries = max(1, (int) config('dictation.queue.tries', 2));
        $this->timeout = (int) config('dictation.parts.timeout', 300);
        $this->backoff = [5, 20];
        $this->uniqueFor = $this->timeout + 60;
        $this->afterCommit = (bool) config('dictation.queue.after_commit', true);

        $this->onQueue(config('dictation.queue.queue', 'dictation'));

        if ($connection = config('dictation.queue.connection')) {
            $this->onConnection($connection);
        }
    }

    public function uniqueId(): string
    {
        return 'part:'.$this->partId;
    }

    public function handle(DictationService $service): void
    {
        $part = RecordingPart::find($this->partId);

        if ($part === null || $part->isDone()) {
            return;
        }

        try {
            $service->transcribePart($part);
        } catch (TranscriptionException $e) {
            if (! $e->isRetryable() || $this->attempts() >= $this->tries) {
                $this->failNow($e);

                return;
            }

            $service->markPartRetrying($part, $e);

            throw $e;
        } catch (Throwable $e) {
            $this->failNow($e);

            return;
        }

        $service->partSettled($part);
    }

    protected function failNow(Throwable $e): void
    {
        if ($this->job) {
            $this->fail($e);

            return;
        }

        $this->failed($e);
    }

    public function failed(?Throwable $exception): void
    {
        $part = RecordingPart::find($this->partId);

        if ($part !== null && ! $part->isDone()) {
            app(DictationService::class)->markPartFailed($part, $exception);
        }
    }

    public function tags(): array
    {
        return ['dictation', 'recording-part:'.$this->partId];
    }
}
