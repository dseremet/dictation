# Speech to text

Open-source speech-to-text for **Bosnian, Croatian and Serbian medical
dictation** (Latin script, Latin medical terminology). Doctors press a mic on
desktop or mobile, speak, and get the text plus the recording attached to the
patient record.

| Part | What it is |
|---|---|
| [`engine/`](engine/) | Self-hosted ASR engine (Python, FastAPI, faster-whisper). OpenAI-compatible `POST /v1/audio/transcriptions`, BHS medical normaliser and glossary, fine-tuning and evaluation pipeline. |
| [`packages/laravel`](packages/laravel/) | `ditactic/dictation-laravel`: recordings storage, queue job, upload/stream/correct endpoints, authorizer contract, optional LLM clean-up. |
| [`packages/vue`](packages/vue/) | `@ditactic/dictation-vue`: `useRecorder`/`useDictation` composables, `<DictationButton>`, `<DictationRecordingList>`. Records with `MediaRecorder`, or through the native bridge when running inside a React Native WebView. |
| [`packages/react-native`](packages/react-native/) | `@ditactic/dictation-react-native`: `expo-audio` recorder hook and the WebView bridge that records on behalf of a web page. |
| [`packages/protocol`](packages/protocol/) | `@ditactic/dictation-protocol`: the WebView bridge message contract shared by the Vue and React Native packages. |

## How it fits together

```
 browser / WebView                 Laravel app                      engine (Docker)
 ┌──────────────────┐   upload     ┌──────────────────────┐  HTTP   ┌────────────────────┐
 │ <DictationButton>│ ──────────▶ │ POST /recordings      │ ──────▶ │ /v1/audio/         │
 │ MediaRecorder or │             │ store file, queue job │         │   transcriptions   │
 │ native bridge    │ ◀────────── │ GET /recordings/{id}  │ ◀────── │ whisper + glossary │
 └──────────────────┘   poll      └──────────────────────┘  json    │ + BHS normaliser   │
        ▲  │ postMessage                                            └────────────────────┘
        │  ▼
 ┌──────────────────┐
 │ RN shell:        │
 │ useDictationBridge│ records with expo-audio, streams the file back as base64 chunks
 └──────────────────┘
```

The engine speaks the OpenAI transcription API, so the Laravel driver can be
pointed at the self-hosted engine (default) or at any compatible hosted API.

## Getting started

Source: **https://github.com/dseremet/dictation**. The engine image is published to
`ghcr.io/dseremet/dictation-engine` by CI. The PHP and JS packages are **not on
Packagist or npm yet**, so an app installs them from a clone of this repository
placed next to it:

```
~/projects/
├── dictation/      ← this repository
└── your-app/       ← your Laravel app
```

### 1. Shared token

The Laravel app authenticates to the engine with a bearer token. Generate one and
use the same value in both `.env` files:

```bash
openssl rand -hex 32
```

| Engine `.env` | Laravel app `.env` |
|---|---|
| `ASR_API_KEYS=<token>` | `DICTATION_ENGINE_TOKEN=<token>` |
| `ENGINE_BIND` + `ENGINE_PORT` | `DICTATION_ENGINE_URL=http://<ENGINE_BIND>:<ENGINE_PORT>` |

### 2. Engine

**Server (Linux x86-64)**: two files, no clone needed.

```bash
mkdir -p /opt/dictation-engine && cd /opt/dictation-engine
curl -fsSLO https://raw.githubusercontent.com/dseremet/dictation/main/engine/docker-compose.yml
curl -fsSL  https://raw.githubusercontent.com/dseremet/dictation/main/engine/.env.example -o .env
# edit .env: ASR_API_KEYS, ENGINE_BIND (private IP), ASR_CPU_THREADS (= vCPUs)
docker compose pull && docker compose up -d
docker compose logs -f                      # first start downloads the model (~1.6 GB)
curl -s http://<ENGINE_BIND>:8321/health    # {"status":"ok",...} once loaded
```

**Local machine / Apple Silicon**: the published image is `linux/amd64` only, so
build a native one from the clone:

```bash
git clone https://github.com/dseremet/dictation.git && cd dictation/engine
cp .env.example .env                        # set ASR_API_KEYS; ASR_DOCS_ENABLED=true is handy
docker compose -f docker-compose.yml -f docker-compose.build.yml up -d --build
curl -s http://127.0.0.1:8321/health
```

