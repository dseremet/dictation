<?php

namespace Ditactic\Dictation\Jobs;

use Ditactic\Dictation\DictationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class AssembleRecording implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public int $timeout;

    public int|array $backoff;

    public function __construct(public int|string $recordingId)
    {
        $this->tries = max(1, (int) config('dictation.queue.tries', 2));
        $this->timeout = (int) config('dictation.parts.timeout', 300);
        $this->backoff = [5, 20];
        $this->afterCommit = (bool) config('dictation.queue.after_commit', true);

        $this->onQueue(config('dictation.queue.queue', 'dictation'));

        if ($connection = config('dictation.queue.connection')) {
            $this->onConnection($connection);
        }
    }

    public function handle(DictationService $service): void
    {
        $recording = $service->find($this->recordingId);

        if ($recording === null || ! $recording->isProcessing()) {
            return;
        }

        try {
            $service->assemble($recording);
        } catch (Throwable $e) {
            if ($this->attempts() >= $this->tries || ! $this->job) {
                $this->failed($e);

                return;
            }

            throw $e;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $service = app(DictationService::class);
        $recording = $service->find($this->recordingId);

        if ($recording !== null && ! $recording->isTerminal()) {
            $service->markFailed($recording, $exception);
        }
    }

    public function tags(): array
    {
        return ['dictation', 'recording:'.$this->recordingId];
    }
}
