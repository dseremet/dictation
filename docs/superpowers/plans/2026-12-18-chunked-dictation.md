# Chunked dictation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Upload a long take in pause-cut pieces while recording so the engine transcribes during the take and the text is ready seconds after stop.

**Architecture:** The browser recorder runs a second `MediaRecorder` that is restarted at pauses; each piece goes to `POST {mount}/{uuid}/parts` and gets its own job. `POST {mount}/{uuid}/finish` stores the full take; `AssembleRecording` stitches the parts (time-offset segments) into the same recording shape as today, or falls back to whole-file transcription.

**Tech Stack:** Laravel 11/12 package (testbench, phpunit), Vue 3 + TypeScript package (vitest), Medi (Laravel 11 + Inertia/Vue).

**Spec:** `docs/superpowers/specs/2026-12-18-chunked-dictation-design.md`

## Global Constraints

- No explanatory code comments in new code (user rule).
- Never commit or push; the user does git.
- Piece lengths: `minMs` 20000, `maxMs` 45000, `silenceMs` 500.
- Server config defaults: `parts.enabled` true, `parts.max_size_kb` 10240, `parts.max_duration_ms` 120000, `parts.max_count` 200, `parts.stale_minutes` 30.
- `chunked` defaults to `false` in the Vue package; Medi turns it on.
- Short takes (no cut happened) must use today's single upload unchanged.

## Review Focus

- Second `MediaRecorder` refused (iOS WebView): take still works as a single upload. Test in Task 3.
- Background tab (rAF stopped, timers at 1 s): cutter still cuts. Test in Task 3 (1 s sample spacing).
- Stop right after a cut (tiny last piece with empty text): assembly still succeeds. Test in Task 2.
- Network drops mid-take (piece upload fails 3×): finish sends `fallback=1`. Test in Task 4.
- Same piece index sent twice: upsert, one row, one transcription when already done. Test in Task 1.

---

### Task 1: Server — chunked create, part upload, part transcription

**Files:**
- Create: `packages/laravel/database/migrations/2026_12_18_000000_create_dictation_recording_parts_table.php`, `src/Models/RecordingPart.php`, `src/Jobs/TranscribeRecordingPart.php`, `src/Http/Requests/StorePartRequest.php`, `tests/Feature/ChunkedUploadTest.php`
- Modify: `src/Models/Recording.php` (STATUS_RECORDING, `parts()`, `isRecording()`), `src/DictationService.php`, `src/Http/Requests/StoreRecordingRequest.php`, `src/Http/Controllers/RecordingController.php`, `src/DictationManager.php`, `src/Http/Resources/RecordingResource.php`, `config/dictation.php`

**Interfaces (produces):**
- `Recording::STATUS_RECORDING = 'recording'`, `Recording::parts(): HasMany` (ordered by `index`), `isRecording(): bool`
- `DictationService::createChunked(array $attributes, mixed $user = null): Recording`
- `DictationService::storePart(Recording $r, UploadedFile $f, int $index, int $offsetMs, int $durationMs): RecordingPart`
- `DictationService::transcribePart(RecordingPart $part): RecordingPart`
- `DictationService::transcribedMs(Recording $r): ?int`
- Route actions `parts` (POST `{recording}/parts`) and `finish` (POST `{recording}/finish`)
- Resource field `transcribed_ms`

- [ ] Tests: chunked store creates `recording` status with empty path and no transcription; kill switch → 422; part upload stores file at `{owner}/{uuid}/part-0.webm` and transcribes it (fake driver); part on non-`recording` recording → 409; part from another user → 403; resend same index replaces pending, keeps done; `auto` language locks to part 0's detected language; `transcribed_ms` sums contiguous done parts.
- [ ] Run `vendor/bin/phpunit --filter ChunkedUploadTest` → fails.
- [ ] Implement. `StoreRecordingRequest`: `chunked` boolean, `audio` `exclude_if:chunked,1|required|...`.
- [ ] Full suite green.

### Task 2: Server — finish, assembly, fallbacks, housekeeping

**Files:**
- Create: `src/Jobs/AssembleRecording.php`, `src/Support/TranscriptJoiner.php`, `src/Http/Requests/FinishRecordingRequest.php`, `tests/Feature/ChunkedFinishTest.php`, `tests/Unit/TranscriptJoinerTest.php`
- Modify: `src/DictationService.php` (`finishChunked`, `assemble`, `deleteParts`, `delete`), controller (`finish`, `index` hides `recording`, `retry` 409 on `recording`), `src/Console/RequeueCommand.php` (stale takes), `README`/`docs/architecture.md` short section

