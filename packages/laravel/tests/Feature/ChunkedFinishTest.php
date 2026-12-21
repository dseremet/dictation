<?php

namespace Ditactic\Dictation\Tests\Feature;

use Ditactic\Dictation\DTO\TranscriptionRequest;
use Ditactic\Dictation\DTO\TranscriptionResult;
use Ditactic\Dictation\Events\TranscriptionCompleted;
use Ditactic\Dictation\Exceptions\TranscriptionException;
use Ditactic\Dictation\Facades\Dictation;
use Ditactic\Dictation\Models\Recording;
use Ditactic\Dictation\Models\RecordingPart;
use Ditactic\Dictation\Tests\Fixtures\User;
use Ditactic\Dictation\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

class ChunkedFinishTest extends TestCase
{
    public function test_finish_stitches_the_parts_into_one_recording(): void
    {
        Event::fake([TranscriptionCompleted::class]);
        $fake = Dictation::fake()->respondWith([
            $this->engineResult('Bol u desnom', 'bol u desnom', [[0.5, 1.5, [['bol', 0.5, 0.8], ['u', 0.9, 1.0], ['desnom', 1.1, 1.5]]]]),
            $this->engineResult('Hipohondriju.', 'hipohondriju tačka', [[0.2, 1.2, [['hipohondriju', 0.2, 1.2]]]]),
            $this->engineResult('RR 120/80.', 'rr sto dvadeset sa osamdeset tačka', [[0.1, 2.0, []]]),
        ]);
        $user = $this->user();
        $recording = $this->openTake($user, ['mode' => 'whole_exam', 'word_timestamps' => '1']);

        $this->sendPart($user, $recording, 0, 0, 24000);
        $this->sendPart($user, $recording, 1, 24000, 30000);
        $this->sendPart($user, $recording, 2, 54000, 3000);

        $response = $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/finish", [
            'audio' => $this->audioFile('take.webm', 128),
            'parts' => 3,
            'duration_ms' => 57000,
            'context' => ['marks' => '12.4,30.1'],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.transcript_raw', 'Bol u desnom hipohondriju. RR 120/80.')
            ->assertJsonPath('data.transcript', 'Bol u desnom hipohondriju. RR 120/80.')
            ->assertJsonPath('data.duration_ms', 57000)
            ->assertJsonPath('data.context.mode', 'whole_exam')
            ->assertJsonPath('data.context.marks', '12.4,30.1')
            ->assertJsonPath('data.transcribed_ms', null);

        $recording->refresh();
        $this->assertSame("{$user->id}/{$recording->uuid}.webm", $recording->path);
        Storage::disk('local')->assertExists($recording->path);
        $this->assertSame('bol u desnom hipohondriju tačka rr sto dvadeset sa osamdeset tačka', $recording->engine_meta['raw_text']);
        $this->assertSame('bs', $recording->detected_language);
        $this->assertSame([0, 1, 2], array_column($recording->segments, 'id'));
        $this->assertEqualsWithDelta(24.2, $recording->segments[1]['start'], 0.0001);
        $this->assertEqualsWithDelta(25.2, $recording->segments[1]['end'], 0.0001);
        $this->assertEqualsWithDelta(24.2, $recording->segments[1]['words'][0]['start'], 0.0001);
        $this->assertEqualsWithDelta(54.1, $recording->segments[2]['start'], 0.0001);
        $this->assertEqualsWithDelta(0.5, $recording->segments[0]['start'], 0.0001);
        $this->assertTrue($fake->requests[0]->wordTimestamps);

        $this->assertSame(0, RecordingPart::count());
        Storage::disk('local')->assertMissing("{$user->id}/{$recording->uuid}/part-0.webm");
        Event::assertDispatchedTimes(TranscriptionCompleted::class, 1);
        $fake->assertTranscribedCount(3);
    }

    public function test_a_tiny_last_part_without_text_still_assembles(): void
    {
        Dictation::fake()->respondWith(['Pacijent je dobro.', '']);
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->sendPart($user, $recording, 0, 0, 44000);
        $this->sendPart($user, $recording, 1, 44000, 200);

        $this->finish($user, $recording, 2)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.transcript', 'Pacijent je dobro.');
    }

    public function test_a_missing_part_falls_back_to_the_whole_file(): void
    {
        $fake = Dictation::fake()->respondWith(['Dio nula.', 'Cijeli snimak.']);
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->sendPart($user, $recording, 0, 0, 20000);

        $this->finish($user, $recording, 2)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.transcript', 'Cijeli snimak.');

        $this->assertSame(0, RecordingPart::count());
        $this->assertStringEndsWith("{$recording->uuid}.webm", $fake->lastRequest()->path);
    }

    public function test_a_failed_part_falls_back_to_the_whole_file(): void
    {
        $fake = Dictation::fake()->respondWith([
            'Dio nula.',
            new TranscriptionException('engine said no', false),
            'Cijeli snimak.',
        ]);
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->sendPart($user, $recording, 0, 0, 20000);
        $this->sendPart($user, $recording, 1, 20000, 20000);

        $this->finish($user, $recording, 2)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.transcript', 'Cijeli snimak.');

        $fake->assertTranscribedCount(3);
        $this->assertSame(0, RecordingPart::count());
    }

