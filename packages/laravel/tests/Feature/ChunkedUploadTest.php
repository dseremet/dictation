<?php

namespace Ditactic\Dictation\Tests\Feature;

use Ditactic\Dictation\DTO\TranscriptionRequest;
use Ditactic\Dictation\DTO\TranscriptionResult;
use Ditactic\Dictation\Facades\Dictation;
use Ditactic\Dictation\Models\Recording;
use Ditactic\Dictation\Models\RecordingPart;
use Ditactic\Dictation\Tests\Fixtures\User;
use Ditactic\Dictation\Tests\TestCase;
use Illuminate\Support\Facades\Storage;

class ChunkedUploadTest extends TestCase
{
    public function test_chunked_store_opens_a_take_without_audio(): void
    {
        $fake = Dictation::fake('Tekst.');
        $user = $this->user();
        $note = $this->note($user);

        $response = $this->actingAs($user)->postJson('/api/dictation', [
            'chunked' => '1',
            'language' => 'bs',
            'context' => ['question_key' => 'anamneza', 'field_label' => 'Anamneza'],
            'recordable_type' => 'note',
            'recordable_id' => (string) $note->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'recording')
            ->assertJsonPath('data.context.question_key', 'anamneza')
            ->assertJsonPath('data.transcribed_ms', 0);

        $recording = Recording::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('', $recording->path);
        $this->assertSame('local', $recording->disk);
        $this->assertSame('note', $recording->recordable_type);
        $fake->assertNothingTranscribed();
    }

    public function test_chunked_store_is_refused_when_parts_are_disabled(): void
    {
        config(['dictation.parts.enabled' => false]);
        $user = $this->user();

        $this->actingAs($user)->postJson('/api/dictation', ['chunked' => '1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('chunked');

        $this->assertSame(0, Recording::count());
    }

    public function test_store_without_chunked_still_requires_audio(): void
    {
        $this->actingAs($this->user())->postJson('/api/dictation', ['language' => 'bs'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('audio');
    }

    public function test_part_is_stored_and_transcribed(): void
    {
        $fake = Dictation::fake('Prvi dio.');
        $user = $this->user();
        $recording = $this->openTake($user);

        $response = $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 24000));

        $response->assertCreated()
            ->assertJsonPath('data.index', 0)
            ->assertJsonPath('data.status', 'done');

        $part = RecordingPart::firstOrFail();
        $this->assertSame("{$user->id}/{$recording->uuid}/part-0.webm", $part->path);
        $this->assertSame('Prvi dio.', $part->transcript);
        $this->assertSame('Prvi dio.', $part->raw_text);
        $this->assertSame(24000, $part->duration_ms);
        Storage::disk('local')->assertExists($part->path);
        $fake->assertTranscribedCount(1);
        $fake->assertTranscribed(fn (TranscriptionRequest $r) => $r->language === 'bs' && str_contains((string) $r->prompt, 'Anamneza'));

        $this->assertSame('recording', $recording->fresh()->status);
    }

    public function test_part_for_a_take_that_is_not_open_is_refused(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);
        $recording->forceFill(['status' => Recording::STATUS_PROCESSING])->save();

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))
            ->assertStatus(409);

        $this->assertSame(0, RecordingPart::count());
    }

    public function test_part_from_another_user_is_forbidden(): void
    {
        Dictation::fake('x');
        $recording = $this->openTake($this->user());

        $this->actingAs($this->user())->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))
            ->assertForbidden();
    }

    public function test_part_validation(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(200, 0, 20000))
            ->assertStatus(422)->assertJsonValidationErrors('index');
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 130000))
            ->assertStatus(422)->assertJsonValidationErrors('duration_ms');
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 590000, 40000))
            ->assertStatus(422)->assertJsonValidationErrors('offset_ms');
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", ['index' => 0, 'offset_ms' => 0, 'duration_ms' => 1000])
            ->assertStatus(422)->assertJsonValidationErrors('audio');
    }

    public function test_resending_a_done_part_does_not_transcribe_again(): void
    {
        $fake = Dictation::fake('Jednom.');
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))->assertCreated();
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))->assertCreated();

        $this->assertSame(1, RecordingPart::count());
        $fake->assertTranscribedCount(1);
    }

    public function test_resending_a_failed_part_replaces_it(): void
    {
        $fake = Dictation::fake()->respondWith([
            new \Ditactic\Dictation\Exceptions\TranscriptionException('bad audio', false),
            'Drugi put.',
        ]);
        $user = $this->user();
        $recording = $this->openTake($user);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))->assertCreated();
        $this->assertSame('failed', RecordingPart::firstOrFail()->status);

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 21000))->assertCreated();

        $part = RecordingPart::firstOrFail();
        $this->assertSame(1, RecordingPart::count());
        $this->assertSame('done', $part->status);
        $this->assertSame('Drugi put.', $part->transcript);
        $this->assertSame(21000, $part->duration_ms);
        $fake->assertTranscribedCount(2);
    }

    public function test_auto_language_follows_the_first_part(): void
    {
        $fake = Dictation::fake()->respondWith(fn (TranscriptionRequest $r) => new TranscriptionResult(
            text: 'Tekst.',
            language: $r->language === 'auto' ? 'sr' : $r->language,
            segments: [['id' => 0, 'start' => 0.0, 'end' => 1.0, 'text' => 'Tekst.']],
            model: 'fake',
            rawText: 'tekst',
        ));
        $user = $this->user();
        $recording = $this->openTake($user, 'auto');

        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(0, 0, 20000))->assertCreated();
        $this->actingAs($user)->postJson("/api/dictation/{$recording->uuid}/parts", $this->partPayload(1, 20000, 20000))->assertCreated();

        $this->assertSame('auto', $fake->requests[0]->language);
        $this->assertSame('sr', $fake->requests[1]->language);
    }

    public function test_transcribed_ms_counts_contiguous_done_parts(): void
    {
        Dictation::fake('x');
        $user = $this->user();
        $recording = $this->openTake($user);

        foreach ([[0, 0, 20000, 'done'], [1, 20000, 25000, 'pending'], [2, 45000, 30000, 'done']] as [$index, $offset, $duration, $status]) {
            $recording->parts()->create([
                'index' => $index, 'offset_ms' => $offset, 'duration_ms' => $duration,
                'disk' => 'local', 'path' => "p{$index}.webm", 'status' => $status,
            ]);
        }

        $this->actingAs($user)->getJson("/api/dictation/{$recording->uuid}")
            ->assertOk()
            ->assertJsonPath('data.status', 'recording')
            ->assertJsonPath('data.transcribed_ms', 20000);
    }

    public function test_recordings_without_parts_report_null_transcribed_ms(): void
    {
        Dictation::fake('x');
        $user = $this->user();

        $this->actingAs($user)->postJson('/api/dictation', $this->uploadPayload())
            ->assertCreated()
            ->assertJsonPath('data.transcribed_ms', null);
    }

    protected function openTake(User $user, string $language = 'bs'): Recording
    {
        $uuid = $this->actingAs($user)->postJson('/api/dictation', [
            'chunked' => '1',
            'language' => $language,
            'context' => ['question_key' => 'anamneza', 'field_label' => 'Anamneza'],
        ])->assertCreated()->json('data.uuid');

        return Recording::where('uuid', $uuid)->firstOrFail();
    }

    protected function partPayload(int $index, int $offsetMs, int $durationMs): array
    {
        return [
            'audio' => $this->audioFile("part-{$index}.webm", 16),
            'index' => $index,
            'offset_ms' => $offsetMs,
            'duration_ms' => $durationMs,
        ];
    }
}