**Interfaces (produces):**
- `DictationService::finishChunked(Recording $r, UploadedFile $f, int $parts, ?int $durationMs, ?array $context, bool $fallback): Recording`
- `DictationService::assemble(Recording $r): ?Recording` (null = not ready yet)
- `TranscriptJoiner::join(array $texts, bool $fixCase = true): string`

- [ ] Tests: finish stores full audio, merges context (`marks`), assembles: segments and words shifted by `offset_ms/1000`, ids renumbered, `transcript_raw` joined, `engine_meta.raw_text` joined, `TranscriptionCompleted` once, parts deleted; tiny last part with empty text; missing index → whole-file transcription; failed part → whole-file; `fallback=1` → whole-file; index hides `recording`; retry on `recording` → 409; delete removes part files; requeue marks stale `recording` failed. Joiner: lowercases after no-terminal-punctuation unless first word is all caps; keeps after `.`/`?`/`!`/`:`/newline; skips empty texts.
- [ ] Run → fail; implement; full suite green.

### Task 3: Vue — piece cutter and recorder pieces

**Files:**
- Create: `packages/vue/src/recorder/pieceCutter.ts`, `test/pieceCutter.test.ts`, `test/useRecorder.pieces.test.ts`
- Modify: `src/types.ts`, `src/recorder/mediaRecorderSource.ts`, `src/recorder/useRecorder.ts`, `test/helpers/fakes.ts`, `src/index.ts`

**Interfaces (produces):**
- `interface PieceOptions { minMs?: number; maxMs?: number; silenceMs?: number }`
- `interface RecorderPiece { index: number; blob: Blob; mime: string; offsetMs: number; durationMs: number; last: boolean }`
- `class PieceCutter { constructor(o?: PieceOptions); start(nowMs: number): void; sample(level: number | null, nowMs: number): boolean }`
- `MediaRecorderSourceOptions.pieces?: PieceOptions | false`; `UseRecorderOptions.onPiece?(p: RecorderPiece): void`, `onPiecesFailed?(): void`; `SourceCallbacks.onPiece?`, `onPiecesFailed?`

- [ ] Tests: cutter never cuts before 20 s; cuts after ≥500 ms quiet past 20 s; cuts at 45 s regardless; works with 1 s sample spacing; `null` level only cuts at max. Source: cut emits piece 0 with offset 0, new recorder started before old stopped; stop emits last piece flagged `last` before resolving; no cut → no pieces; second recorder constructor throws → no pieces, full blob ok; pause time excluded from offsets; cancel emits nothing.
- [ ] Run → fail; implement (sampling on a 100 ms `setInterval` from the shared analyser); suite green.

### Task 4: Vue — chunked `useDictation`

**Files:**
- Modify: `src/useDictation.ts`, `src/types.ts` (`chunked`, endpoints `parts?`/`finish?`, `RecordingStatus` + `'recording'`, `Recording.transcribed_ms`), `test/useDictation.test.ts` (or new `test/useDictation.chunked.test.ts`), `README.md`

**Interfaces (produces):** `UseDictationReturn.transcribedMs: Ref<number>`

- [ ] Tests: first piece → create with `chunked=1` and no audio, then part 0; parts upload in order; finish posts full audio + `parts` + context re-resolved; `recording` ref unset until finish; part failing 3× → finish has `fallback=1`; create failing → single upload; no pieces → single upload (old path); cancel deletes server recording; `transcribedMs` from polled `transcribed_ms`.
- [ ] Run → fail; implement; suite green; `npm run build` in `packages/vue`.

### Task 5: Medi

**Files (worktree `15do3-medi-diktat`, branch `as/medi-diktat-chunks` from `origin/medi`):**
- Modify: `resources/js/dictation.js`, `resources/js/Components/Carton/CartonDictationColumn.vue`, `CartonDictationButton.vue`, `resources/js/Pages/Partner/CartonHandover.vue`, `config/dictation.php`

- [ ] `parts`/`finish` endpoints and `chunked: true`; "obrađeno m:ss" next to the timer when `transcribedMs > 0`; `parts` block in config.
- [ ] Vite build to the scratchpad passes; `php -l config/dictation.php`.
