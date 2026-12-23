# Chunked dictation: transcribe while the doctor is still talking

Date: 2026-12-18. Requested by Damir. Work spans this repo (`packages/vue`,
`packages/laravel`) and the Medi app (`medi` branch of 15do3).

## Why

Today a take is recorded whole, uploaded when the doctor presses stop, and only
then sent to the engine. The engine needs about 20–30 s per minute of audio on
the 8 vCPU box and runs one decode at a time, so a 5 minute dictation is
followed by a 2–3 minute wait. Damir wants the audio sent in pieces during the
take so the engine starts working right away and the wait at the end is short.

## Goals

- For a long take, text is ready within about 5–15 s of pressing stop (only the
  last piece is left to transcribe).
- Works everywhere doctors dictate: the karton in a browser or the Electron
  desktop app, and the phone handover page. The phone page runs inside the
  mobile app's WebView and records with `MediaRecorder` (the Medi app does not
  inject the native dictation bridge), so one change in the Vue recorder covers
  both. No mobile app release is needed.
- "Cijeli pregled" keeps working unchanged: word timestamps and "Dalje" marks
  are measured from the start of the take, so stitched segments must carry the
  same timeline as a whole-file transcription.
- The stored result looks exactly like today's: one recording row, one audio
  file for playback, the same `transcript_raw` / `transcript` / `segments`
  shape, and the same `TranscriptionCompleted` event. Medi's
  `BuildDictationProposal` / `ProposalBuilder` / `TranscriptSplitter` need no
  changes.

## Non-goals

- Text appearing in the field while the doctor talks. The parts' text exists
  during the take, so this can come later.
- Any engine change, websocket streaming, or a new engine endpoint.
- Chunking in the React Native bridge (`packages/react-native`). No Medi screen
  uses it; the bridge path keeps the whole-file upload.
- More engine capacity. Pieces spread the work over the take but do not reduce
  it; two doctors dictating at once can still queue. That is a separate
  decision (bigger box, GPU, `ASR_MAX_CONCURRENCY`).

## Anti-goals

- A take must never end up with less text than today. Any trouble with pieces
  (a piece that failed to upload or transcribe, a missing index) falls back to
  transcribing the full audio as one file, as today.
- A late transcript must never land in another patient's form. Medi's
  `dictationController.js` session binding stays the authority; nothing about
  pieces bypasses it.