    public function test_a_part_that_fails_after_finish_falls_back_to_the_whole_file(): void
    {
        $user = $this->user();
        $recording = $this->openTake($user);
        $recording->parts()->create([
            'index' => 0, 'offset_ms' => 0, 'duration_ms' => 20000,
            'disk' => 'local', 'path' => 'x/part-0.webm', 'status' => RecordingPart::STATUS_PROCESSING,
        ]);
        $fake = Dictation::fake('Cijeli snimak.');

        $this->finish($user, $recording, 1)->assertOk()->assertJsonPath('data.status', 'processing');

        app(\Ditactic\Dictation\DictationService::class)->markPartFailed(RecordingPart::firstOrFail(), new TranscriptionException('timeout', true));

        $recording->refresh();
        $this->assertSame('done', $recording->status);
        $this->assertSame('Cijeli snimak.', $recording->transcript);
        $fake->assertTranscribedCount(1);
    }

    public function test_fallback_flag_transcribes_the_whole_file(): void
    {
        $fake = Dictation::fake()->respondWith(['Dio nula.', 'Cijeli snimak.']);
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->sendPart($user, $recording, 0, 0, 20000);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/finish", [
            'audio' => $this->audioFile('take.webm', 64),
            'parts' => 1,
            'duration_ms' => 30000,
            'fallback' => '1',
        ])->assertOk()->assertJsonPath('data.transcript', 'Cijeli snimak.');

        $fake->assertTranscribedCount(2);
    }

    public function test_finish_is_refused_once_the_take_is_closed(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);
        $this->sendPart($user, $recording, 0, 0, 20000);
        $this->finish($user, $recording, 1)->assertOk();

        $this->finish($user, $recording, 1)->assertStatus(409);
    }

    public function test_finish_requires_the_full_audio(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/finish", ['parts' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('audio');
    }

    public function test_finish_from_another_user_is_forbidden(): void
    {
        Dictation::fake('x');
        $recording = $this->openTake($this->user());

        $this->finish($this->user(), $recording, 0)->assertForbidden();
    }

    public function test_index_hides_open_takes_and_retry_refuses_them(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $open = $this->openTake($user);
        $this->actingAs($user)->postJson('/api/dictation', $this->uploadPayload())->assertCreated();

        $this->actingAs($user)->getJson('/api/dictation')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissing(['uuid' => $open->uuid]);

        $this->actingAs($user)->postJson("/api/dictation/{$open->uuid}/retry")->assertStatus(409);
    }

    public function test_delete_removes_part_files(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);
        $this->sendPart($user, $recording, 0, 0, 20000);
        $path = RecordingPart::firstOrFail()->path;

        $this->actingAs($user)->deleteJson("/api/dictation/{$recording->uuid}")->assertNoContent();

        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, RecordingPart::count());
    }

    public function test_requeue_closes_stale_takes(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $stale = $this->openTake($user);
        $this->sendPart($user, $stale, 0, 0, 20000);
        $fresh = $this->openTake($user);
        Recording::whereKey($stale->id)->update(['updated_at' => now()->subMinutes(31)]);

        $this->artisan('dictation:requeue')->assertSuccessful();

        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertSame('The recording was not finished.', $stale->fresh()->error);
        $this->assertSame(0, RecordingPart::where('recording_id', $stale->id)->count());
        $this->assertSame('recording', $fresh->fresh()->status);
    }

    protected function openTake(User $user, array $context = []): Recording
    {
        $uuid = $this->actingAs($user)->postJson('/api/dictation', [
            'chunked' => '1',
            'language' => 'bs',
            'context' => $context ?: ['question_key' => 'anamneza'],
        ])->assertCreated()->json('data.uuid');

        return Recording::where('uuid', $uuid)->firstOrFail();
    }

    protected function sendPart(User $user, Recording $recording, int $index, int $offsetMs, int $durationMs): void
    {
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", [
            'audio' => $this->audioFile("part-{$index}.webm", 16),
            'index' => $index,
            'offset_ms' => $offsetMs,
            'duration_ms' => $durationMs,
        ])->assertCreated();
    }

    protected function finish(User $user, Recording $recording, int $parts)
    {
        return $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/finish", [
            'audio' => $this->audioFile('take.webm', 64),
            'parts' => $parts,
            'duration_ms' => 45000,
        ]);
    }

    protected function engineResult(string $text, string $raw, array $segments): TranscriptionResult
    {
        return new TranscriptionResult(
            text: $text,
            language: 'bs',
            segments: array_map(fn ($s, $i) => [
                'id' => $i,
                'start' => $s[0],
                'end' => $s[1],
                'text' => $text,
                'words' => array_map(fn ($w) => ['word' => $w[0], 'start' => $w[1], 'end' => $w[2], 'probability' => 0.9], $s[2]),
            ], $segments, array_keys($segments)),
            model: 'fake',
            rawText: $raw,
        );
    }
}
