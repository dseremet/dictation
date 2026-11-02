# Running dictation in production

Runbook for a Laravel app that embeds the dictation packages (reference
deployment: Medi, `app.medi.ba`) with the engine on its **own server**. For a
single-host install follow the same steps on one machine and keep
`ENGINE_BIND=127.0.0.1`.

```
 Laravel server                               Engine server
 ┌───────────────────────────┐   HTTP + token ┌─────────────────────────────┐
 │ web + queue worker        │ ─────────────▶ │ dictation-engine container  │
 │ (uploads, waits, saves)   │ ◀───────────── │ (ffmpeg + Whisper: the CPU) │
 │ audio on storage disk     │   transcript   │ nothing on disk, no text log│
 └───────────────────────────┘                └─────────────────────────────┘
```

## Part A — Engine server

### A1. Sizing

| Resource | Guidance |
|---|---|
| CPU | All the transcription CPU. 8 vCPU → ~20–30 s per minute of audio with large-v3-turbo int8. `ASR_MAX_CONCURRENCY=1` per 8 vCPU. |
| RAM | 4 GB limit per container (`ENGINE_MEMORY_LIMIT`), ~2 GB steady state. |
| Disk | 2 GB for the model volume. Audio is never stored here. |
| OS | Linux x86-64 with Docker Engine + Compose v2. Published images are `linux/amd64`. |

### A2. Install

```bash
mkdir -p /opt/dictation-engine && cd /opt/dictation-engine
curl -fsSLO https://raw.githubusercontent.com/dseremet/dictation/main/engine/docker-compose.yml
curl -fsSL  https://raw.githubusercontent.com/dseremet/dictation/main/engine/.env.example -o .env
```

Edit `.env`:

```
ENGINE_BIND=10.0.0.12          # this server's PRIVATE address, never a public one
ENGINE_PORT=8321
ENGINE_IMAGE_TAG=cpu           # or cpu-<sha> to pin a build
ASR_API_KEYS=<openssl rand -hex 32>
ASR_CPU_THREADS=0              # all cores: this host does nothing else
ASR_MAX_CONCURRENCY=1          # 2 on 16 vCPU
ASR_DEFAULT_LANGUAGE=bs
```

`ENGINE_*` are for Compose; `ASR_*` are the engine's settings. Never invent an
`ASR_` name for a Compose value: the engine reads every `ASR_*` variable.

### A3. Network

- Firewall: allow `ENGINE_PORT` only from the Laravel server's IP
  (`ufw allow from <laravel-ip> to any port 8321 proto tcp`).
- No shared private network → put a TLS reverse proxy (Caddy, nginx) in front
  and use `https://` in `DICTATION_ENGINE_URL`. The audio is health data.

### A4. Start

```bash
docker compose pull && docker compose up -d
docker compose logs -f                      # first start: ~1.6 GB model download
curl -s http://10.0.0.12:8321/health        # 503 "loading" until ready, then {"status":"ok",...}
```

The container is read-only, non-root, `cap_drop: ALL`, `/tmp` on tmpfs,
restarts automatically and waits up to 11 minutes on stop so a running
dictation finishes.

### A5. Update / pin / roll back the engine

```bash
docker compose pull && docker compose up -d       # latest main (tag cpu)
# pin: ENGINE_IMAGE_TAG=cpu-<sha> in .env, then the same two commands
```

The model volume survives updates; downtime is the ~10 s model load. Our own
fine-tuned weights later: `ASR_MODEL=ditactic/faster-whisper-large-v3-turbo-bhs-medical`.

## Part B — Laravel server

### B1. Package sources

Until the packages are on Packagist/npm, the monorepo must sit next to the app
checkout (`../dictation`), only for the PHP and Vue packages:

```bash
cd /var/www
git clone https://github.com/dseremet/dictation.git dictation
cd dictation && npm ci && npm run build -w packages/protocol -w packages/vue
```

Repeat `git pull && npm run build …` whenever the packages change. After
publishing, switch the app to normal versions and drop this clone.

### B2. `.env`

```
FEATURE_DICTATION=true                       # host-specific flag
DICTATION_ENGINE_URL=http://10.0.0.12:8321   # https:// when behind TLS
DICTATION_ENGINE_TOKEN=<one of the engine's ASR_API_KEYS>
DICTATION_QUEUE=dictation
# DICTATION_POSTPROCESS=false                # LLM clean-up stays off
```

Set `retry_after` of the queue connection above the job timeout (e.g. 720).

### B3. Dedicated queue worker (supervisor)

```ini
[program:dictation-worker]
command=php /var/www/app/artisan queue:work --queue=dictation --timeout=700 --tries=2 --sleep=3
directory=/var/www/app
user=www-data
autostart=true
autorestart=true
stopwaitsecs=720
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/dictation-worker.log
```

The worker uses almost no CPU: it uploads the file and waits. Each running
transcription occupies one worker, so keep `numprocs` equal to the engine's
`ASR_MAX_CONCURRENCY`. `queue:restart` in the deploy script restarts it.

### B4. Deploy and check

1. Run the normal deploy (package install, additive migration, front-end build).
2. `php artisan dictation:health` → engine reachable, model listed.
3. Log in as a test doctor, dictate 10 s into a textarea, expect text within 20 s.
4. Play back, correct, delete. Confirm the audio URL redirects to login when logged out.

### B5. Client requirements

- HTTPS only (microphone needs a secure context). Chrome, Edge, Firefox, Safari 14.1+.
- Electron desktop app: new build for the automatic microphone permission.
- Mobile app: new native build with `@ditactic/dictation-react-native`.

## Part C — Operations

| Where | Command | Purpose |
|---|---|---|
| Laravel | `php artisan dictation:health` | Engine reachable, models listed |
| Laravel | `php artisan dictation:transcribe <uuid>` | Run one recording synchronously, see the error |
| Laravel | `php artisan dictation:requeue --stuck=30` | Cron every 15 min: re-queue rows stuck in pending/processing |
| Laravel | `php artisan dictation:requeue --failed --limit=50` | Retry after an outage |
| Engine | `docker compose logs --tail=100` | Engine log (sizes, timings, warnings; never text) |
| Engine | `docker compose ps` | Health status |

| Symptom | Cause / fix |
|---|---|
| No mic button | Flag off, cartons off for the partner, front end not rebuilt |
| Stays "waiting" | No worker on the `dictation` queue |
| `failed`, connection error | Engine down, firewall, wrong URL/token; `dictation:requeue --failed` after fixing |
| `failed`, 401 | `DICTATION_ENGINE_TOKEN` not in the engine's `ASR_API_KEYS` |
| `failed`, 413 | Over 50 MB / 10 min; limits in `config/dictation.php` and `ASR_MAX_*` |
| Empty text, `no_speech` | Muted input device |
| Slow | Engine CPU saturated: raise cores, or add a second engine host behind a load balancer |
| Health 503 for long | First model download, or no access to huggingface.co |

## Rollback

App: set the feature flag off and clear config cache — routes 404, buttons
gone, data kept. Engine: `docker compose down` (model volume kept).