Rerun the last `docker compose ... up -d --build` after pulling engine or
glossary changes; after editing only `.env`, `docker compose up -d` is enough.

Every variable is explained in [`engine/.env.example`](engine/.env.example),
including recommended values for local dev, a dedicated server and a shared host.
A dedicated 8 vCPU / 16 GB CPU server (for example a DigitalOcean CPU-Optimized
Droplet) transcribes a minute of audio in roughly 20–30 s with the default model.

### 3. Laravel app

```bash
cd ~/projects && git clone https://github.com/dseremet/dictation.git   # skip if already cloned
cd your-app
composer config repositories.dictation path ../dictation/packages/laravel
composer require ditactic/dictation-laravel:@dev
php artisan vendor:publish --tag=dictation-config
php artisan migrate
```

`.env`:

```dotenv
DICTATION_ENGINE_URL=http://127.0.0.1:8321   # engine base URL
DICTATION_ENGINE_TOKEN=<token from step 1>
DICTATION_ENGINE_TIMEOUT=660                 # >= engine ASR_REQUEST_TIMEOUT_S
DICTATION_QUEUE=dictation
# DICTATION_DRIVER=fake                      # UI work without an engine
```

Mount the routes in your own group and run a queue worker (transcription never
runs on the `sync` queue):

```php
// routes/web.php
Route::middleware(['web', 'auth'])->prefix('dictation')->name('dictation.')
    ->group(fn () => \Ditactic\Dictation\Facades\Dictation::routes());
```

```bash
php artisan queue:work --queue=dictation --timeout=900
php artisan dictation:health                # checks engine URL + token
```

Run one worker per engine slot (`ASR_MAX_CONCURRENCY`, 1 by default). Details:
[`packages/laravel/README.md`](packages/laravel/README.md).

### 4. Vue front end

The JS packages are built from the clone and linked with a `file:` dependency.
Run `npm ci` in the clone first: the linked package resolves
`@ditactic/dictation-protocol` from the clone's own `node_modules`.

```bash
cd ~/projects/dictation && npm ci && npm run build -w packages/protocol -w packages/vue
cd ~/projects/your-app && npm i ../dictation/packages/vue
```

```js
import { DictationButton, DictationRecordingList, axiosAdapter } from '@ditactic/dictation-vue'
import '@ditactic/dictation-vue/style.css'
```

Rebuild (`npm run build -w packages/protocol -w packages/vue`) after pulling
changes. Usage and props: [`packages/vue/README.md`](packages/vue/README.md).
The microphone only works on HTTPS (or `localhost`).

### Updating

```bash
cd ~/projects/dictation && git pull
npm run build -w packages/protocol -w packages/vue      # front end
cd engine && docker compose -f docker-compose.yml -f docker-compose.build.yml up -d --build   # local engine
# server engine: docker compose pull && docker compose up -d
```

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Recording `failed`, HTTP 401 | `DICTATION_ENGINE_TOKEN` is not one of the engine's `ASR_API_KEYS`. |
| Recording `failed`, connection error | Engine not running, wrong `DICTATION_ENGINE_URL`, or firewall. Fix it, then `php artisan dictation:requeue --failed`. |
| Recording stays "waiting" | No queue worker on the `dictation` queue. |
| Text such as "Hvala što pratite." for a short clip | Whisper invents a sentence when the audio holds almost no speech. Check the microphone input and play the recording back; `x_ditactic.duration_after_vad` in the engine response shows how much speech was detected. |
| Empty text, warning `no_speech` | Muted or wrong input device. |
| `/health` returns 503 for a long time | First model download, or no access to huggingface.co. |

## Documentation

| | |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | Components and data flow |
| [`docs/protocol.md`](docs/protocol.md) | WebView bridge messages |
| [`docs/deploy.md`](docs/deploy.md) | Deployment options |
| [`docs/production.md`](docs/production.md) | Production runbook: engine server, Laravel server, operations |
| [`engine/README.md`](engine/README.md) | Engine API, normaliser, glossary, fine-tuning |

## Development

```bash
npm install            # JS workspaces (protocol, vue, react-native)
npm test               # JS tests
npm run test:laravel   # PHP tests (Orchestra Testbench, SQLite in-memory)
npm run test:engine    # Python tests (runs in Docker)
```

## License

MIT © diTactic Media
