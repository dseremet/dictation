<?php

namespace Ditactic\Dictation\Tests\Feature;

use Ditactic\Dictation\Facades\Dictation;
use Ditactic\Dictation\Models\Recording;
use Ditactic\Dictation\Tests\TestCase;
use Illuminate\Support\Facades\Schema;

class WithoutPartsTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::drop(config('dictation.parts_table', 'dictation_recording_parts'));
        config(['dictation.parts.enabled' => false]);
    }

    public function test_whole_file_recordings_never_touch_the_parts_table(): void
    {
        Dictation::fake('Pacijent je dobro.');
        $user = $this->user();

        $uuid = $this->actingAs($user)->postJson('/api/dictation', $this->uploadPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'done')
            ->json('data.uuid');

        Recording::where('uuid', $uuid)->update(['status' => Recording::STATUS_PROCESSING]);

        $this->actingAs($user)->getJson("/api/dictation/{$uuid}")
            ->assertOk()
            ->assertJsonPath('data.transcribed_ms', null);

        $this->actingAs($user)->getJson('/api/dictation')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($user)->deleteJson("/api/dictation/{$uuid}")->assertNoContent();

        $this->artisan('dictation:requeue')->assertSuccessful();
    }

    public function test_chunked_takes_are_refused_by_default(): void
    {
        $this->actingAs($this->user())->postJson('/api/dictation', ['chunked' => '1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('chunked');
    }
}