- Short takes (shorter than the minimum piece length, which covers most "U
  polje" field dictations) behave exactly as today: one upload at the end.

## Approaches considered

**A. Cut at pauses in the browser, upload each piece right away (picked).**
The recorder cuts the take at natural pauses into standalone files of roughly
20–45 s, uploads each as soon as it is cut, and the server transcribes each in
its own job and stitches them in order with time offsets. The full take is
recorded alongside and uploaded at the end for playback and as the fallback.
Engine unchanged. Cost: the cutting logic lives in the browser and needs
testing on Chrome, Safari, the iOS WebView and the Android WebView.

**B. Stream raw recorder slices, cut on the server.** The browser stays simple
and the server appends to one growing file, decodes it periodically, finds
pauses and sends finished stretches to the engine. Rejected: Safari and the iOS
WebView record `audio/mp4`, which is not reliably decodable while it is still
being written, so iPhones would need a special path; it also needs ffmpeg and
pause detection on the Laravel box and a long-running loop per take.

**C. Live streaming to the engine over a websocket.** Text appears as the
doctor speaks. Rejected: the engine needs a new streaming mode and a public
proxy (it sits on a private address), live decoding on 8 vCPU with one decode
slot does not keep up for more than one doctor, and it is more than was asked.

Damir's ask was the outcome; the user picked A on 2026-12-18.

## Design

### Flow of one long take

```
page                                   Laravel                         engine
start: both recorders on
~25 s pause → piece 0 ready
  POST {mount}/  chunked=1 ───────────▶ recording (status=recording)
  POST {mount}/{uuid}/parts  #0 ──────▶ part 0 stored ──job──────────▶ /v1/audio/transcriptions
~50 s pause → piece 1
  POST …/parts  #1 ───────────────────▶ part 1 stored ──job──────────▶ …
  GET {mount}/{uuid} (every ~5 s) ◀─── transcribed_ms
stop → last piece + full take
  POST …/parts  #n ───────────────────▶ part n ──job─────────────────▶ …
  POST …/finish  (full audio, parts=n+1, context) ▶ status=processing
                                        last part done → assemble → done, TranscriptionCompleted
  GET {mount}/{uuid} (poll as today) ◀─ done
```

### Browser recorder (`packages/vue`)

- `MediaRecorderSource` gains an optional `pieces` setting
  (`minMs` 20 000, `maxMs` 45 000, `silenceMs` 500) and an `onPiece` callback.
  When set, it runs a second `MediaRecorder` (the piece recorder) on the same
  stream next to the full-take recorder.
- Pause detection reads the existing `AnalyserNode` on a timer, not only in
  `requestAnimationFrame`, because rAF stops in background tabs. It tracks the
  take's noise floor so "quiet" is relative to the room. Once the current piece
  is at least `minMs` long, a quiet stretch of `silenceMs` triggers a cut. At
  `maxMs` it cuts immediately.
- A cut starts a new piece recorder first and then stops the old one, so no
  audio is lost; the old recorder's blob is a complete, standalone file.
  `onPiece({ index, blob, mime, offsetMs, durationMs })` fires with it.
- `offsetMs` and `durationMs` use the take clock that excludes paused time,
  the same clock `durationMs` already uses and that Medi's "Dalje" marks read.
- Pause and resume act on both recorders.
- `stop()` stops both. The final piece is delivered through `onPiece` (flagged
  as last) before `stop()` resolves with the full-take blob as today.
- If the browser refuses the second recorder, chunking is off for that take and
  everything works as today.
- `NativeBridgeSource` is untouched: no pieces.

### `useDictation` (`packages/vue`)

- New option `chunked` (default `false`, so other hosts keep today's behaviour;
  Medi turns it on). `endpoints` gains `parts(uuid)` and `finish(uuid)`.
- On the first piece: `POST endpoints.create` with `chunked=1` plus the usual
  `language`, `context` and `recordable` fields and no audio. The returned uuid
  is kept internally. `recording.value` is only set after finish, so host apps
  see nothing new while recording.
- Pieces upload in order through a sequential queue: up to 3 attempts with
  backoff each. Uploading never blocks recording.
- While recording, once at least one piece is uploaded, it polls
  `endpoints.show(uuid)` every ~5 s and exposes `transcribedMs` (new ref,
  0 when not chunked).
- `finish()`:
  - No piece was cut (short take): today's single upload, unchanged.
  - Otherwise: queue the last piece, wait for the queue to drain, then
    `POST endpoints.finish(uuid)` with the full-take audio, `parts` (count),
    `duration_ms` and `context` (resolved again so Medi's "Dalje" marks
    travel), then poll as today.
  - If any piece failed all its attempts, finish is sent with `fallback=1` and
    the server transcribes the full file.
  - If the chunked create itself failed, pieces are dropped and finish does
    today's single upload.
- `cancel()` / `reset()` during a chunked take also `DELETE` the server
  recording, best effort.

### Server (`packages/laravel`)

- **New status** `recording` on `Recording` (in `STATUSES`, not terminal): the
  take is open and parts are arriving.
- **New table** `dictation_recording_parts`, created by the host app's own
  migration (Medi), not by the package (Damir, 2026-12-23: everything Medi
  needs in its database lives in Medi). The package only reads and writes it
  for chunked takes, so hosts without chunking need no table: `recording_id` (FK, cascade),
  `index` (unique with `recording_id`), `offset_ms`, `duration_ms`, `disk`,
  `path`, `mime`, `size_bytes`, `status` (pending, processing, done, failed),
  `transcript` (engine text), `raw_text` (engine `x_ditactic.raw_text`),
  `segments` (json), `detected_language`, `warnings` (json), `engine_model`,
  `engine_ms`, `attempts`, `error`, timestamps.
- **`store` with `chunked=1`**: audio not required; creates the recording with
  status `recording`, `disk` set and `path` empty until finish (the existing
  column is non-null; an empty path already reads as "no audio" in
  `CartonDictationService::streamAudio`). Same authorisation and validation as
  today. Returns 422 when `dictation.parts.enabled` is false; that is the kill
  switch, and the client then falls back to the single upload.
- **`POST {recording}/parts`** (`index`, `offset_ms`, `duration_ms`, `audio`):
  `canUpdate` plus status `recording`. Audio validated with the same mime list,
  `parts.max_size_kb` (10 MB), `duration_ms` ≤ `parts.max_duration_ms`
  (120 s), `index` < `parts.max_count` (200), and `offset_ms + duration_ms`
  within `limits.max_duration_ms` plus a little slack. Stored next to the final
  file as `{dir}/{uuid}/part-{index}.{ext}`. Upsert by index (a re-sent piece
  replaces one that is not done yet). Dispatches `TranscribeRecordingPart`.
- **`TranscribeRecordingPart` job** (same queue and connection as
  `TranscribeRecording`, shorter timeout): same driver and the same
  `PromptBuilder::build($recording)` prompt and glossary; word timestamps by
  the same rule as today. Language: the recording's hint; when that is `auto`
  and part 0 is already done, part 0's detected language, so one take does not
  flip between bs/hr/sr. Saves the result on the part. Retries like
  `TranscribeRecording`; a permanent failure marks the part `failed`. Either
  way, if the recording is already `processing`, it dispatches
  `AssembleRecording`.
- **`POST {recording}/finish`** (`parts`, `duration_ms`, `context`, `audio`,
  optional `fallback`): `canUpdate` plus status `recording`. Stores the full
  audio as the recording's file (`path`, `mime`, `size_bytes`), merges
  `context` into the existing context (same key and length limits as `store`),
  sets `duration_ms` and status `processing`. If `fallback=1` or the stored
  part indexes are not exactly `0..parts-1`, it deletes the parts and
  dispatches the normal `TranscribeRecording` (whole file). Otherwise it
  dispatches `AssembleRecording`.
- **`AssembleRecording` job** (not `ShouldBeUnique`; exclusivity comes from a
  row lock on the recording): requires status `processing`. Returns quietly
  while parts are still pending (the last part's job dispatches it again). If
  any part failed, it falls back to `TranscribeRecording` on the full file.
  Otherwise, in index order:
  - `segments`: concatenated, with `start`, `end` and every word's `start` and
    `end` shifted by `offset_ms / 1000`, and ids renumbered.
  - `transcript_raw`: the parts' engine texts joined with a space. At a join,
    the next part's first letter is lowercased when the previous part does not
    end in `.`, `!`, `?`, `:` or a newline and the first word is not all
    capitals (the engine capitalises the start of every request).
  - `engine_meta.raw_text`: the parts' raw texts joined with a space.
  - `detected_language` from part 0, `warnings` merged without duplicates,
    `engine_ms` summed, `engine_model` from part 0.
  - Then exactly what `DictationService::transcribe` does after the engine
    call: the post-processor builds `transcript`, status `done`,
    `processed_at`, `TranscriptionCompleted`.
  - Part files and part rows are deleted after assembly or fallback. They
    duplicate patient data the recording already holds.
- **`RecordingResource`** gains `transcribed_ms`: the summed duration of done
  parts up to the first part that is not done. Null for recordings without
  parts.
- **Delete** of a recording also deletes its part files.
- **`retry`** answers 409 for a recording in status `recording` (there is no
  file to transcribe yet). After finish it works as today, on the full file.
- **`index`** leaves out recordings in status `recording`, so a list refreshed
  mid-take never shows a half-finished take.
- **Stale takes**: `dictation:requeue` marks a `recording` take with no new
  part for `parts.stale_minutes` (30) as failed ("Snimanje nije završeno") and
  deletes its parts. In practice that means the page closed mid-take, which the
  existing beforeunload warning already guards against.
- **Config** (`config/dictation.php`, read with in-code defaults so hosts with
  a published config keep working): `parts.enabled` (false; Medi turns it on), `parts.max_size_kb`
  (10240), `parts.max_duration_ms` (120000), `parts.max_count` (200),
  `parts.stale_minutes` (30).
- Routes are added to `DictationManager::routes()` as actions `parts` and
  `finish`, so Medi gets `partner.carton.dictation.parts` / `.finish` with no
  route-file change.

### Medi (`medi` branch)

- `resources/js/dictation.js`: `parts` and `finish` in `dictationEndpoints()`,
  `chunked: true` in `createDictationOptions()`.
- `CartonDictationColumn.vue`, `CartonDictationButton.vue` and
  `Pages/Partner/CartonHandover.vue`: next to the running timer, show
  "obrađeno m:ss" from `transcribedMs` once it is above zero.
- `config/dictation.php` (Medi's published copy): add the `parts` block so the
  settings are visible.
- `database/migrations/2026_12_18_000000_create_dictation_recording_parts_table.php`
  creates the parts table; `DICTATION_PARTS_ENABLED` (default on in Medi's
  config, off in the package) switches chunking on.

### Deploy

- Backwards compatible in this order: package and server first (old pages keep
  uploading whole files), then the Medi frontend that turns `chunked` on.
- Medi installs both packages from the `../dictation` checkout (path repos;
  `packages/vue/dist` is gitignored). On the Medi server the dictation checkout
  has to be updated and `packages/vue` rebuilt before Medi's `npm run build`.
  Damir set that checkout up, so confirm the steps with him.
- Part jobs use the existing `dictation` queue and worker; no new process.

### Testing

- `packages/laravel`: feature tests for chunked create, the kill switch, part
  upload (authorisation, wrong status, validation, re-send replaces), finish
  and assembly (offsets on segments and words, joined text and casing rule,
  detected language, event fired once), every fallback (missing index, failed
  part, `fallback=1`), language lock to part 0, stale takes, delete removes
  part files.
- `packages/vue`: unit tests with fake `MediaRecorder` and analyser for the
  cutting rules (min, max, silence, pause excluded from offsets, second
  recorder refused), and for chunked `useDictation` (create on first piece,
  ordered uploads with retry, finish carries full audio and context, `fallback`
  after a failed piece, short take uses the single upload, cancel deletes).
- Medi: a `TranscriptSplitter` test feeding stitched (offset) segments gives the
  same cards as one whole-file transcription. Manual run of a 3 minute take in
  Chrome, the Electron app, Safari, and the app's WebView on iPhone and on
  Android: time from stop to text, Cijeli pregled cards, playback.
- Engine: no change.

## Left to the builder

- The exact silence-detection math (noise floor tracking, thresholds) and
  tuning of the piece lengths after real takes.
- Retry backoff numbers, poll interval, part job timeout.
- Wording and placement of "obrađeno m:ss".
- How part rows are named in code (model, job and request class names).
